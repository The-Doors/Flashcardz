<?php

namespace App\Http\Controllers;

use App\Http\Requests\GenerateFlashcardsRequest;
use App\Jobs\GenerateFlashcards;
use App\Models\JobStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

class FlashcardGenerationController extends Controller
{
    /** Queues AI flashcard generation from pasted notes or uploaded lecture slides. */
    public function store(GenerateFlashcardsRequest $request): JsonResponse
    {
        $job = DB::transaction(function () use ($request): JobStatus {
            $job = new JobStatus(['type' => 'ai_generation', 'status' => 'queued']);
            $job->user()->associate($request->user());
            $job->save();
            Bus::dispatch(new GenerateFlashcards($job->id, $request->material(), $request->validated('name')));

            return $job;
        });

        return response()->json($job->refresh(), 202)->header('Location', route('jobs.show', $job));
    }
}
