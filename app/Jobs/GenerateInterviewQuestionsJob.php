<?php

namespace App\Jobs;

use App\Ai\Agents\InterviewQuestionsAgent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class GenerateInterviewQuestionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Problem 2 (Retry Strategy): Maximum execution attempts before failing.
     */
    public int $tries = 3;

    /**
     * Maximum execution time in seconds.
     */
    public int $timeout = 120;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public string $skillName,
        public string $targetJob
    ) {}

    /**
     * Problem 2 (Retry Strategy): Exponential Backoff with Jitter between retries.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [
            5 + rand(1, 3),
            15 + rand(2, 5),
            45 + rand(5, 10),
        ];
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $response = InterviewQuestionsAgent::make($this->skillName, $this->targetJob)->prompt(
            "Generate questions for skill: {$this->skillName} and target job: {$this->targetJob}."
        );

        $questions = $response['questions'] ?? [];

        $hash = md5(strtolower($this->skillName).'_'.strtolower($this->targetJob));
        $cacheKey = 'interview_questions:'.$hash;
        $pendingKey = 'interview_questions_pending:'.$hash;

        // Cache the result for 24 hours
        Cache::put($cacheKey, $questions, now()->addDay());

        // Clear the pending status
        Cache::forget($pendingKey);
    }

    /**
     * Problem 2 (Retry Strategy): Release the pending lock on failure so subsequent requests can retry.
     */
    public function failed(?\Throwable $exception): void
    {
        $hash = md5(strtolower($this->skillName).'_'.strtolower($this->targetJob));
        $pendingKey = 'interview_questions_pending:'.$hash;

        Cache::forget($pendingKey);

        Log::error("Failed to generate interview questions for {$this->skillName} ({$this->targetJob}): ".$exception?->getMessage());
    }
}
