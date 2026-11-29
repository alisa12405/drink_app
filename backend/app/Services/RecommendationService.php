<?php

namespace App\Services;

use App\Contracts\VectorIndexInterface;
use App\Enums\OrderStatus;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\RecommendationLog;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\Cache\DrinkCatalogCacheService;
use App\Services\Cache\RecommendationCacheService;
use App\Services\Recommendation\ContextPopularityService;
use App\Services\Recommendation\DiversityRanker;
use App\Services\Recommendation\ExperimentBucketer;
use App\Services\Recommendation\HybridScoringService;
use App\Services\Telemetry\LlmBudgetGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecommendationService
{
    public function __construct(
        private readonly WeatherService $weatherService,
        private readonly LocationService $locationService,
        private readonly RecommendationReranker $reranker,
        private readonly DrinkAllergyFilterService $allergyFilterService,
        private readonly HybridScoringService $hybridScoringService,
        private readonly DiversityRanker $diversityRanker,
        private readonly ContextPopularityService $contextPopularityService,
        private readonly ExperimentBucketer $experimentBucketer,
        private readonly DrinkCatalogCacheService $catalogCache,
        private readonly VectorIndexInterface $vectorIndex,
        private readonly RecommendationCacheService $recommendationCache,
        private readonly LlmBudgetGuard $budgetGuard,
    ) {}

    /**
     * Public, non-personalized context shown before a user requests recommendations.
     *
     * @return array<string, mixed>
     */
    public function context(?float $lat = null, ?float $lon = null): array
    {
        $hasCoordinates = $lat !== null && $lon !== null;
        $weather = $hasCoordinates
            ? $this->weatherService->getCurrentWeather($lat, $lon)
            : null;
        $location = $hasCoordinates
            ? $this->locationService->resolve($lat, $lon)
            : null;
        $now = now((string) config('services.recommendation.timezone', 'Asia/Ho_Chi_Minh'));

        return [
            'current_time' => $now->format('H:i'),
            'current_date' => $now->format('d/m/Y'),
            'hour' => (int) $now->format('G'),
            'weather' => $weather['weather'] ?? null,
            'temperature' => $weather['temperature'] ?? null,
            'location_used' => $hasCoordinates,
            'location_name' => $location['label'] ?? null,
            'location_ward' => $location['ward'] ?? null,
            'location_city' => $location['city'] ?? null,
            'suggestion' => $this->basicSuggestion(
                (int) $now->format('G'),
                $weather['temperature'] ?? null,
            ),
        ];
    }

    /**
     * @return array{recommendations: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function recommend(
        User $user,
        ?float $lat = null,
        ?float $lon = null,
        ?string $occasion = null,
        ?string $strategyOverride = null,
        bool $refresh = false,
    ): array {
        $startedAt = hrtime(true);
        $context = $this->context($lat, $lon);
        $context['occasion'] = $occasion;
        $preference = $user->preference()->first();

        $cacheKey = $this->recommendationCache->buildKey($user, $preference, $context, $occasion, $strategyOverride);
        if (! $refresh) {
            $cached = $this->recommendationCache->get($cacheKey, $context, $this->elapsedMs($startedAt));
            if ($cached !== null) {
                return $cached;
            }
        }

        $allDrinks = $this->catalogCache->getAvailableDrinks();
        if ($allDrinks->isEmpty()) {
            return $this->emptyResult($context, $this->elapsedMs($startedAt));
        }

        $allergyFiltered = $this->allergyFilterService->filter($allDrinks, $preference);
        $safeDrinks = $allergyFiltered['safe'];
        $removedByAllergy = $allergyFiltered['removed_count'];

        if ($safeDrinks->isEmpty()) {
            $filterSummary = [
                'total_available' => $allDrinks->count(),
                'removed_by_allergy' => $removedByAllergy,
                'removed_by_temperature' => 0,
                'remaining_candidates' => 0,
            ];
            $context['filter_summary'] = $filterSummary;

            return $this->allergyFilteredEmptyResult($context, $filterSummary, $this->elapsedMs($startedAt));
        }

        [$forcedStrategy, $experimentVariant] = $this->resolveStrategyAndVariant($user, $strategyOverride);

        $drinks = $forcedStrategy === 'popular'
            ? $safeDrinks
            : $this->temperatureCandidates($safeDrinks, $context['temperature']);
        $removedByTemperature = $safeDrinks->count() - $drinks->count();
        $filterSummary = [
            'total_available' => $allDrinks->count(),
            'removed_by_allergy' => $removedByAllergy,
            'removed_by_temperature' => $removedByTemperature,
            'remaining_candidates' => $drinks->count(),
        ];
        $context['filter_summary'] = $filterSummary;

        $profileVector = $preference?->profile_embedding ?? [];
        $hasSemanticRanking = $this->hasUsableSemanticData($profileVector, $drinks);
        $budgetGuarded = false;

        if (in_array($forcedStrategy, ['popular', 'rule_based', 'semantic_only'], true)) {
            $candidates = match ($forcedStrategy) {
                'popular' => $this->scorePopularCandidates($drinks, $context),
                'rule_based' => $this->scoreRuleCandidates($drinks, $preference, $context),
                'semantic_only' => $this->scoreSemanticCandidates($drinks, $preference, $profileVector, $hasSemanticRanking),
            };
            $userTier = null;
            $weights = null;
            $strategy = $forcedStrategy;
            $llmRanked = null;
            $isFallback = false;
        } else {
            $scored = $this->hybridScoringService->scoreCandidates(
                $user,
                $preference,
                $drinks,
                $context,
                $hasSemanticRanking,
            );
            $userTier = $scored['user_tier'];
            $weights = $scored['weights'];
            $candidates = $this->diversityRanker->select($scored['candidates']);
            $context['user_tier'] = $userTier;

            if ($forcedStrategy === 'hybrid') {
                $strategy = 'hybrid';
                $llmRanked = null;
                $isFallback = false;
            } elseif (! $this->budgetGuard->canSpend()) {
                $budgetGuarded = true;
                $strategy = 'hybrid';
                $llmRanked = null;
                $isFallback = true;
            } else {
                $strategy = $forcedStrategy === 'hybrid_llm'
                    ? 'hybrid'
                    : ($hasSemanticRanking
                        ? 'semantic_fallback'
                        : ($preference === null ? 'popular_fallback' : 'profile_rule_fallback'));
                $llmRanked = null;
                $weatherProfile = $this->describeTemperature($context['temperature']);

                try {
                    $llmRanked = $this->reranker->rerank(
                        $candidates->all(),
                        $context,
                        array_values(array_filter($preference?->taste_tags ?? [])),
                        [
                            'sugar_level_default' => $preference?->sugar_level_default?->value,
                            'removed_by_allergy' => $removedByAllergy,
                            'weather_feeling' => $weatherProfile['feeling'] ?? null,
                            'weather_guidance' => $weatherProfile['guidance'] ?? null,
                        ],
                    );
                } catch (Throwable $exception) {
                    Log::warning('Recommendation rerank failed; fallback used.', [
                        'exception' => $exception::class,
                        'candidate_count' => $candidates->count(),
                    ]);
                }

                if ($llmRanked !== null) {
                    $strategy = 'hybrid_llm';
                    $isFallback = false;
                    $costUsd = (float) ($llmRanked['usage']['estimated_cost_usd'] ?? 0.0);
                    if ($costUsd > 0.0) {
                        $this->budgetGuard->recordCost($costUsd, 'recommendation_rerank');
                    }
                } else {
                    $isFallback = true;
                }
            }
        }

        [$rankedCandidates, $explanations] = $this->finalRanking($candidates, $llmRanked['recommendations'] ?? null, $context);

        $recommendations = $rankedCandidates->values()->map(
            fn (array $candidate, int $index): array => [
                'rank' => $index + 1,
                'drink' => $candidate['drink'],
                'score' => $candidate['score'],
                'score_breakdown' => $candidate['score_breakdown'] ?? null,
                'explanation' => $explanations[$candidate['drink_id']] ?? $this->fallbackExplanation($candidate, $context),
            ],
        )->all();

        $latencyMs = $this->elapsedMs($startedAt);
        $usage = is_array($llmRanked['usage'] ?? null) ? $llmRanked['usage'] : [];
        $telemetry = [
            'strategy' => $strategy,
            'experiment_variant' => $experimentVariant,
            'latency_ms' => $latencyMs,
            'llm_latency_ms' => $usage['llm_latency_ms'] ?? null,
            'prompt_tokens' => $usage['prompt_tokens'] ?? null,
            'completion_tokens' => $usage['completion_tokens'] ?? null,
            'estimated_cost_usd' => $usage['estimated_cost_usd'] ?? null,
        ];

        $logId = $this->writeLog(
            $user,
            $context,
            $candidates,
            $rankedCandidates,
            $llmRanked === null ? null : $explanations,
            $telemetry,
        );

        $result = [
            'recommendations' => $recommendations,
            'meta' => [
                'strategy' => $strategy,
                'experiment_variant' => $experimentVariant,
                'user_tier' => $userTier,
                'weights' => $weights,
                'fallback' => $isFallback,
                'cache_hit' => false,
                'budget_guarded' => $budgetGuarded,
                'context' => $context,
                'filter_summary' => $filterSummary,
                'recommendation_log_id' => $logId,
                'latency_ms' => $latencyMs,
                'llm_latency_ms' => $telemetry['llm_latency_ms'],
                'prompt_tokens' => $telemetry['prompt_tokens'],
                'completion_tokens' => $telemetry['completion_tokens'],
                'estimated_cost_usd' => $telemetry['estimated_cost_usd'],
                'reason_summary' => $llmRanked !== null && $llmRanked['summary'] !== ''
                    ? $llmRanked['summary']
                    : $this->reasonSummary($context, $preference, $strategy),
            ],
        ];

        $this->recommendationCache->put($cacheKey, $result);

        return $result;
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function resolveStrategyAndVariant(User $user, ?string $strategyOverride): array
    {
        if ($strategyOverride !== null && $strategyOverride !== '') {
            $normalized = match ($strategyOverride) {
                'rule' => 'rule_based',
                'semantic' => 'semantic_only',
                'popular', 'hybrid', 'hybrid_llm' => $strategyOverride,
                default => null,
            };

            if ($normalized !== null) {
                return [$normalized, 'admin_override'];
            }
        }

        if ($this->experimentBucketer->isEnabled()) {
            $variant = $this->experimentBucketer->resolveVariant($user);
            if ($variant !== null) {
                return [$this->experimentBucketer->strategyForVariant($variant), $variant];
            }
        }

        return [null, null];
    }

    /**
     * M1: Global popularity baseline (on allergy-safe menu for online safety).
     *
     * @param  Collection<int, Drink>  $drinks
     * @param  array<string, mixed>  $context
     * @return Collection<int, array<string, mixed>>
     */
    private function scorePopularCandidates(Collection $drinks, array $context): Collection
    {
        $quantities = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', OrderStatus::Done->value)
            ->whereIn('order_items.drink_id', $drinks->pluck('id')->all())
            ->selectRaw('order_items.drink_id, SUM(order_items.quantity) as total_qty')
            ->groupBy('order_items.drink_id')
            ->pluck('total_qty', 'drink_id')
            ->all();

        $maxQty = $quantities !== [] ? max(array_map('intval', $quantities)) : 0;
        $ctxScores = $this->contextPopularityService->scoresForContext($drinks, $context);

        return $drinks->map(function (Drink $drink) use ($quantities, $maxQty, $ctxScores): array {
            $qty = (int) ($quantities[$drink->id] ?? 0);
            $popNorm = $maxQty > 0 ? ($qty / $maxQty) : 0.0;
            $isBestSeller = in_array('best_seller', $drink->tags ?? [], true) ? 1.0 : 0.0;
            $ctx = (float) ($ctxScores[$drink->id] ?? 0.5);
            $score = round(($maxQty > 0 ? (0.75 * $popNorm + 0.15 * $isBestSeller + 0.10 * $ctx) : (0.60 * $isBestSeller + 0.40 * $ctx)), 4);

            return [
                'drink' => $drink,
                'drink_id' => $drink->id,
                'name' => $drink->name,
                'category' => $drink->category,
                'tags' => $drink->tags ?? [],
                'temperature_type' => $drink->temperature_type->value,
                'low_rated' => false,
                'score' => $score,
                'score_breakdown' => null,
            ];
        })
            ->sort(static fn (array $a, array $b): int => $b['score'] <=> $a['score'] ?: $a['drink_id'] <=> $b['drink_id'])
            ->take(10)
            ->values();
    }

    /**
     * M2: Rule-based context baseline (taste_tags + context popularity + best_seller).
     *
     * @param  Collection<int, Drink>  $drinks
     * @param  array<string, mixed>  $context
     * @return Collection<int, array<string, mixed>>
     */
    private function scoreRuleCandidates(Collection $drinks, ?UserPreference $preference, array $context): Collection
    {
        $tasteTags = array_values(array_filter($preference?->taste_tags ?? []));
        $ctxScores = $this->contextPopularityService->scoresForContext($drinks, $context);

        return $drinks->map(function (Drink $drink) use ($tasteTags, $ctxScores): array {
            $tagScore = $this->tagOverlap($tasteTags, $drink->tags ?? []);
            $ctxScore = (float) ($ctxScores[$drink->id] ?? 0.5);
            $bestSellerBonus = in_array('best_seller', $drink->tags ?? [], true) ? 0.10 : 0.0;
            $score = round(min(1.0, (0.55 * $tagScore) + (0.35 * $ctxScore) + $bestSellerBonus), 4);

            return [
                'drink' => $drink,
                'drink_id' => $drink->id,
                'name' => $drink->name,
                'category' => $drink->category,
                'tags' => $drink->tags ?? [],
                'temperature_type' => $drink->temperature_type->value,
                'low_rated' => false,
                'score' => $score,
                'score_breakdown' => null,
            ];
        })
            ->sort(static fn (array $a, array $b): int => $b['score'] <=> $a['score'] ?: $a['drink_id'] <=> $b['drink_id'])
            ->take(10)
            ->values();
    }

    /**
     * M3: Pure semantic cosine similarity baseline (tag overlap fallback when unembedded).
     *
     * @param  Collection<int, Drink>  $drinks
     * @param  float[]  $profileVector
     * @return Collection<int, array<string, mixed>>
     */
    private function scoreSemanticCandidates(
        Collection $drinks,
        ?UserPreference $preference,
        array $profileVector,
        bool $hasSemanticRanking,
    ): Collection {
        $tasteTags = array_values(array_filter($preference?->taste_tags ?? []));
        $semanticScores = $hasSemanticRanking
            ? $this->vectorIndex->scoreCandidates(
                $profileVector,
                $drinks->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all(),
                $this->extractFallbackVectors($drinks),
            )
            : [];

        return $drinks->map(function (Drink $drink) use ($tasteTags, $semanticScores, $hasSemanticRanking): array {
            $score = $hasSemanticRanking
                ? (float) ($semanticScores[$drink->id] ?? 0.0)
                : $this->tagOverlap($tasteTags, $drink->tags ?? []);

            return [
                'drink' => $drink,
                'drink_id' => $drink->id,
                'name' => $drink->name,
                'category' => $drink->category,
                'tags' => $drink->tags ?? [],
                'temperature_type' => $drink->temperature_type->value,
                'low_rated' => false,
                'score' => round($score, 4),
                'score_breakdown' => null,
            ];
        })
            ->sort(static fn (array $a, array $b): int => $b['score'] <=> $a['score'] ?: $a['drink_id'] <=> $b['drink_id'])
            ->take(10)
            ->values();
    }

    /**
     * @param  list<string>  $userTags
     * @param  array<int, string>  $drinkTags
     */
    private function tagOverlap(array $userTags, array $drinkTags): float
    {
        if ($userTags === [] || $drinkTags === []) {
            return 0.0;
        }

        $normalizedUser = array_values(array_unique(array_map('strtolower', $userTags)));
        $normalizedDrink = array_values(array_unique(array_map('strtolower', $drinkTags)));

        return min(1.0, count(array_intersect($normalizedUser, $normalizedDrink)) / count($normalizedUser));
    }

    private function elapsedMs(int $startedAt): int
    {
        return max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000));
    }

    private function basicSuggestion(int $hour, mixed $temperature): string
    {
        if (is_numeric($temperature)) {
            $temp = (float) $temperature;
            if ($temp >= 28) {
                return 'Trời đang khá nóng, ghé quán làm một ly trà trái cây hoặc nước ép mát lạnh để giải nhiệt ngay nhé bạn.';
            }
            if ($temp <= 18) {
                return 'Trời đang khá rét, một ly đồ uống nóng ấm bụng hoặc gọi ít đá, không đá sẽ dễ thưởng thức hơn nhiều đó bạn.';
            }
            if ($temp <= 22) {
                return 'Trời nay đang khá lạnh, bạn thử một món nóng cho ấm người hoặc gọi các món yêu thích ít đá cho êm họng nhé.';
            }
            if ($temp <= 25) {
                return 'Thời tiết hơi se lạnh dịu nhẹ, rất hợp để nhâm nhi một ly đồ uống ấm hoặc ít đá vị thanh nhẹ.';
            }
        }

        return match (true) {
            $hour < 10 => 'Chào buổi sáng! Bạn thử một ly cà phê thơm đậm hoặc món thanh nhẹ để khởi động ngày mới thật tỉnh táo nhé.',
            $hour < 14 => 'Giữa trưa rồi, bạn chọn một món cân bằng vị và vừa ngọt để nạp lại năng lượng cho buổi chiều nhé.',
            $hour < 18 => 'Buổi chiều tầm này rất hợp nhâm nhi một ly trà, cà phê hoặc món ít ngọt cho đỡ uể oải đó bạn.',
            default => 'Buổi tối rồi, bạn có thể chọn một món nhẹ nhàng, ít caffeine để thư giãn thoải mái hơn nhé.',
        };
    }

    /**
     * @return array{mode: string, feeling: string, guidance: string}|null
     */
    private function describeTemperature(mixed $temperature): ?array
    {
        if (! is_numeric($temperature)) {
            return null;
        }

        $temp = (float) $temperature;

        return match (true) {
            $temp <= 18 => [
                'mode' => 'very_cold',
                'feeling' => 'trời rét (rất lạnh)',
                'guidance' => 'Nhiệt độ <= 18°C, trời đang rất lạnh/rét theo cảm nhận thực tế tại Việt Nam. TUYỆT ĐỐI KHÔNG gọi là thời tiết mát mẻ và KHÔNG khuyên uống đồ mát lạnh giải nhiệt. Ưu tiên món nóng (hot) hoặc pha nóng (both); nếu món chỉ có bản lạnh (cold) thì khéo léo khuyên khách chọn không đá hoặc ít đá để không bị buốt họng.',
            ],
            $temp <= 22 => [
                'mode' => 'cold',
                'feeling' => 'trời lạnh',
                'guidance' => 'Nhiệt độ khoảng 18–22°C, trời đang lạnh theo cảm nhận thực tế tại Việt Nam (đặc biệt ở Hà Nội/miền Bắc). TUYỆT ĐỐI KHÔNG gọi là thời tiết mát mẻ và KHÔNG khuyên uống đồ mát lạnh giải nhiệt. Ưu tiên món nóng (hot) hoặc dùng nóng với món both; nếu món trong danh sách chỉ phục vụ lạnh (cold) thì gợi ý khách chọn ít đá hoặc không đá cho ấm họng.',
            ],
            $temp <= 25 => [
                'mode' => 'cool',
                'feeling' => 'trời se lạnh, dịu nhẹ',
                'guidance' => 'Nhiệt độ 22–25°C, trời hơi se lạnh và dễ chịu. Có thể gợi ý món ấm nhẹ hoặc món ít đá để thưởng thức trọn vị.',
            ],
            $temp < 28 => [
                'mode' => 'pleasant',
                'feeling' => 'trời mát mẻ, dễ chịu',
                'guidance' => 'Nhiệt độ 25–28°C, thời tiết mát mẻ dễ chịu, phù hợp nhiều lựa chọn đồ uống cân bằng hương vị.',
            ],
            default => [
                'mode' => 'hot',
                'feeling' => 'trời nóng, oi bức',
                'guidance' => 'Nhiệt độ >= 28°C, trời đang nóng. Ưu tiên đồ uống lạnh, tươi mát để giải nhiệt sảng khoái; không gọi thời tiết này là mát mẻ.',
            ],
        };
    }

    private function reasonSummary(
        array $context,
        ?UserPreference $preference,
        ?string $strategy = null,
    ): string {
        if ($strategy === 'popular') {
            return 'Danh sách 5 món bán chạy và được đặt nhiều nhất tại quán (đã lọc các thành phần bạn cần kiêng nếu có).';
        }
        if ($strategy === 'rule_based') {
            return 'Danh sách 5 món được chọn theo quy tắc khớp nhãn khẩu vị, khung giờ và mức độ phổ biến theo thời tiết hiện tại.';
        }
        if ($strategy === 'semantic_only') {
            return 'Danh sách 5 món gần nhất với hồ sơ vị giác ngữ nghĩa (Embedding Cosine Similarity) của bạn.';
        }

        $tasteMap = [
            'sweet' => 'vị ngọt đậm',
            'less_sweet' => 'vị ít ngọt',
            'no_added_sugar' => 'không thêm đường',
            'coffee' => 'hương cà phê',
            'no_milk' => 'không sữa',
            'fruit_tea' => 'trà trái cây',
            'refreshing' => 'vị thanh nhẹ',
            'fresh' => 'trái cây tươi',
            'matcha' => 'vị matcha',
            'chocolate' => 'vị chocolate',
            'milky' => 'vị béo sữa',
            'oat_milk' => 'sữa yến mạch',
        ];
        $tasteLabels = array_map(
            static fn (string $tag): string => $tasteMap[$tag] ?? $tag,
            array_slice(array_values(array_filter($preference?->taste_tags ?? [])), 0, 3),
        );

        $opening = 'Chào bạn, dựa trên thời điểm hiện tại';
        $weatherProfile = $this->describeTemperature($context['temperature'] ?? null);
        if ($weatherProfile !== null) {
            $tempText = number_format((float) $context['temperature'], 1).'°C';
            $opening = match ($weatherProfile['mode']) {
                'very_cold' => "Trời nay {$tempText} đang rất lạnh và rét, quán ưu tiên chọn những món dễ uống, ấm bụng và hợp để gọi nóng hoặc không đá cho bạn nhé.",
                'cold' => "Trời nay {$tempText} đang khá lạnh, quán đã lọc sẵn các món hợp khẩu vị — bạn nên ưu tiên gọi bản nóng hoặc chọn ít đá, không đá để uống cho êm họng nhé.",
                'cool' => "Thời tiết {$tempText} hơi se lạnh khá dễ chịu, quán chọn vài món êm vị để bạn thưởng thức thật thoải mái.",
                'hot' => "Trời đang khá nóng ({$tempText}), quán chọn sẵn nhóm đồ uống mát lạnh, dễ uống giúp bạn giải nhiệt ngay tức thì nhé.",
                default => "Thời tiết {$tempText} đang khá mát mẻ, quán gợi ý vài lựa chọn cân bằng hương vị rất dễ uống cho bạn hôm nay.",
            };
        }

        $details = [];
        if ($tasteLabels !== []) {
            $details[] = 'đúng gu '.implode(', ', $tasteLabels).' bạn thích';
        }
        if (! empty($context['occasion'])) {
            $details[] = 'rất hợp cho dịp '.$context['occasion'];
        }
        if (($context['filter_summary']['removed_by_allergy'] ?? 0) > 0) {
            $details[] = 'đồng thời đã chủ động tránh các thành phần bạn cần kiêng';
        }

        if ($details === []) {
            return $weatherProfile !== null
                ? $opening.' Bạn xem thử 5 gợi ý nổi bật bên dưới, thích vị nào nhắn quán pha chuẩn gu cho nhé!'
                : 'Chào bạn! Quán đã chọn sẵn 5 món nổi bật và dễ uống nhất cho khung giờ này, bạn xem thử bên dưới xem có món nào đúng ý không nhé.';
        }

        return $opening.' Danh sách bên dưới được quán chọn '.implode(', ', $details).' — bạn thử lướt qua xem ưng ly nào nhất nhé!';
    }

    /**
     * @param  Collection<int, Drink>  $drinks
     * @return Collection<int, Drink>
     */
    private function temperatureCandidates(Collection $drinks, mixed $temperature): Collection
    {
        if (! is_numeric($temperature)) {
            return $drinks;
        }

        $preferred = match (true) {
            (float) $temperature >= 28 => TemperatureType::Cold,
            (float) $temperature <= 22 => TemperatureType::Hot,
            default => null,
        };

        if ($preferred === null) {
            return $drinks;
        }

        $filtered = $drinks->filter(
            fn (Drink $drink): bool => in_array($drink->temperature_type, [$preferred, TemperatureType::Both], true),
        );

        return $filtered->count() >= 5 ? $filtered->values() : $drinks;
    }

    /**
     * @param  float[]  $profileVector
     * @param  Collection<int, Drink>  $drinks
     */
    private function hasUsableSemanticData(array $profileVector, Collection $drinks): bool
    {
        if ($profileVector === []) {
            return false;
        }

        return $this->vectorIndex->hasIndexedVectors(
            $drinks->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all(),
            $this->extractFallbackVectors($drinks),
        );
    }

    /**
     * @param  Collection<int, Drink>  $drinks
     * @return array<int, float[]>
     */
    private function extractFallbackVectors(Collection $drinks): array
    {
        $vectors = [];
        foreach ($drinks as $drink) {
            $vec = $drink->description_embedding;
            if (is_array($vec) && $vec !== []) {
                $vectors[(int) $drink->id] = $vec;
            }
        }

        return $vectors;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @param  array<int, array{drink_id: int, explanation: string}>|null  $llmRanked
     * @param  array<string, mixed>  $context
     * @return array{Collection<int, array<string, mixed>>, array<int, string>}
     */
    private function finalRanking(Collection $candidates, ?array $llmRanked, array $context): array
    {
        $byId = $candidates->keyBy('drink_id');
        $selected = collect();
        $explanations = [];

        foreach ($llmRanked ?? [] as $item) {
            $id = filter_var($item['drink_id'] ?? null, FILTER_VALIDATE_INT);
            $explanation = trim((string) ($item['explanation'] ?? ''));
            if ($id === false || ! $byId->has($id) || $selected->contains('drink_id', $id) || $explanation === '') {
                continue;
            }

            $selected->push($byId->get($id));
            $explanations[$id] = mb_substr($explanation, 0, 340);
            if ($selected->count() === 5) {
                break;
            }
        }

        foreach ($candidates as $candidate) {
            if ($selected->count() === 5) {
                break;
            }
            if (! $selected->contains('drink_id', $candidate['drink_id'])) {
                $selected->push($candidate);
                $explanations[$candidate['drink_id']] ??= $this->fallbackExplanation($candidate, $context);
            }
        }

        return [$selected, $explanations];
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $context
     */
    private function fallbackExplanation(array $candidate, array $context): string
    {
        $name = (string) ($candidate['name'] ?? 'Món này');
        $tempType = $candidate['temperature_type'] ?? null;

        if (is_numeric($context['temperature'] ?? null)) {
            $temp = (float) $context['temperature'];
            if ($temp >= 28) {
                return "{$name} uống lạnh rất sảng khoái và dễ chịu, cực hợp để giải nhiệt trong thời tiết nóng hôm nay đó bạn.";
            }
            if ($temp <= 22) {
                return in_array($tempType, [TemperatureType::Hot->value, TemperatureType::Both->value], true)
                    ? "Trời đang lạnh thế này, bạn gọi {$name} pha nóng sẽ thơm đậm và ấm người cực kỳ dễ chịu luôn."
                    : "{$name} rất hợp gu vị giác của bạn; vì trời đang lạnh nên bạn nhớ chọn ít đá hoặc không đá để uống êm họng hơn nhé.";
            }
        }

        return $candidate['score'] > 0
            ? "{$name} rất hợp với khẩu vị bạn đã chọn, hương vị hài hòa và dễ uống cho khung giờ hiện tại."
            : "{$name} là một trong những món được khách ở quán ưa chuộng, vị dễ uống và rất đáng để bạn thử hôm nay.";
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @param  Collection<int, array<string, mixed>>  $rankedCandidates
     * @param  array<int, string>|null  $explanations
     * @param  array<string, mixed>  $telemetry
     */
    private function writeLog(
        User $user,
        array $context,
        Collection $candidates,
        Collection $rankedCandidates,
        ?array $explanations,
        array $telemetry = [],
    ): ?int {
        if ($rankedCandidates->isEmpty()) {
            return null;
        }

        try {
            $scoreBreakdown = [];
            foreach ($candidates as $candidate) {
                $scoreBreakdown[(string) $candidate['drink_id']] = [
                    'score' => $candidate['score'],
                    ...($candidate['score_breakdown'] ?? []),
                ];
            }

            return RecommendationLog::query()->create([
                'user_id' => $user->id,
                'strategy' => $telemetry['strategy'] ?? null,
                'experiment_variant' => $telemetry['experiment_variant'] ?? null,
                'context_snapshot' => $context,
                'candidate_drink_ids' => $candidates->pluck('drink_id')->all(),
                'final_ranked_ids' => $rankedCandidates->pluck('drink_id')->all(),
                'score_breakdown' => $scoreBreakdown,
                'llm_explanation' => $explanations === null
                    ? null
                    : json_encode($explanations, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'latency_ms' => $telemetry['latency_ms'] ?? null,
                'llm_latency_ms' => $telemetry['llm_latency_ms'] ?? null,
                'prompt_tokens' => $telemetry['prompt_tokens'] ?? null,
                'completion_tokens' => $telemetry['completion_tokens'] ?? null,
                'estimated_cost_usd' => $telemetry['estimated_cost_usd'] ?? null,
            ])->id;
        } catch (Throwable $exception) {
            Log::warning('Recommendation log could not be stored.', [
                'user_id' => $user->id,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, int>  $filterSummary
     * @return array{recommendations: array<int, never>, meta: array<string, mixed>}
     */
    private function allergyFilteredEmptyResult(array $context, array $filterSummary, int $latencyMs): array
    {
        return [
            'recommendations' => [],
            'meta' => [
                'strategy' => 'allergy_filtered_empty',
                'experiment_variant' => null,
                'fallback' => true,
                'context' => $context,
                'filter_summary' => $filterSummary,
                'recommendation_log_id' => null,
                'latency_ms' => $latencyMs,
                'reason_summary' => 'Không có món nào đáp ứng đồng thời toàn bộ điều kiện dị ứng của bạn. Bạn có thể điều chỉnh lại lưu ý dị ứng trong hồ sơ sở thích.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{recommendations: array<int, never>, meta: array<string, mixed>}
     */
    private function emptyResult(array $context, int $latencyMs): array
    {
        return [
            'recommendations' => [],
            'meta' => [
                'strategy' => 'empty_menu',
                'experiment_variant' => null,
                'fallback' => true,
                'context' => $context,
                'filter_summary' => [
                    'total_available' => 0,
                    'removed_by_allergy' => 0,
                    'removed_by_temperature' => 0,
                    'remaining_candidates' => 0,
                ],
                'recommendation_log_id' => null,
                'latency_ms' => $latencyMs,
                'reason_summary' => 'Menu hiện chưa có món khả dụng để tạo gợi ý.',
            ],
        ];
    }
}
