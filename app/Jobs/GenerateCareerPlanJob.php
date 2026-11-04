<?php

namespace App\Jobs;

use App\Ai\Agents\CareerGapAgent;
use App\Enums\CareerPlanStatus;
use App\Models\CareerPlan;
use App\Models\User;
use App\Services\SkillDependencyResolver;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GenerateCareerPlanJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Problem 2 (Retry Strategy): Maximum execution attempts before failing.
     */
    public int $tries = 3;

    /**
     * Maximum execution time in seconds.
     */
    public int $timeout = 180;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public User $user,
        public CareerPlan $careerPlan
    ) {}

    /**
     * Problem 2 (Retry Strategy): Calculate delay between retry attempts using Exponential Backoff with Jitter.
     * Prevents thundering herd / retry amplification against external AI APIs.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [
            5 + rand(1, 3),    // Attempt 1: ~5-8 seconds
            15 + rand(2, 5),   // Attempt 2: ~15-20 seconds
            45 + rand(5, 10),  // Attempt 3: ~45-55 seconds
        ];
    }

    /**
     * Execute the job.
     */
    public function handle(SkillDependencyResolver $dependencyResolver): void
    {
        $this->user->load('skills');

        $response = CareerGapAgent::make($this->user)->prompt(
            "Perform a full career gap analysis for this candidate who wants to become a {$this->user->target_job}."
        );

        $missingSkills = $response['missing_skills'] ?? [];

        // Problem 4 (Dependency Resolver): Verify and order missing skills logically into milestone learning stages
        if (! empty($missingSkills)) {
            $orderedStages = $dependencyResolver->orderSkillsWithDefaults($missingSkills);
            if (! empty($orderedStages)) {
                // Flatten stages preserving topological prerequisite order
                $flattenedOrdered = [];
                foreach ($orderedStages as $stage) {
                    foreach ($stage as $skill) {
                        $flattenedOrdered[] = ucwords($skill);
                    }
                }
                $missingSkills = array_values(array_unique($flattenedOrdered));
            }
        }

        $this->careerPlan->update([
            'missing_skills' => $missingSkills,
            'market_requirements' => $response['market_requirements'] ?? [],
            'readiness_score' => $response['readiness_score'] ?? 0,
            'gap_summary' => $response['gap_summary'] ?? '',
            'improvement_plan' => $response['improvement_plan'] ?? '',
            'status' => CareerPlanStatus::Active,
        ]);
    }

    /**
     * Problem 2 (Retry Strategy): Handle permanent failure after exhausting all retry attempts.
     * Prevents the career plan from staying stuck in 'Pending' forever.
     */
    public function failed(?\Throwable $exception): void
    {
        Log::error("Failed to generate career plan for User #{$this->user->id} after {$this->tries} attempts: ".$exception?->getMessage());

        $this->careerPlan->update([
            'status' => CareerPlanStatus::Completed,
            'gap_summary' => 'We encountered a temporary disruption with the AI service. Please click generate to try again.',
        ]);
    }
}
