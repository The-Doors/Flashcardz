<?php

namespace App\Services\FlashcardGeneration;

use Smalot\PdfParser\Page;
use Throwable;

/** Finds text that slides colored red, which instructors commonly use to flag key material. */
class FindRedText
{
    private const PDF_WHITESPACE = " \t\r\n\f\0";

    private const PDF_DELIMITERS = " \t\r\n\f\0()<>[]{}/%";

    private const BLACK = [0.0, 0.0, 0.0];

    public function isRed(float $red, float $green, float $blue): bool
    {
        return $red >= 0.5 && $green <= $red * 0.45 && $blue <= $red * 0.45;
    }

    public function isRedHex(?string $hex): bool
    {
        if ($hex === null || ! preg_match('/^[0-9a-f]{6}$/iD', $hex)) {
            return false;
        }

        [$red, $green, $blue] = array_map(fn (string $pair): float => hexdec($pair) / 255, str_split($hex, 2));

        return $this->isRed($red, $green, $blue);
    }

    /**
     * Returns the red phrases on a PDF page, or an empty list when the page's colors cannot be read reliably.
     *
     * The PDF parser drops color operators outside text blocks, so the content stream is scanned here for the
     * fill color of each text-showing operator, then paired in order with the parser's decoded text.
     *
     * @return list<string>
     */
    public function inPdfPage(Page $page): array
    {
        try {
            $runs = $this->pdfTextRuns($this->pdfContentStream($page));
            $texts = [];

            foreach ($page->extractDecodedRawData() as $command) {
                if (in_array($command['o'] ?? null, ['Tj', 'TJ'], true)) {
                    $texts[] = $this->pdfShownText($command['c'] ?? '');
                }
            }
        } catch (Throwable) {
            return [];
        }

        if (count($runs) !== count($texts)) {
            return [];
        }

        $phrases = [];
        $current = '';

        foreach ($runs as $index => $run) {
            if ($run['colour'] === null || ! $this->isRed(...$run['colour'])) {
                $phrases[] = $current;
                $current = '';

                continue;
            }

            $current .= ($run['newLine'] ? ' ' : '').$texts[$index];
        }

        $phrases[] = $current;

        return $this->clean($phrases);
    }

    /**
     * @param  list<string>  $phrases
     * @return list<string>
     */
    public function clean(array $phrases): array
    {
        $cleaned = [];

        foreach ($phrases as $phrase) {
            $phrase = trim(preg_replace('/\s+/u', ' ', $phrase) ?? '');

            if ($phrase !== '' && preg_match('/\pL|\pN/u', $phrase)) {
                $cleaned[mb_strtolower($phrase)] = mb_substr($phrase, 0, 500);
            }
        }

        return array_values($cleaned);
    }

    private function pdfContentStream(Page $page): string
    {
        $contents = $page->get('Contents');
        $content = $contents->getContent();

        if (is_array($content)) {
            return implode("\n", array_map(fn (mixed $section): string => (string) $section->getContent(), $content));
        }

        return (string) ($page->isFpdf() ? $page->getPDFObjectForFpdf()->getContent() : $content);
    }

