<?php

namespace Tests\Feature;

use App\Jobs\GenerateFlashcards;
use App\Models\Deck;
use App\Models\JobStatus;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Support\PostgresTestCase;

class GenerateFlashcardsTest extends PostgresTestCase
{
    private const COMPLETIONS_URL = 'https://ai.example.test/api/chat/completions';

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetDatabase();
        config(['queue.default' => 'database', 'queue.failed.database' => 'pgsql_testing',
            'services.openwebui.url' => 'https://ai.example.test/', 'services.openwebui.api_key' => 'test-key', 'services.openwebui.model' => 'llama3.1:8b']);
        Http::preventStrayRequests();
    }

    public function test_worker_saves_a_private_deck_from_the_model_response(): void
    {
        $owner = $this->createUser();
        Http::fake([self::COMPLETIONS_URL => Http::response($this->completion("<think>Plan the cards.</think>\n```json\n".json_encode([
            'title' => 'Cell Biology', 'description' => 'Cell basics',
            'cards' => [
                ['front' => 'Cell', 'back' => 'Basic unit of life'],
                ['front' => '  cell ', 'back' => 'Duplicate'],
                ['front' => 'Nucleus', 'back' => ''],
                ['front' => 'Nucleus', 'back' => 'Contains DNA'],
                'not a card',
            ],
        ])."\n```"))]);

        $response = $this->actingAs($owner)->postJson('/api/flashcards/generate', ['notes' => 'Cells and nuclei.'])->assertAccepted();
        $this->work();

        $deck = Deck::sole();
        $this->assertDatabaseHas('app.decks', ['id' => $deck->id, 'name' => 'Cell Biology', 'description' => 'Cell basics', 'user_id' => $owner->id, 'is_public' => false]);
        $this->assertSame(["Cell\n\n<!-- card:back -->\n\nBasic unit of life", "Nucleus\n\n<!-- card:back -->\n\nContains DNA"],
            $deck->cards()->orderBy('id')->pluck('content')->all());
        $this->getJson('/api/jobs/'.$response->json('id'))->assertOk()->assertJsonPath('status', 'completed')
            ->assertJsonPath('deck_id', $deck->id)->assertJsonPath('progress.generated_cards', 2)->assertJsonPath('error_message', null);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-key')
            && $request['model'] === 'llama3.1:8b' && $request['stream'] === false
            && str_contains($request['messages'][0]['content'], 'Focus on the main ideas')
            && str_contains($request['messages'][0]['content'], 'make at least one card for every red item')
            && $request['messages'][1]['content'] === "Material:\n\nCells and nuclei.");
    }

    public function test_long_material_is_sent_in_chunks_and_the_requested_name_wins(): void
    {
        $job = JobStatus::factory()->for($this->createUser())->create(['type' => 'ai_generation']);
        Http::fake([self::COMPLETIONS_URL => Http::sequence()
            ->push($this->completion(json_encode(['title' => 'Model title', 'cards' => [['front' => 'A', 'back' => '1']]])))
            ->push($this->completion(json_encode(['cards' => [['front' => 'B', 'back' => '2']]])))]);
        Bus::dispatch(new GenerateFlashcards($job->id, str_repeat('a', 9000)."\n\n".str_repeat('b', 9000), 'My lecture'));

        $this->work();

        $this->assertDatabaseHas('app.decks', ['name' => 'My lecture', 'description' => null]);
        $this->assertDatabaseCount('app.cards', 2);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request['messages'][1]['content'], "Material (part 2 of 2):\n\nbbb"));
    }

    public function test_worker_generates_cards_through_the_claude_compatibility_endpoint(): void
    {
        $endpoint = 'https://api.anthropic.com/v1/chat/completions';
        config([
            'services.openwebui.url' => $endpoint,
            'services.openwebui.model' => 'claude-haiku-5-5',
            'services.openwebui.anthropic_workspace_id' => 'test-workspace',
        ]);
        $job = JobStatus::factory()->for($this->createUser())->create(['type' => 'ai_generation']);
        Http::fake([$endpoint => Http::response($this->completion('{"cards":[{"front":"Cell","back":"Basic unit of life"}]}'))]);

        Bus::dispatch(new GenerateFlashcards($job->id, 'Cells'));
        $this->work();

        $this->assertDatabaseHas('app.job_statuses', ['id' => $job->id, 'status' => 'completed']);
        $this->assertDatabaseCount('app.cards', 1);
        Http::assertSent(fn (Request $request): bool => $request->url() === $endpoint
            && $request->hasHeader('Authorization', 'Bearer test-key')
            && $request->hasHeader('anthropic-workspace-id', 'test-workspace')
            && $request['model'] === 'claude-haiku-5-5' && ! isset($request['temperature']));
    }

    public function test_unparseable_responses_are_retried_once_then_fail_safely(): void
    {
        $job = JobStatus::factory()->for($this->createUser())->create(['type' => 'ai_generation']);
        Http::fake([self::COMPLETIONS_URL => Http::sequence()
            ->push($this->completion('Sure! Here are some flashcards about cells.'))
            ->push($this->completion('{"cards": "none"}'))]);
        Bus::dispatch(new GenerateFlashcards($job->id, 'Cells'));

        $this->work();

        $this->assertDatabaseHas('app.job_statuses', ['id' => $job->id, 'status' => 'failed', 'error_code' => 'invalid_ai_response', 'deck_id' => null]);
        $this->assertDatabaseCount('app.decks', 0);
        Http::assertSentCount(2);
    }

    public function test_responses_without_usable_cards_fail(): void
    {
        $job = JobStatus::factory()->for($this->createUser())->create(['type' => 'ai_generation']);
        Http::fake([self::COMPLETIONS_URL => Http::response($this->completion('{"cards": []}'))]);
        Bus::dispatch(new GenerateFlashcards($job->id, 'Cells'));

        $this->work();

        $this->assertDatabaseHas('app.job_statuses', ['id' => $job->id, 'status' => 'failed', 'error_code' => 'no_cards_generated',
            'error_message' => 'The AI did not generate any flashcards from this material.']);
    }

    public function test_upstream_errors_record_safe_messages(): void
    {
        $job = JobStatus::factory()->for($this->createUser())->create(['type' => 'ai_generation']);
        Http::fake([self::COMPLETIONS_URL => Http::response(['detail' => 'Invalid token secret-details'], 401)]);
        Bus::dispatch(new GenerateFlashcards($job->id, 'Cells'));

        $this->work();

        $this->assertDatabaseHas('app.job_statuses', ['id' => $job->id, 'status' => 'failed', 'error_code' => 'ai_configuration_error',
            'error_message' => 'The AI generation service is not configured correctly.']);
        $this->assertSame('generating_cards', $job->refresh()->progress['stage']);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_missing_configuration_fails_without_sending_requests(): void
    {
        config(['services.openwebui.model' => '']);
        $job = JobStatus::factory()->for($this->createUser())->create(['type' => 'ai_generation']);
        Bus::dispatch(new GenerateFlashcards($job->id, 'Cells'));

        $this->work();

        $this->assertDatabaseHas('app.job_statuses', ['id' => $job->id, 'status' => 'failed', 'error_code' => 'ai_configuration_error']);
        Http::assertNothingSent();
    }

    public function test_completed_jobs_are_not_generated_twice_or_overwritten_by_a_late_timeout(): void
    {
        $owner = $this->createUser();
        $deck = Deck::factory()->for($owner)->create();
        $job = JobStatus::factory()->for($owner)->create(['type' => 'ai_generation', 'status' => 'completed', 'deck_id' => $deck->id]);
        Bus::dispatch(new GenerateFlashcards($job->id, 'Cells'));

        $this->work();
        (new GenerateFlashcards($job->id, 'Cells'))->failed(new TimeoutExceededException);

        $this->assertDatabaseCount('app.decks', 1);
        $this->assertDatabaseHas('app.job_statuses', ['id' => $job->id, 'status' => 'completed', 'deck_id' => $deck->id]);
        Http::assertNothingSent();
    }

    /** @return array<string, mixed> */
    private function completion(string $content): array
    {
        return ['choices' => [['message' => ['role' => 'assistant', 'content' => $content]]]];
    }

    private function work(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1])->assertExitCode(0);
    }
}
