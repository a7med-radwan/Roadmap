<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    /**
     * Problem 3 (Scalable Rate Limiter): Configure token bucket / sliding window rate limits for expensive AI endpoints.
     */
    protected function configureRateLimiting(): void
    {
        // Rate limiter for Career Plan Generation (AI LLM Analysis)
        RateLimiter::for('career-plan-generation', function (Request $request) {
            $user = $request->user();
            $key = $user ? "career-plan:{$user->id}" : 'career-plan:'.$request->ip();

            return [
                Limit::perHour(5)->by($key)->response(function (Request $request, array $headers) {
                    if ($request->expectsJson()) {
                        return response()->json([
                            'message' => 'Too many career plan requests. You may generate at most 5 plans per hour.',
                        ], 429, $headers);
                    }

                    return redirect()->route('career-plan.processing')
                        ->with('status', 'Rate limit reached: You can generate up to 5 career plans per hour. Please try again later.');
                }),
                Limit::perDay(15)->by($key),
            ];
        });

        // Rate limiter for Bio Optimizer (AI Text Rephrasing)
        RateLimiter::for('ai-bio-optimizer', function (Request $request) {
            $user = $request->user();
            $key = $user ? "bio-optimizer:{$user->id}" : 'bio-optimizer:'.$request->ip();

            return Limit::perMinute(5)->by($key)->response(function (Request $request, array $headers) {
                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => 'Too many biography optimization attempts. Please wait 1 minute before trying again.',
                    ], 429, $headers);
                }

                return back()
                    ->withInput()
                    ->withErrors(['error' => 'Too many biography optimization requests. Please wait 1 minute before trying again.']);
            });
        });
    }
}
