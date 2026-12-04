<?php

namespace App\Services\FlashcardGeneration;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class GenerateFlashcards
{
    /** Characters of material sent to the model per request, sized for small local context windows. */
    public const CHUNK_CHARACTERS = 12000;

    public const MAX_CARDS = 200;

    /** Kept under a quarter of the job timeout so the largest material (4 chunks) fits in one run. */
    private const REQUEST_TIMEOUT_SECONDS = 210;

    private const MAX_CARD_CONTENT_LENGTH = 10000;

    private const SYSTEM_PROMPT = <<<'PROMPT'
        You turn lecture slides and study notes into flashcards for spaced-repetition study.
        Rules:
        - Focus on the main ideas: the core concepts, key definitions, and central takeaways a student must understand.
          Skip minor details, tangents, and examples unless they are needed to understand a main idea.
        - Slides and pages may end with a "Red text:" list. That is text the instructor colored red to mark it as
          important, so it takes top priority: make at least one card for every red item.
        - Each card tests one idea. The front is a clear question or term; the back is a concise, accurate answer.
        - Use only information from the material. Do not invent facts.
        - Skip slide numbers, course logistics, and other content that is not worth studying.
        - Respond with only a JSON object, with no Markdown fences or commentary, in exactly this form:
        {"title": "short set title", "description": "one sentence describing the set", "cards": [{"front": "question", "back": "answer"}]}
        PROMPT;

    /** @return array{name: string, description: ?string, cards: list<string>} */
    public function generate(string $material, ?string $name = null, ?callable $onProgress = null): array
    {
        $report = $onProgress ?? static function (string $stage, array $progress): void {};
        $chunks = $this->chunks($material);
        $cards = [];
        $seen = [];
        $title = null;
        $description = null;

        foreach ($chunks as $index => $chunk) {
            $report('generating_cards', ['processed_chunks' => $index, 'total_chunks' => count($chunks), 'generated_cards' => count($cards)]);
            $result = $this->requestCards($chunk, $index + 1, count($chunks));
            $title ??= $result['title'];
            $description ??= $result['description'];

            foreach ($result['cards'] as [$front, $back]) {
                $key = mb_strtolower(preg_replace('/\s+/u', ' ', $front) ?? $front);

                if (isset($seen[$key]) || count($cards) >= self::MAX_CARDS) {
                    continue;
                }

                $seen[$key] = true;
                $cards[] = $front."\n\n<!-- card:back -->\n\n".$back;
            }
        }

        $report('generating_cards', ['processed_chunks' => count($chunks), 'total_chunks' => count($chunks), 'generated_cards' => count($cards)]);

        if ($cards === []) {
            throw new FlashcardGenerationException('no_cards_generated');
        }

        $name = trim((string) $name) !== '' ? trim((string) $name) : $title;

        return ['name' => mb_substr($name ?? 'Generated flashcards', 0, 255), 'description' => $description, 'cards' => $cards];
    }

    /** @return list<string> */
    private function chunks(string $material): array
    {
        $chunks = [];
        $current = '';

        foreach (preg_split('/\n{2,}/', $material) ?: [] as $paragraph) {
            foreach (mb_str_split($paragraph, self::CHUNK_CHARACTERS) as $piece) {
                if ($current !== '' && mb_strlen($current) + mb_strlen($piece) + 2 > self::CHUNK_CHARACTERS) {
                    $chunks[] = $current;
                    $current = '';
                }

                $current .= ($current === '' ? '' : "\n\n").$piece;
            }
        }

        if (trim($current) !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /** @return array{title: ?string, description: ?string, cards: list<array{0: string, 1: string}>} */
    private function requestCards(string $chunk, int $part, int $totalParts): array
    {
        $prompt = ($totalParts > 1 ? "Material (part {$part} of {$totalParts}):\n\n" : "Material:\n\n").$chunk;

        try {
            return $this->parse($this->complete($prompt));
        } catch (FlashcardGenerationException $exception) {
            if ($exception->errorCode !== 'invalid_ai_response') {
                throw $exception;
            }

            return $this->parse($this->complete($prompt));
        }
    }

    private function complete(string $prompt): string
    {
        $url = config('services.openwebui.url');
        $key = config('services.openwebui.api_key');
        $model = config('services.openwebui.model');

        foreach ([$url, $key, $model] as $setting) {
            if (! is_string($setting) || trim($setting) === '') {
                throw new FlashcardGenerationException('ai_configuration_error');
            }
        }

        $url = rtrim($url, '/');
        $endpoint = str_ends_with($url, '/chat/completions') ? $url : $url.'/api/chat/completions';
        $isAnthropic = strcasecmp((string) parse_url($endpoint, PHP_URL_HOST), 'api.anthropic.com') === 0;
        $workspaceId = config('services.openwebui.anthropic_workspace_id');
        $headers = $isAnthropic && is_string($workspaceId) && trim($workspaceId) !== ''
            ? ['anthropic-workspace-id' => trim($workspaceId)] : [];

        try {
            $response = Http::connectTimeout(5)->timeout(self::REQUEST_TIMEOUT_SECONDS)->withoutRedirecting()
                ->withToken($key)->acceptJson()->withHeaders($headers)
                ->post($endpoint, [
                    'model' => $model,
                    'stream' => false,
                    'messages' => [
                        ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                        ['role' => 'user', 'content' => $prompt],
                    ],
                ] + ($isAnthropic ? [] : ['temperature' => 0.2]));
        } catch (ConnectionException) {
            throw new FlashcardGenerationException('ai_request_failed');
        }

        if (! $response->successful()) {
            $detail = strtolower((string) (data_get($response->json(), 'detail') ?? ''));

            throw new FlashcardGenerationException(match (true) {
                in_array($response->status(), [401, 403], true), str_contains($detail, 'model not found') => 'ai_configuration_error',
                $response->status() === 429 || $response->serverError() => 'ai_request_failed',
                default => 'ai_upstream_error',
            });
        }

        $content = data_get($response->json(), 'choices.0.message.content');

        if (! is_string($content)) {
            throw new FlashcardGenerationException('invalid_ai_response');
        }

        return $content;
    }

    /** @return array{title: ?string, description: ?string, cards: list<array{0: string, 1: string}>} */
    private function parse(string $content): array
    {
        $content = trim(preg_replace('~<think>.*?</think>~s', '', $content) ?? $content);
        $content = preg_replace('~^```(?:json)?\s*|\s*```$~i', '', $content) ?? $content;
        $data = json_decode($content, true);

        if (! is_array($data) && ($start = strpos($content, '{')) !== false && ($end = strrpos($content, '}')) > $start) {
            $data = json_decode(substr($content, $start, $end - $start + 1), true);
        }

        if (! is_array($data) || ! is_array($data['cards'] ?? null)) {
            throw new FlashcardGenerationException('invalid_ai_response');
        }

        $cards = [];

        foreach ($data['cards'] as $card) {
            $front = data_get($card, 'front');
            $back = data_get($card, 'back');

            if (! is_string($front) || ! is_string($back) || trim($front) === '' || trim($back) === ''
                || mb_strlen($front) + mb_strlen($back) + 23 > self::MAX_CARD_CONTENT_LENGTH) {
                continue;
            }

            $cards[] = [trim($front), trim($back)];
        }

        return [
            'title' => $this->optionalText($data['title'] ?? null, 255),
            'description' => $this->optionalText($data['description'] ?? null, 1000),
            'cards' => $cards,
        ];
    }

    private function optionalText(mixed $value, int $maxLength): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $maxLength) : null;
    }
}
