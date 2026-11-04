# خطة التطبيق العملي لمسائل الـ Problem Solving على مشروع Gaply 🚀

> **المشروع المستهدف:** منصة Gaply (منصة الذكاء الاصطناعي لتحليل الفجوة المهنية وتوليد خطط التطوير المهني وأسئلة المقابلات).  
> **المرجع المعتمد:** ملف `problem_solving_solutions_1-17.md`.  
> **الهدف:** اختيار 5 مشاكل واقعية موجودة في بنية مشروع Gaply الحالية وتطبيق حلول هندسية عملية عليها (Real-world Implementation) وفق معايير هندسة البرمجيات والأنظمة الموزعة.

---

## 📌 فهرس المشاكل الخمس المختارة وتوزيعها في المشروع

| # | رقم المسألة في الملف | عنوان المسألة | أين توجد في مشروع Gaply؟ | الأثر والمخاطر الواقعية (Real-world Risk) |
|---|---|---|---|---|
| **1** | **المسألة 15** | Concurrent Execution & Race Condition Prevention | `CareerPlanController@generate` و `CareerPlanService@getInterviewQuestions` | إطلاق طلبات توليد متكررة لنفس المستخدم واستهلاك رصيد AI مضاعف وخطأ TOCTOU في الكاش. |
| **2** | **المسألة 17** | Retry Strategy for an Unstable External API | `GenerateCareerPlanJob` و `GenerateInterviewQuestionsJob` و `CareerGapAgent` | فشل الجوب وضياع الخطة نهائياً عند حدوث أخطاء شبكة أو تجاوز معدل الطلبات (HTTP 429/503) من مزودي الـ AI. |
| **3** | **المسألة 13** | Design a Scalable Rate Limiter | `routes/web.php` و `routes/api/v1.php` (مسارات استدعاء الـ AI) | استنزاف مالي لتوكنز الذكاء الاصطناعي (FDoS) وهجمات حجب الخدمة عبر تكرار طلبات التوليد السريعة. |
| **4** | **المسألة 8** | Dependency Resolver (DAG & Kahn's Algorithm) | `CareerGapAgent` (تعليمات بناء الخطة الأسبوعية) و `CareerPlanService` | قيام الذكاء الاصطناعي باقتراح مهارات متقدمة قبل متطلباتها الأساسية أو الوقوع في حلقات مفرغة (Circular Dependencies). |
| **5** | **المسألة 16** | Single Execution of a Scheduled Job Across Multi-Servers | `routes/console.php` (تنظيف الخطط العالقة وتحديث مؤشرات المهارات دورياً) | تكرار تنفيذ المهام الدورية على عدة خوادم أو كونسول في نفس اللحظة وازدواجية العمليات وضياع الموارد. |

---

## 🔍 التفصيل الهندسي والتطبيق العملي للمشاكل الـ 5

---

### المشكلة الأولى: حالات السباق والتزامن (Race Conditions & Concurrency Control)
> **مطابقة لـ:** المسألة الخامسة عشرة (`Concurrent Withdrawals & Race Condition Prevention`)

#### 1. أين توجد المشكلة في الكود؟
تظهر هذه المشكلة في موضعين حرجين:
1. **توليد الخطة المهنية في [CareerPlanController.php](file:///e:/Courses/UCAS/Code/Gaply/app/Http/Controllers/CareerPlanController.php#L56-L76):**
   الدالة `generate()` تستقبل طلب التوليد وتنشئ سجلاً بحالة `Pending` وتطلق جوب الخلفية `GenerateCareerPlanJob`:
   إذا قام المستخدم بالنقر المزدوج السريع على زر "Generate" (Double Submit) أو أرسل طلبي API متزامنين، سيمر الطلبان في نفس اللحظة قبل أن يرى أي منهما سجل الآخر، مما يؤدي إلى:
   - إنشاء خطتين بحالة `Pending`.
   - إطلاق وظيفتين ثقيلتين في طابور العمليات (Queue) لنفس المستخدم لنفس الوظيفة، مما يضاعف استهلاك رصيد OpenRouter / Groq.
   - عند اكتمال الجوبين، يتدخل الـ `CareerPlanObserver` ويحذف أحدهما عشوائياً تاركاً أثراً غير متوقع (`deleteOldPlans`).
2. **فحص الكاش لأسئلة المقابلات في [CareerPlanService.php](file:///e:/Courses/UCAS/Code/Gaply/app/Services/CareerPlanService.php#L62-L66):**
   ```php
   if (!Cache::has($pendingKey)) {
       Cache::put($pendingKey, true, now()->addMinutes(5));
       GenerateInterviewQuestionsJob::dispatch($skillName, $targetJob);
   }
   ```
   هذا النمط هو **Check-then-act** وهو ثغرة تسابق كلاسيكية معروفة بـ **TOCTOU (Time-of-Check to Time-of-Use)**. لو وصلت عمليتان متزامنتان في نفس جزء الثانية، ستقوم كلتاهما بقراءة `Cache::has() = false` وتدخلان معاً وتطلقان نفس الجوب مرتين.

#### 2. الحل الهندسي المقترح (Concrete Solution):
- **في مستوى الكاش:** استبدال `has()` و `put()` بعملية ذرية واحدة **Atomic Operation** عبر `Cache::add()` (التي تعادل أمر `SETNX` في الذاكرة الموزعة)، أو استخدام **Atomic Lock** (`Cache::lock()`).
- **في مستوى توليد الخطة:** استخدام **Database Pessimistic Lock** أو **Distributed Lock** على معرف المستخدم لمنع إطلاق أي خطة جديدة أثناء وجود خطة قيد المعالجة.

```php
// تطبيق في CareerPlanService.php:
public function generateForUser(User $user): CareerPlan
{
    // استخدام Atomic Lock لمنع تكرار طلب التوليد بالتزامن لنفس المستخدم
    return Cache::lock("generate_career_plan:{$user->id}", 30)->get(function () use ($user) {
        return DB::transaction(function () use ($user) {
            // فحص ذري مع قفل تشاؤمي
            $hasPending = $user->careerPlans()
                ->where('status', CareerPlanStatus::Pending)
                ->lockForUpdate()
                ->exists();

            if ($hasPending) {
                throw new \Exception('A career plan generation is already in progress.', 409);
            }

            $careerPlan = $user->careerPlans()->create([
                'target_job' => $user->target_job,
                'status' => CareerPlanStatus::Pending,
            ]);

            GenerateCareerPlanJob::dispatch($user, $careerPlan)->afterCommit();

            return $careerPlan;
        });
    }) ?? throw new \Exception('Please wait, your request is currently processing.', 429);
}

// حل مشكلة فحص أسئلة المقابلات الذري:
public function getInterviewQuestions(string $skillName, string $targetJob): array
{
    $hash = md5(strtolower($skillName) . '_' . strtolower($targetJob));
    $cacheKey = 'interview_questions:' . $hash;
    $pendingKey = 'interview_questions_pending:' . $hash;

    if ($questions = Cache::get($cacheKey)) {
        return ['status' => 'cached', 'questions' => $questions];
    }

    // Cache::add هي عملية ذرية تعيد true فقط إذا لم يكن المفتاح موجوداً مسبقاً
    if (Cache::add($pendingKey, true, now()->addMinutes(5))) {
        GenerateInterviewQuestionsJob::dispatch($skillName, $targetJob);
    }

    return ['status' => 'pending'];
}
```

---

### المشكلة الثانية: استراتيجية إعادة المحاولة عند تعطل مزودي الذكاء الاصطناعي (Retry Strategy for Unstable External AI APIs)
> **مطابقة لـ:** المسألة السابعة عشرة (`Retry Strategy for an Unstable External API`)

#### 1. أين توجد المشكلة في الكود؟
- في ملفات وظائف الخلفية ومكالمات الـ AI:
  - [GenerateCareerPlanJob.php](file:///e:/Courses/UCAS/Code/Gaply/app/Jobs/GenerateCareerPlanJob.php#L30-L46)
  - [GenerateInterviewQuestionsJob.php](file:///e:/Courses/UCAS/Code/Gaply/app/Jobs/GenerateInterviewQuestionsJob.php#L28-L45)
  - [CareerGapAgent.php](file:///e:/Courses/UCAS/Code/Gaply/app/Ai/Agents/CareerGapAgent.php#L23-L29)
- **موطن الخلل:**
  - يتم استدعاء مزودات الـ LLM الخارجية (OpenRouter, Groq, Gemini) داخل الـ Job دون أي إعداد لخصائص المحاولات المتكررة (`$tries`) أو استراتيجية التراجع الزمني التراكمي (**Exponential Backoff**).
  - إذا واجه خادم الذكاء الاصطناعي تذبذباً في الشبكة، أو تجاوز حدود الاستهلاك (HTTP 429 Too Many Requests)، أو انقطاعاً لحظياً (HTTP 503 Service Unavailable)، سيفشل الـ Job فوراً ويسقط في جدول `failed_jobs`.
  - الأخطر من ذلك: تبقى الخطة في قاعدة البيانات عالقة بحالة `Pending` إلى الأبد! ويدخل المستخدم إلى شاشة [career-plan.processing](file:///e:/Courses/UCAS/Code/Gaply/app/Http/Controllers/CareerPlanController.php#L41-L51) في انتظار دائم لا ينتهي.

#### 2. الحل الهندسي المقترح (Concrete Solution):
1. تطبيق استراتيجية **Exponential Backoff مع Jitter** ووضع سقف أقصى للمحاولات (Retry Budget).
2. معالجة حالة الفشل النهائي (`failed(\Throwable $exception)`) لتحديث حالة الخطة وإشعار المستخدم بدلاً من التعليق الأبدي.
3. التمييز بين الأخطاء القابلة للإعادة (Transient Errors مثل 429 و 503) والأخطاء غير القابلة للإعادة (مثل 401 Unauthorized أو مدخلات غير صحيحة).

```php
// تطبيق في GenerateCareerPlanJob.php:
namespace App\Jobs;

use App\Ai\Agents\CareerGapAgent;
use App\Enums\CareerPlanStatus;
use App\Models\CareerPlan;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GenerateCareerPlanJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    // أقصى عدد محاولات
    public int $tries = 3;

    // مهلة الجوب الأقصى
    public int $timeout = 120;

    /**
     * حساب فترات الانتظار بتراجع أسي مع عشوائية (Exponential Backoff with Jitter)
     */
    public function backoff(): array
    {
        // المحاولة 1 بعد ~5 ثواني، المحاولة 2 بعد ~20 ثانية، المحاولة 3 بعد ~60 ثانية
        return [
            5 + rand(1, 3),
            20 + rand(2, 6),
            60 + rand(5, 15),
        ];
    }

    public function handle(): void
    {
        $this->user->load('skills');

        $response = CareerGapAgent::make($this->user)->prompt(
            "Perform a full career gap analysis for this candidate who wants to become a {$this->user->target_job}."
        );

        $this->careerPlan->update([
            'missing_skills' => $response['missing_skills'] ?? [],
            'market_requirements' => $response['market_requirements'] ?? [],
            'readiness_score' => $response['readiness_score'] ?? 0,
            'gap_summary' => $response['gap_summary'] ?? '',
            'improvement_plan' => $response['improvement_plan'] ?? '',
            'status' => CareerPlanStatus::Active,
        ]);
    }

    /**
     * معالجة الفشل النهائي عند استنفاد جميع المحاولات
     */
    public function failed(?\Throwable $exception): void
    {
        Log::error("Failed to generate career plan for user {$this->user->id}: " . $exception?->getMessage());

        // تحديث الخطة حتى لا تظل عالقة بحالة Pending للأبد
        $this->careerPlan->update([
            'status' => CareerPlanStatus::Completed, // أو إنشاء حالة Failed
            'gap_summary' => 'We encountered a temporary issue while communicating with our AI provider. Please try again.',
        ]);
    }
}
```

---

### المشكلة الثالثة: نظام تحديد معدل الطلبات القابل للتوسع (Scalable Rate Limiter for AI Endpoints)
> **مطابقة لـ:** المسألة الثالثة عشرة (`Design a Scalable Rate Limiter`)

#### 1. أين توجد المشكلة في الكود؟
- في ملفات التوجيه:
  - [routes/web.php](file:///e:/Courses/UCAS/Code/Gaply/routes/web.php#L33): `POST /career-plan/generate`
  - [routes/web.php](file:///e:/Courses/UCAS/Code/Gaply/routes/web.php#L38): `PUT /profile/optimize-bio`
  - [routes/api/v1.php](file:///e:/Courses/UCAS/Code/Gaply/routes/api/v1.php#L8): `POST /api/v1/career-plans/generate`
- **موطن الخلل:**
  - هذه المسارات ترتبط مباشرة بنماذج ذكاء اصطناعي مكلفة جداً مالياً وتستغرق معالجة طويلة (High Latency + High Token Cost).
  - حالياً، لا يوجد عليها أي **Throttle / Rate Limiter** مخصص.
  - يستطيع أي مستخدم كتابة Script بسيط أو النقر المتكرر لطلب 500 خطة أو تحسين النبذة 100 مرة في الدقيقة، مما يؤدي إلى:
    1. استنزاف كامل لميزانية الـ API Key في دقائق (Financial Exhaustion).
    2. إغراق طابور المهام (Queue Starvation) مما يعطل المنصة عن بقية المستخدمين.

#### 2. الحل الهندسي المقترح (Concrete Solution):
- تطبيق **Sliding Window Counter / Token Bucket Rate Limiter**:
  - ضبط حد أقصى لتوليد الخطط: 3 طلبات كل ساعة لكل مستخدم، مع سقف 5 طلبات في اليوم.
  - ضبط حد أقصى لتحسين السيرة الذاتية (Bio Optimizer): 5 طلبات في الدقيقة لكل مستخدم.
  - دعم السيرفرات المتعددة عبر استخدام مخزن مركزي (Redis أو Database Cache) بزمن اتخاذ قرار $O(1)$.
  - إرجاع استجابة واضحة برمز HTTP 429 مع هيدر `Retry-After`.

```php
// تطبيق في app/Providers/AppServiceProvider.php:
namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Rate limiter مخصص لتوليد الخطط المهنية الباهظة
        RateLimiter::for('career-plan-generation', function (Request $request) {
            $user = $request->user();
            $key = $user ? "career-plan:{$user->id}" : $request->ip();

            return [
                Limit::perHour(3)->by($key)->response(function () {
                    return response()->json([
                        'message' => 'Too many career plan requests. You can only generate 3 plans per hour.',
                    ], 429);
                }),
                Limit::perDay(6)->by($key),
            ];
        });

        // Rate limiter مخصص لـ AI Bio Optimizer
        RateLimiter::for('ai-bio-optimizer', function (Request $request) {
            $user = $request->user();
            $key = $user ? "bio-opt:{$user->id}" : $request->ip();

            return Limit::perMinute(5)->by($key)->response(function () {
                return back()->withErrors(['error' => 'Rate limit exceeded. Please wait 1 minute before optimizing your bio again.']);
            });
        });
    }
}
```

```php
// تطبيق في routes/web.php و routes/api/v1.php:
Route::post('/career-plan/generate', [CareerPlanController::class, 'generate'])
    ->middleware('throttle:career-plan-generation')
    ->name('career-plan.generate');

Route::put('/profile/optimize-bio', [ProfileController::class, 'optimizeBio'])
    ->middleware('throttle:ai-bio-optimizer')
    ->name('profile.optimize-bio');
```

---

### المشكلة الرابعة: محلل التبعيات والترتيب الطوبولوجي لمهارات الخطة (Skill Dependency Resolver via Kahn's Algorithm)
> **مطابقة لـ:** المسألة الثامنة (`Dependency Resolver`)

#### 1. أين توجد المشكلة في الكود؟
- في وكيل الذكاء الاصطناعي [CareerGapAgent.php](file:///e:/Courses/UCAS/Code/Gaply/app/Ai/Agents/CareerGapAgent.php#L56-L70):
  يطلب الوكيل من الـ LLM صياغة خطة أسبوعية بالـ Markdown مباشرة دون وجود أي Validation منطقي أو هيكلي لتراتبية المهارات:
  `Create a detailed, actionable week-by-week improvement plan (3-6 months)...`
- **موطن الخلل:**
  - نماذج الذكاء الاصطناعي لا تملك محرك فحص بياني (Graph Engine). كثيراً ما ينتج الذكاء خطة تطلب من المستخدم تعلم تقنية متقدمة قبل أساسياتها (مثلاً: دراسة "Kubernetes" في الأسبوع 1 قبل دراسة "Docker" في الأسبوع 4، أو دراسة "Advanced Laravel Microservices" قبل "Object-Oriented PHP").
  - في بعض الحالات المعقدة، تقع اقتراحات الـ AI في **تبعية دائرية (Circular Dependency)**: (مشروع مهارة A يعتمد على B، بينما مهارة B تفترض دراسة A أولاً).

#### 2. الحل الهندسي المقترح (Concrete Solution):
- بناء خدمة `SkillDependencyResolver` في المسار `app/Services/SkillDependencyResolver.php` تستخدم خوارزمية **Kahn's Algorithm (Topological Sort)** المعتمدة على **Directed Acyclic Graph (DAG)**:
  1. تمثيل المهارات كـ Vertices (Nodes) وعلاقات المتطلبات السابقة كـ Edges.
  2. حساب الـ `In-Degree` لكل مهارة.
  3. استخراج المهارات المستقلة الممكن تعلمها بالتوازي أولاً (`In-Degree = 0`) كـ **Parallel Learning Waves**.
  4. فحص واكتشاف الحلقات المفرغة (**Cycle Detection**) لمنع أي خطط مستحيلة التنفيذ.

```php
// تطبيق في app/Services/SkillDependencyResolver.php:
namespace App\Services;

class SkillDependencyResolver
{
    /**
     * ترتيب المهارات زمنياً واكتشاف التبعيات الدائرية باستخدام Kahn's Algorithm
     *
     * @param array<string, array<string>> $dependencies مصفوفة: المهارة => قائمة المتطلبات السابقة
     * @return array{stages: array<int, array<string>>, has_cycle: bool}
     */
    public function resolve(array $dependencies): array
    {
        $adjList = [];     // قائمة التجاور: المتطلب السابق -> المهارات اللاحقة
        $inDegree = [];    // عدد المتطلبات المتبقية لكل مهارة

        // تهيئة العقد
        foreach ($dependencies as $skill => $prereqs) {
            $inDegree[$skill] = 0;
            $adjList[$skill] = [];
        }

        // بناء الـ Graph وحساب In-Degree
        foreach ($dependencies as $skill => $prereqs) {
            foreach ($prereqs as $prereq) {
                if (!isset($adjList[$prereq])) {
                    $adjList[$prereq] = [];
                    $inDegree[$prereq] = 0;
                }
                $adjList[$prereq][] = $skill;
                $inDegree[$skill]++;
            }
        }

        // وضع المهارات التي لا تتطلب أي مسبقات في الطابور الأولي
        $queue = [];
        foreach ($inDegree as $skill => $deg) {
            if ($deg === 0) {
                $queue[] = $skill;
            }
        }

        $stages = []; // مراحل التعلم المتوازية (Parallel Waves)
        $processedCount = 0;

        while (!empty($queue)) {
            $currentStage = $queue;
            $queue = [];
            $stages[] = $currentStage;

            foreach ($currentStage as $skill) {
                $processedCount++;
                foreach ($adjList[$skill] as $dependentSkill) {
                    $inDegree[$dependentSkill]--;
                    if ($inDegree[$dependentSkill] === 0) {
                        $queue[] = $dependentSkill;
                    }
                }
            }
        }

        $hasCycle = ($processedCount < count($inDegree));

        return [
            'stages' => $stages,
            'has_cycle' => $hasCycle,
        ];
    }
}
```

---

### المشكلة الخامسة: تنفيذ المهام المجدولة الفردية عبر خوادم متعددة (Single Execution of a Scheduled Job Across Multi-Servers)
> **مطابقة لـ:** المسألة السادسة عشرة (`Single Execution of a Scheduled Job Across Multiple Servers`)

#### 1. أين توجد المشكلة في الكود؟
- في `routes/console.php` ومهام الصيانة الدورية لمنصة Gaply.
- **موطن الخلل:**
  - يحتاج النظام إلى مهام صيانة مجدولة دورياً:
    1. **تنظيف الخطط العالقة (Cleanup Stale Pending Plans):** إذا تعطل السيرفر أو مات الجوب بسبب Timeout خارجي ولم يُحدث الخطة، تظل بحالة `Pending`. يلزم مهمة دورية كل 15 دقيقة تفحص الخطط العالقة وتلغيها أو تعيد تشغيلها.
    2. **تحديث إحصائيات المهارات الشائعة ومؤشرات السوق (Sync Market Trends).**
  - عند تشغيل Gaply في بيئة إنتاجية حقيقية تتضمن خوادم متعددة (Distributed Server Cluster / Docker Swarm / Kubernetes Pods) خلف Load Balancer:
    إذا شغل كل سيرفر أداة `php artisan schedule:run` كل دقيقة، فستقوم جميع السيرفرات بتنفيذ نفس مهمة الصيانة وتحديث السوق في نفس الدقيقة (مثلاً 5 مرات متزامنة)، مما يسبب:
    - تنازع وتعارض في تعديل سجلات قاعدة البيانات (Deadlocks).
    - مضاعفة الحمل على قاعدة البيانات ومزودي الـ AI دون أي فائدة.

#### 2. الحل الهندسي المقترح (Concrete Solution):
- تطبيق نمط **Distributed Scheduled Job Lock** باستخدام توجيه Laravel المدمج:
  `onOneServer()` و `withoutOverlapping()`.
- ربط الـ Cache Store بمخزن مركزي مشترك (Redis أو Database Cache المحمي بجدول `cache_locks`)، مع تحديد مدة صلاحية للقفل (Lease Timeout) لمنع موت القفل إذا تعطل السيرفر أثناء التنفيذ.

```php
// تطبيق في routes/console.php:
use App\Models\CareerPlan;
use App\Enums\CareerPlanStatus;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Log;

// تنظيف الخطط المهنية العالقة بحالة Pending لأكثر من 20 دقيقة
Schedule::call(function () {
    $staleTime = now()->subMinutes(20);

    $updatedCount = CareerPlan::where('status', CareerPlanStatus::Pending)
        ->where('created_at', '<', $staleTime)
        ->update([
            'status' => CareerPlanStatus::Completed,
            'gap_summary' => 'Analysis timed out. Please click generate to try again.',
        ]);

    if ($updatedCount > 0) {
        Log::warning("Cleaned up {$updatedCount} stale career plans.");
    }
})
->name('cleanup-stale-career-plans')
->everyFifteenMinutes()
->onOneServer()             // ضمان التنفيذ على سيرفر واحد فقط في البيئات الموزعة
->withoutOverlapping(10);   // منع تداخل الدورة مع الدورة السابقة إذا استغرقت وقتاً طويلاً
```

---

## 📅 خطة التنفيذ الميداني قبل موعد التسليم (الخميس)

```mermaid
flowchart TD
    D1["اليوم 1: سباق التزامن ومحرك الكاش (المسألة 15)"] --> D2["اليوم 2: استراتيجية مرونة الذكاء الاصطناعي (المسألة 17)"]
    D2 --> D3["اليوم 3: محدد معدل الطلبات وحماية التوكنز (المسألة 13)"]
    D3 --> D4["اليوم 4: تراتبية المهارات عبر Kahn's Algorithm (المسألة 8)"]
    D4 --> D5["اليوم 5: الجدولة الموزعة والاختبارات النهائية (المسألة 16)"]
```

### جدول الخطوات الميدانية:
1. **الخطوة الأولى (المسألة 15):** تعديل `CareerPlanService.php` لإدراج `Cache::add` الذري في فحص الأسئلة واستخدام `Cache::lock` / `DB::transaction` في توليد الخطط.
2. **الخطوة الثانية (المسألة 17):** تحديث `GenerateCareerPlanJob.php` و `GenerateInterviewQuestionsJob.php` بإضافة `$tries = 3` واستراتيجية `backoff()` مع Jitter ودالة `failed()`.
3. **الخطوة الثالثة (المسألة 13):** تسجيل الـ RateLimiters في `AppServiceProvider.php` وربطها بالمسارات في `routes/web.php` و `routes/api/v1.php`.
4. **الخطوة الرابعة (المسألة 8):** كتابة خدمة `SkillDependencyResolver.php` واختبارها عبر Kahn's Algorithm لترتيب مهارات الخطة قبل حفظها.
5. **الخطوة الخامسة (المسألة 16):** إضافة المهمة المجدولة في `routes/console.php` وتفعيل `onOneServer()` و `withoutOverlapping()`.
6. **الخطوة السادسة:** تشغيل اختبارات PHPUnit للتأكد من سلامة جميع أجزاء المشروع قبل التسليم النهائي.

