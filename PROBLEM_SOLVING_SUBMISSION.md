# تقرير التطبيق العملي لمسائل الـ Problem Solving في مشروع Gaply 🚀

> **المشروع:** منصة Gaply (منصة الذكاء الاصطناعي لتحليل الفجوة المهنية وتوليد خطط التطوير المهني).  
> **المرجع:** ملف `problem_solving_solutions_1-17.md`.  
> **مستودع المشروع (GitHub):** [https://github.com/a7med-radwan/Roadmap.git](https://github.com/a7med-radwan/Roadmap.git)

---

## 📌 ملخص المشاكل الـ 5 المختارة

| # | رقم المسألة | عنوان المشكلة | الملف المتأثر في المشروع |
|---|---|---|---|
| **1** | **المسألة 15** | Concurrent Execution & Race Condition Prevention | `app/Services/CareerPlanService.php` |
| **2** | **المسألة 17** | Retry Strategy for an Unstable External API | `app/Jobs/GenerateCareerPlanJob.php` & `GenerateInterviewQuestionsJob.php` |
| **3** | **المسألة 13** | Design a Scalable Rate Limiter | `app/Providers/AppServiceProvider.php` & `routes/web.php` |
| **4** | **المسألة 8** | Dependency Resolver (DAG & Kahn's Algorithm) | `app/Services/SkillDependencyResolver.php` |
| **5** | **المسألة 16** | Single Execution of a Scheduled Job Across Multiple Servers | `routes/console.php` |

---

## 1️⃣ المسألة 15: Concurrency Control & Race Condition Prevention
* **الموقع:** `app/Services/CareerPlanService.php` (الأسطر 21-66).
* **المشكلة الواقعية:** عند النقر المزدوج السريع (Double Click) على زر التوليد، يتم إطلاق جوبين AI ثقيلين في نفس اللحظة لنفس المستخدم، مما يستهلك رصيد الذكاء الاصطناعي مرتين. كذلك في فحص الكاش لأسئلة المقابلات كان الفحص غير ذري (TOCTOU).

### 🔴 الكود قبل (Before):
```php
// CareerPlanService.php
public function generateForUser(User $user): CareerPlan
{
    // فحص غير محمي ضد التزامن (Race Condition)
    return DB::transaction(function () use ($user) {
        $careerPlan = $user->careerPlans()->create([
            'target_job' => $user->target_job,
            'status' => CareerPlanStatus::Pending,
        ]);
        GenerateCareerPlanJob::dispatch($user, $careerPlan)->afterCommit();
        return $careerPlan;
    });
}

public function getInterviewQuestions(string $skillName, string $targetJob): array
{
    // خطأ كلاسيكي: Check-then-act غير ذري (TOCTOU)
    if (!Cache::has($pendingKey)) {
        Cache::put($pendingKey, true, now()->addMinutes(5));
        GenerateInterviewQuestionsJob::dispatch($skillName, $targetJob);
    }
    return ['status' => 'pending'];
}
```

### 🟢 الكود بعد (After):
```php
// CareerPlanService.php
public function generateForUser(User $user): CareerPlan
{
    // 1. قفل موزع (Distributed Lock) لمنع التوليد المتزامن اللحظي
    $lockKey = "generate_career_plan:{$user->id}";
    return Cache::lock($lockKey, 15)->get(function () use ($user) {
        return DB::transaction(function () use ($user) {
            // 2. قفل تشاؤمي في قاعدة البيانات (SELECT ... FOR UPDATE)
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

public function getInterviewQuestions(string $skillName, string $targetJob): array
{
    // عملية ذرية واحدة (Atomic SETNX) تضمن تشغيل جوب واحد فقط
    if (Cache::add($pendingKey, true, now()->addMinutes(5))) {
        GenerateInterviewQuestionsJob::dispatch($skillName, $targetJob);
    }
    return ['status' => 'pending'];
}
```
* **الأثر والتعقيد:** منع الازدواجية واستهلاك التوكنز تماماً بزمن استجابة $O(1)$.

---

## 2️⃣ المسألة 17: Retry Strategy for an Unstable External API
* **الموقع:** `app/Jobs/GenerateCareerPlanJob.php` و `app/Jobs/GenerateInterviewQuestionsJob.php`.
* **المشكلة الواقعية:** مزودو الـ AI (مثل OpenRouter و Groq) يتعرضون لتذبذب شبكة وأخطاء 429/503. في السابق كان الجوب يفشل فوراً وتبقى الخطة عالقة في شاشة `Pending` للمستخدم إلى ما لا نهاية.

### 🔴 الكود قبل (Before):
```php
// GenerateCareerPlanJob.php
class GenerateCareerPlanJob implements ShouldQueue
{
    // لا يوجد تحديد لعدد المحاولات أو وقت الانتظار أو معالجة الفشل
    public function handle(): void
    {
        $response = CareerGapAgent::make($this->user)->prompt(...);
        $this->careerPlan->update([...]);
    }
}
```

### 🟢 الكود بعد (After):
```php
// GenerateCareerPlanJob.php
class GenerateCareerPlanJob implements ShouldQueue
{
    // ميزانية المحاولات (Retry Budget)
    public int $tries = 3;
    public int $timeout = 180;

    /**
     * تراجع أسي مع عشوائية (Exponential Backoff with Jitter) لمنع إغراق الخادم
     */
    public function backoff(): array
    {
        return [
            5 + rand(1, 3),    // محاولة 1: ~6 ثوانٍ
            15 + rand(2, 5),   // محاولة 2: ~18 ثانية
            45 + rand(5, 10),  // محاولة 3: ~50 ثانية
        ];
    }

    public function handle(...): void { ... }

    /**
     * معالجة الفشل النهائي وتحديث حالة الخطة بدلاً من بقائها عالقة للأبد
     */
    public function failed(?\Throwable $exception): void
    {
        Log::error("Career plan generation failed: " . $exception?->getMessage());

        $this->careerPlan->update([
            'status' => CareerPlanStatus::Completed,
            'gap_summary' => 'We encountered a temporary disruption with the AI service. Please click generate to try again.',
        ]);
    }
}
```
* **الأثر والتعقيد:** حماية النظام من Thundering Herd والتأكد من عدم ضياع حالة المستخدم.

---

## 3️⃣ المسألة 13: Scalable Rate Limiter for AI Endpoints
* **الموقع:** `app/Providers/AppServiceProvider.php` و `routes/web.php` و `routes/api/v1.php`.
* **المشكلة الواقعية:** مسارات استدعاء الـ AI التوليدي كانت مفتوحة دون قيود، مما يسمح لأي مستخدم بإرسال مئات الطلبات وإفلاس حساب الـ API (Financial DoS).

### 🔴 الكود قبل (Before):
```php
// routes/web.php
Route::post('/career-plan/generate', [CareerPlanController::class, 'generate'])->name('career-plan.generate');
Route::put('/profile/optimize-bio', [ProfileController::class, 'optimizeBio'])->name('profile.optimize-bio');
// بدون أي Throttle middleware!
```

### 🟢 الكود بعد (After):
```php
// app/Providers/AppServiceProvider.php
RateLimiter::for('career-plan-generation', function (Request $request) {
    $user = $request->user();
    $key = $user ? "career-plan:{$user->id}" : 'career-plan:'.$request->ip();

    return [
        Limit::perHour(5)->by($key)->response(function (Request $request, array $headers) {
            return response()->json([
                'message' => 'Too many career plan requests. Max 5 plans per hour.',
            ], 429, $headers);
        }),
        Limit::perDay(15)->by($key),
    ];
});

// routes/web.php
Route::post('/career-plan/generate', [CareerPlanController::class, 'generate'])
    ->middleware('throttle:career-plan-generation')
    ->name('career-plan.generate');

Route::put('/profile/optimize-bio', [ProfileController::class, 'optimizeBio'])
    ->middleware('throttle:ai-bio-optimizer')
    ->name('profile.optimize-bio');
```
* **الأثر والتعقيد:** خوارزمية Token Bucket / Sliding Window بزمن فحص $O(1)$ ومساحة $O(U)$ لمنع استنزاف الموارد.

---

## 4️⃣ المسألة 8: Skill Dependency Resolver (DAG & Kahn's Algorithm)
* **الموقع:** `app/Services/SkillDependencyResolver.php` ومدمجة في `CareerPlanService.php` و `GenerateCareerPlanJob.php`.
* **المشكلة الواقعية:** نماذج الذكاء الاصطناعي لا تملك محرك فحص بياني؛ فكانت تقترح أحياناً مهارات متقدمة (مثل Kubernetes) قبل أساسياتها (مثل Docker و Linux) أو تقع في حلقات مفرغة (Circular Dependencies).

### 🔴 الكود قبل (Before):
```php
// يتم تخزين المهارات والمسار المقترح من الـ AI مباشرة كنص دون أي ترتيب طوبولوجي أو فحص تبعيات
$this->careerPlan->update([
    'missing_skills' => $response['missing_skills'] ?? [],
    'improvement_plan' => $response['improvement_plan'] ?? '',
]);
```

### 🟢 الكود بعد (After):
```php
// app/Services/SkillDependencyResolver.php
class SkillDependencyResolver
{
    /**
     * ترتيب المهارات واكتشاف الـ Cycles باستخدام Directed Acyclic Graph + Kahn's Algorithm
     */
    public function resolve(array $dependencies): array
    {
        $adjacencyList = [];
        $inDegree = [];

        // 1. بناء قائمة التجاور وحساب In-Degree لكل مهارة
        foreach ($dependencies as $skill => $prerequisites) {
            $inDegree[$skill] = $inDegree[$skill] ?? 0;
            foreach ($prerequisites as $prereq) {
                $adjacencyList[$prereq][] = $skill;
                $inDegree[$skill]++;
            }
        }

        // 2. تجميع المهارات المستقلة ذات In-Degree = 0 في الطابور الأولي
        $queue = array_keys(array_filter($inDegree, fn($deg) => $deg === 0));
        $stages = []; // مراحل التعلم المتوازية (Parallel Waves)
        $processedCount = 0;

        // 3. المعالجة مرحلة بمرحلة (Level-by-Level Traversal)
        while (!empty($queue)) {
            $currentWave = $queue;
            $queue = [];
            $stages[] = $currentWave;

            foreach ($currentWave as $skill) {
                $processedCount++;
                foreach ($adjacencyList[$skill] ?? [] as $dependent) {
                    $inDegree[$dependent]--;
                    if ($inDegree[$dependent] === 0) {
                        $queue[] = $dependent;
                    }
                }
            }
        }

        // 4. اكتشاف الحلقات المفرغة (Cycle Detection)
        $hasCycle = ($processedCount < count($inDegree));

        return ['stages' => $stages, 'has_cycle' => $hasCycle];
    }
}
```
* **الأثر والتعقيد:** Time Complexity: $O(V + E)$، يضمن بناء مسار تعليمي منطقي مرتب زمنياً واستخراج المهارات القابلة للدراسة بالتوازي.

---

## 5️⃣ المسألة 16: Single Execution of a Scheduled Job Across Multiple Servers
* **الموقع:** `routes/console.php`.
* **المشكلة الواقعية:** عند تشغيل النظام في بيئة إنتاجية موزعة (عدة خوادم أو حاويات Docker)، تتكرر مهام الصيانة وتنظيف الخطط العالقة على كل خادم في نفس الدقيقة مما يسبب تصادماً وتكراراً غير مرغوب فيه.

### 🔴 الكود قبل (Before):
```php
// routes/console.php
// لا توجد أي مهمة مجدولة لتنظيف الخطط العالقة أو حماية متعددة الخوادم
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
});
```

### 🟢 الكود بعد (After):
```php
// routes/console.php
use App\Models\CareerPlan;
use App\Enums\CareerPlanStatus;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Log;

/**
 * مهمة صيانة دورية لتنظيف الخطط العالقة بحالة Pending
 * .onOneServer() يضمن تشغيل المهمة على خادم واحد فقط في البيئات الموزعة عبر قفل موزع.
 * .withoutOverlapping() يمنع تداخل دورات التنفيذ.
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
        Log::warning("Released {$stalePlansCount} stale pending career plans.");
    }
})
    ->name('cleanup-stale-career-plans')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping(10);
```
* **الأثر والتعقيد:** Distributed Mutex عبر الذاكرة المشتركة بزمن $O(1)$، يلغي خطر ازدواجية تشغيل المهام بين الخوادم.