    /**
     * Scans a content stream for the fill color in effect at each Tj/TJ operator.
     *
     * @return list<array{colour: array{0: float, 1: float, 2: float}|null, newLine: bool}>
     */
    private function pdfTextRuns(string $stream): array
    {
        $runs = [];
        $colour = self::BLACK;
        $colourSpace = 'DeviceGray';
        $stack = [];
        $operands = [];
        $newLine = true;
        $length = strlen($stream);
        $offset = 0;

        while ($offset < $length) {
            $char = $stream[$offset];

            if (str_contains(self::PDF_WHITESPACE, $char)) {
                $offset += strspn($stream, self::PDF_WHITESPACE, $offset);
            } elseif ($char === '%') {
                $offset += strcspn($stream, "\r\n", $offset);
            } elseif ($char === '(') {
                $offset = $this->skipPdfString($stream, $offset);
                $operands[] = null;
            } elseif ($char === '<' && ($stream[$offset + 1] ?? '') === '<') {
                $offset += 2;
            } elseif ($char === '<') {
                $end = strpos($stream, '>', $offset);
                $offset = $end === false ? $length : $end + 1;
                $operands[] = null;
            } elseif (str_contains('<>[]{}', $char)) {
                $offset++;
            } elseif ($char === '/') {
                $end = $offset + 1 + strcspn($stream, self::PDF_DELIMITERS, $offset + 1);
                $operands[] = substr($stream, $offset + 1, $end - $offset - 1);
                $offset = $end;
            } else {
                $end = $offset + max(1, strcspn($stream, self::PDF_DELIMITERS, $offset));
                $token = substr($stream, $offset, $end - $offset);
                $offset = $end;

                if (is_numeric($token)) {
                    $operands[] = (float) $token;

                    continue;
                }

                $numbers = array_values(array_filter($operands, 'is_float'));

                switch ($token) {
                    case 'BI':
                        $offset = $this->skipPdfInlineImage($stream, $offset);
                        break;
                    case 'q':
                        $stack[] = [$colour, $colourSpace];
                        break;
                    case 'Q':
                        [$colour, $colourSpace] = array_pop($stack) ?? [self::BLACK, 'DeviceGray'];
                        break;
                    case 'g':
                    case 'rg':
                    case 'k':
                        $colour = $this->pdfColour($numbers);
                        $colourSpace = ['g' => 'DeviceGray', 'rg' => 'DeviceRGB', 'k' => 'DeviceCMYK'][$token];
                        break;
                    case 'cs':
                        $colourSpace = is_string(end($operands)) ? end($operands) : '';
                        $colour = $colourSpace === 'Pattern' ? null : self::BLACK;
                        break;
                    case 'sc':
                    case 'scn':
                        $colour = is_string(end($operands)) || (count($numbers) === 1 && $colourSpace !== 'DeviceGray')
                            ? null : $this->pdfColour($numbers);
                        break;
                    case 'BT':
                    case 'ET':
                    case 'Td':
                    case 'TD':
                    case 'Tm':
                    case 'T*':
                    case "'":
                    case '"':
                        $newLine = true;
                        break;
                    case 'Tj':
                    case 'TJ':
                        $runs[] = ['colour' => $colour, 'newLine' => $newLine];
                        $newLine = false;
                        break;
                }

                $operands = [];
            }
        }

        return $runs;
    }

    /**
     * @param  list<float>  $values
     * @return array{0: float, 1: float, 2: float}|null
     */
    private function pdfColour(array $values): ?array
    {
        return match (count($values)) {
            1 => [$values[0], $values[0], $values[0]],
            3 => [$values[0], $values[1], $values[2]],
            4 => [(1 - $values[0]) * (1 - $values[3]), (1 - $values[1]) * (1 - $values[3]), (1 - $values[2]) * (1 - $values[3])],
            default => null,
        };
    }

    private function skipPdfString(string $stream, int $offset): int
    {
        $depth = 0;

        for ($length = strlen($stream); $offset < $length; $offset++) {
            $char = $stream[$offset];

            if ($char === '\\') {
                $offset++;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')' && --$depth === 0) {
                return $offset + 1;
            }
        }

        return $length;
    }

    private function skipPdfInlineImage(string $stream, int $offset): int
    {
        $data = strpos($stream, 'ID', $offset);

        if ($data === false || ! preg_match('/\sEI(?=\s|$)/', $stream, $matches, PREG_OFFSET_CAPTURE, $data + 2)) {
            return strlen($stream);
        }

        return $matches[0][1] + strlen($matches[0][0]);
    }

    private function pdfShownText(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        $text = '';

        foreach (is_array($content) ? $content : [] as $element) {
            if (($element['t'] ?? null) === 'n') {
                $text .= (float) ($element['c'] ?? 0) <= -250 ? ' ' : '';
            } else {
                $text .= (string) ($element['c'] ?? '');
            }
        }

        return $text;
    }
}
