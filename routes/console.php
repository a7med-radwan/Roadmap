<?php

use App\Enums\CareerPlanStatus;
use App\Models\CareerPlan;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/**
 * Problem 5 (Single Execution Across Multi-Servers):
 * Periodic maintenance task to clean up stale pending career plans (e.g. if an AI worker crashed).
 *
 * .onOneServer() ensures that in a distributed deployment (multiple servers or containers),
 * only one server acquires the distributed atomic lock and executes the task.
 * .withoutOverlapping() prevents concurrency collisions if the task runs longer than expected.
 */
Schedule::call(function () {
    $staleThreshold = now()->subMinutes(15);

    $stalePlansCount = CareerPlan::where('status', CareerPlanStatus::Pending)
        ->where('created_at', '<', $staleThreshold)
        ->update([
            'status' => CareerPlanStatus::Completed,
            'gap_summary' => 'The generation process timed out. Please click generate to try again.',
        ]);

    if ($stalePlansCount > 0) {
        Log::warning("Problem 16 (Scheduled Cleanup): Released {$stalePlansCount} stale pending career plans.");
    }
})
    ->name('cleanup-stale-career-plans')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping(10);
