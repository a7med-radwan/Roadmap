<?php

namespace App\Services;

use App\Enums\CareerPlanStatus;
use App\Jobs\GenerateCareerPlanJob;
use App\Jobs\GenerateInterviewQuestionsJob;
use App\Models\CareerPlan;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CareerPlanService
{
    /**
     * Create a new CareerPlanService instance.
     */
    public function __construct(
        protected SkillDependencyResolver $dependencyResolver
    ) {}

    /**
     * Generate a new career gap analysis and save the plan.
     * Prevents race conditions and duplicate generation via Distributed Lock & Pessimistic DB Lock.
     *
     * @throws \Exception
     */
    public function generateForUser(User $user): CareerPlan
    {
        if (! $user->target_job) {
            throw new \Exception('Please set your target job first before generating a career plan.', 400);
        }

        if ($user->skills->isEmpty()) {
            throw new \Exception('Please add at least one skill before generating a career plan.', 401);
        }

        $user->load('skills');

        // Problem 1 (Race Condition Prevention): Distributed Lock prevents duplicate parallel requests (e.g. double-click)
        $lockKey = "generate_career_plan:{$user->id}";
        $lock = Cache::lock($lockKey, 15);

        return $lock->get(function () use ($user) {
            return DB::transaction(function () use ($user) {
                // Problem 1: Pessimistic Row Lock (SELECT ... FOR UPDATE) to verify no pending plan exists
                $hasPending = $user->careerPlans()
                    ->where('status', CareerPlanStatus::Pending)
                    ->lockForUpdate()
                    ->exists();

                if ($hasPending) {
                    throw new \Exception('You already have a career plan generation in progress.', 409);
                }

                $careerPlan = $user->careerPlans()->create([
                    'target_job' => $user->target_job,
                    'status' => CareerPlanStatus::Pending,
                ]);

                GenerateCareerPlanJob::dispatch($user, $careerPlan)->afterCommit();

                return $careerPlan;
            });
        }) ?? throw new \Exception('A career plan request is currently in progress. Please wait a moment.', 429);
    }

    /**
     * Get AI generated interview questions for a missing skill (via Cache / Background Job).
     * Uses atomic Cache::add to prevent TOCTOU (Time-of-Check to Time-of-Use) race condition.
     */
    public function getInterviewQuestions(string $skillName, string $targetJob): array
    {
        $hash = md5(strtolower($skillName).'_'.strtolower($targetJob));
        $cacheKey = 'interview_questions:'.$hash;
        $pendingKey = 'interview_questions_pending:'.$hash;

        // 1. If questions are cached, return them immediately
        if ($questions = Cache::get($cacheKey)) {
            return [
                'status' => 'cached',
                'questions' => $questions,
            ];
        }

        // 2. Problem 1 (TOCTOU Fix): Atomic SETNX check-and-add to ensure exactly one job is dispatched
        if (Cache::add($pendingKey, true, now()->addMinutes(5))) {
            GenerateInterviewQuestionsJob::dispatch($skillName, $targetJob);
        }

        return [
            'status' => 'pending',
        ];
    }

    /**
     * Problem 4 (Dependency Resolver): Order missing skills into prerequisite-aware learning stages.
     *
     * @param  array<int, string>  $missingSkills
     * @return array<int, array<int, string>>
     */
    public function resolveSkillMilestones(array $missingSkills): array
    {
        return $this->dependencyResolver->orderSkillsWithDefaults($missingSkills);
    }
}
