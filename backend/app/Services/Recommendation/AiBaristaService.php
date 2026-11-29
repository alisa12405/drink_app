<?php

namespace App\Services\Recommendation;

use App\Enums\IceLevel;
use App\Enums\SugarLevel;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\RecommendationLog;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\Cache\DrinkCatalogCacheService;
use App\Services\DrinkAllergyFilterService;
use App\Services\EmbeddingService;
use App\Services\RecommendationService;
use App\Services\Telemetry\LlmBudgetGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiBaristaService
{
    public function __construct(
        private readonly RecommendationService $recommendationService,
        private readonly BaristaConstraintExtractor $constraintExtractor,
        private readonly BaristaConstraintFilter $constraintFilter,
        private readonly HybridScoringService $hybridScoringService,
        private readonly DiversityRanker $diversityRanker,
        private readonly EmbeddingService $embeddingService,
        private readonly BaristaReranker $baristaReranker,
        private readonly DrinkAllergyFilterService $allergyFilterService,
        private readonly DrinkCatalogCacheService $catalogCache,
        private readonly LlmBudgetGuard $budgetGuard,
    ) {}

    /**
     * Execute Constraint-First RAG recommendation for a natural-language Barista query.
     *
     * @return array{recommendations: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function ask(
        User $user,
        string $query,
        ?float $lat = null,
        ?float $lon = null,
    ): array {
        $startedAt = hrtime(true);
        $context = $this->recommendationService->context($lat, $lon);
        $sanitizedQuery = $this->constraintExtractor->sanitizeQueryForLog($query);

        $extraction = $this->constraintExtractor->extract($query, $context);
        $constraints = $extraction['constraints'];
        $extractorUsage = $extraction['usage'];

        if (! $extraction['is_drink_related']) {
            $latencyMs = $this->elapsedMs($startedAt);
            $baristaMessage = 'Mình là AI Barista của Smart Drink, chỉ hỗ trợ tư vấn chọn đồ uống theo khẩu vị, thời tiết, mức đường/đá hoặc ngân sách thôi ạ. Bạn thử mô tả cảm giác hoặc món bạn muốn uống hôm nay nhé!';
            $logId = $this->writeLog(
                $user,
                $sanitizedQuery,
                $constraints,
                $context,
                collect(),
                collect(),
                null,
                [
                    'strategy' => 'ai_barista_out_of_scope',
                    'latency_ms' => $latencyMs,
                    ...$extractorUsage,
                ],
            );

            return [
                'recommendations' => [],
                'meta' => [
                    'is_drink_related' => false,
                    'barista_message' => $baristaMessage,
                    'extracted_constraints' => $this->publicConstraints($constraints),
                    'applied_profile_allergens' => [],
                    'strategy' => 'ai_barista_out_of_scope',
                    'fallback' => false,
                    'user_tier' => null,
                    'context' => $context,
                    'filter_summary' => [
                        'total_available' => 0,
                        'removed_by_allergy' => 0,
                        'removed_by_price' => 0,
                        'removed_by_calories' => 0,
                        'removed_by_temperature' => 0,
                        'temperature_relaxed' => false,
                        'remaining_candidates' => 0,
                    ],
                    'recommendation_log_id' => $logId,
                    'latency_ms' => $latencyMs,
                    'llm_latency_ms' => $extractorUsage['llm_latency_ms'],
                    'prompt_tokens' => $extractorUsage['prompt_tokens'],
                    'completion_tokens' => $extractorUsage['completion_tokens'],
                    'estimated_cost_usd' => $extractorUsage['estimated_cost_usd'],
                ],
            ];
        }

        $allDrinks = $this->catalogCache->getAvailableDrinks();
        $preference = $user->preference()->first();

        $filtered = $this->constraintFilter->filter($allDrinks, $constraints, $preference);
        $filteredDrinks = $filtered['candidates'];
        $filterSummary = $filtered['filter_summary'];
        $context['filter_summary'] = $filterSummary;

        if ($filteredDrinks->isEmpty()) {
            $latencyMs = $this->elapsedMs($startedAt);
            $baristaMessage = $this->noMatchMessage($filterSummary, $constraints, $filtered['merged_allergens']);
            $logId = $this->writeLog(
                $user,
                $sanitizedQuery,
                $constraints,
                $context,
                collect(),
                collect(),
                null,
                [
                    'strategy' => 'ai_barista_no_match',
                    'latency_ms' => $latencyMs,
                    ...$extractorUsage,
                ],
            );

            return [
                'recommendations' => [],
                'meta' => [
                    'is_drink_related' => true,
                    'barista_message' => $baristaMessage,
                    'extracted_constraints' => $this->publicConstraints($constraints),
                    'applied_profile_allergens' => $filtered['applied_profile_allergens'],
                    'strategy' => 'ai_barista_no_match',
                    'fallback' => true,
                    'user_tier' => null,
                    'context' => $context,
                    'filter_summary' => $filterSummary,
                    'recommendation_log_id' => $logId,
                    'latency_ms' => $latencyMs,
                    'llm_latency_ms' => $extractorUsage['llm_latency_ms'],
                    'prompt_tokens' => $extractorUsage['prompt_tokens'],
                    'completion_tokens' => $extractorUsage['completion_tokens'],
                    'estimated_cost_usd' => $extractorUsage['estimated_cost_usd'],
                ],
            ];
        }

        $blendedVector = $this->resolveBlendedQueryVector(
            (string) ($constraints['semantic_query'] ?? $query),
            $preference?->profile_embedding ?? [],
        );

        $scored = $this->hybridScoringService->scoreCandidatesForQuery(
            $user,
            $preference,
            $filteredDrinks,
            $context,
            $constraints,
            $blendedVector,
        );

        $candidates = $this->diversityRanker->select($scored['candidates'], limit: 10);
        $context['user_tier'] = $scored['user_tier'];

        $llmResult = null;
        $budgetGuarded = ! $this->budgetGuard->canSpend();
        if (! $budgetGuarded) {
            try {
                $llmResult = $this->baristaReranker->rerank(
                    $query,
                    $candidates->all(),
                    $constraints,
                    $context,
                    $preference,
                    [
                        'applied_profile_allergens' => $filtered['applied_profile_allergens'],
                        'merged_allergens' => $filtered['merged_allergens'],
                        'temperature_relaxed' => $filterSummary['temperature_relaxed'],
                    ],
                );
            } catch (Throwable $exception) {
                Log::warning('AI Barista rerank failed; rule-based fallback used.', [
                    'exception' => $exception::class,
                    'candidate_count' => $candidates->count(),
                ]);
            }

            if ($llmResult !== null && is_numeric($llmResult['usage']['estimated_cost_usd'] ?? null)) {
                $this->budgetGuard->recordCost((float) $llmResult['usage']['estimated_cost_usd'], 'barista_rerank');
            }
        }

        $temperatureRelaxed = (bool) ($filterSummary['temperature_relaxed'] ?? false);

        [$rankedCandidates, $explanations, $suggestedOptionsById] = $this->buildGroundedRanking(
            $candidates,
            $llmResult['recommendations'] ?? null,
            $constraints,
            $preference,
            $context,
            $filtered['merged_allergens'],
            $temperatureRelaxed,
        );

        $isFallback = $llmResult === null || ! $extraction['used_llm'];
        $strategy = $llmResult !== null ? 'ai_barista_rag' : 'ai_barista_fallback';
        $rawBaristaMessage = $llmResult['barista_message'] ?? '';
        $baristaMessage = $llmResult !== null
            && $rawBaristaMessage !== ''
            && ! $this->violatesTextGrounding($rawBaristaMessage, $candidates, $filtered['merged_allergens'])
            ? $rawBaristaMessage
            : $this->fallbackBaristaMessage($constraints, $filtered['applied_profile_allergens'], $context, $temperatureRelaxed);

        $recommendations = $rankedCandidates->values()->map(
            fn (array $candidate, int $index): array => [
                'rank' => $index + 1,
                'drink' => $candidate['drink'],
                'score' => $candidate['score'],
                'score_breakdown' => $candidate['score_breakdown'] ?? null,
                'explanation' => $explanations[$candidate['drink_id']],
                'suggested_options' => $suggestedOptionsById[$candidate['drink_id']],
            ],
        )->all();

        $combinedUsage = $this->combineUsage($extractorUsage, $llmResult['usage'] ?? []);
        $latencyMs = $this->elapsedMs($startedAt);

        $logId = $this->writeLog(
            $user,
            $sanitizedQuery,
            $constraints,
            $context,
            $candidates,
            $rankedCandidates,
            $explanations,
            [
                'strategy' => $strategy,
                'latency_ms' => $latencyMs,
                ...$combinedUsage,
            ],
        );

        return [
            'recommendations' => $recommendations,
            'meta' => [
                'is_drink_related' => true,
                'barista_message' => $baristaMessage,
                'extracted_constraints' => $this->publicConstraints($constraints),
                'applied_profile_allergens' => $filtered['applied_profile_allergens'],
                'strategy' => $strategy,
                'fallback' => $isFallback,
                'budget_guarded' => $budgetGuarded,
                'user_tier' => $scored['user_tier'],
                'weights' => $scored['weights'],
                'context' => $context,
                'filter_summary' => $filterSummary,
                'recommendation_log_id' => $logId,
                'latency_ms' => $latencyMs,
                'llm_latency_ms' => $combinedUsage['llm_latency_ms'],
                'prompt_tokens' => $combinedUsage['prompt_tokens'],
                'completion_tokens' => $combinedUsage['completion_tokens'],
                'estimated_cost_usd' => $combinedUsage['estimated_cost_usd'],
            ],
        ];
    }

    /**
     * @param  float[]  $profileVector
     * @return float[]|null
     */
    private function resolveBlendedQueryVector(string $semanticQuery, array $profileVector): ?array
    {
        $semanticQuery = trim($semanticQuery);
        $queryVector = [];

        if ($semanticQuery !== '' && (string) config('services.openai.key') !== '') {
            $ttl = max(60, (int) config('recommendation.barista.query_embedding_cache_ttl', 600));
            $cacheKey = 'ai_barista:query_emb:'.sha1(mb_strtolower($semanticQuery, 'UTF-8'));

            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached) && $cached !== []) {
                    $queryVector = $cached;
                } else {
                    $embedded = $this->embeddingService->embed($semanticQuery);
                    if ($embedded !== []) {
                        Cache::put($cacheKey, $embedded, $ttl);
                        $queryVector = $embedded;
                    }
                }
            } catch (Throwable $exception) {
                Log::warning('AI Barista query embedding failed; continuing without query vector.', [
                    'exception' => $exception::class,
                ]);
            }
        }

        if ($queryVector === [] && $profileVector === []) {
            return null;
        }
        if ($queryVector === []) {
            return $profileVector;
        }
        if ($profileVector === [] || count($profileVector) !== count($queryVector)) {
            return $queryVector;
        }

        $qWeight = (float) config('recommendation.barista.query_vector_weight', 0.65);
        $pWeight = (float) config('recommendation.barista.profile_vector_weight', 0.35);

        $blended = [];
        $normSq = 0.0;
        foreach ($queryVector as $index => $qVal) {
            $value = ($qWeight * (float) $qVal) + ($pWeight * (float) ($profileVector[$index] ?? 0.0));
            $blended[] = $value;
            $normSq += $value * $value;
        }

        if ($normSq <= 0.0) {
            return $queryVector;
        }

        $norm = sqrt($normSq);

        return array_map(static fn (float $value): float => $value / $norm, $blended);
    }

    /**
     * Ensure 100% grounded real Drink IDs, hallucination-free explanations, and sanitized Sugar/Ice/Temperature options.
     *
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @param  array<int, array<string, mixed>>|null  $llmItems
     * @param  array<string, mixed>  $constraints
     * @param  array<string, mixed>  $context
     * @param  list<string>  $mergedAllergens
     * @return array{
     *     Collection<int, array<string, mixed>>,
     *     array<int, string>,
     *     array<int, array{sugar_level: string, ice_level: string, serving_temperature: string}>
     * }
     */
    private function buildGroundedRanking(
        Collection $candidates,
        ?array $llmItems,
        array $constraints,
        ?UserPreference $preference,
        array $context,
        array $mergedAllergens = [],
        bool $temperatureRelaxed = false,
    ): array {
        $byId = $candidates->keyBy('drink_id');
        $selected = collect();
        $explanations = [];
        $suggestedOptions = [];

        foreach ($llmItems ?? [] as $item) {
            $drinkId = filter_var($item['drink_id'] ?? null, FILTER_VALIDATE_INT);
            $explanation = trim((string) ($item['explanation'] ?? ''));

            if ($drinkId === false || ! $byId->has($drinkId) || $selected->contains('drink_id', $drinkId) || $explanation === '') {
                continue;
            }

            $candidate = $byId->get($drinkId);
            /** @var Drink $drink */
            $drink = $candidate['drink'];

            $safeExplanation = $this->violatesTextGrounding($explanation, $candidates, $mergedAllergens)
                ? $this->fallbackItemExplanation($drink, $constraints, $context, $temperatureRelaxed)
                : mb_substr($explanation, 0, 340);

            $selected->push($candidate);
            $explanations[$drinkId] = $safeExplanation;
            $suggestedOptions[$drinkId] = $this->sanitizeSuggestedOptions(
                $drink,
                [
                    'sugar_level' => $item['suggested_sugar_level'] ?? null,
                    'ice_level' => $item['suggested_ice_level'] ?? null,
                    'serving_temperature' => $item['suggested_serving_temperature'] ?? null,
                ],
                $constraints,
                $preference,
                $context,
            );

            if ($selected->count() === 5) {
                break;
            }
        }

        foreach ($candidates as $candidate) {
            if ($selected->count() === 5) {
                break;
            }

            $drinkId = (int) $candidate['drink_id'];
            if ($selected->contains('drink_id', $drinkId)) {
                continue;
            }

            /** @var Drink $drink */
            $drink = $candidate['drink'];

            $selected->push($candidate);
            $explanations[$drinkId] = $this->fallbackItemExplanation($drink, $constraints, $context, $temperatureRelaxed);
            $suggestedOptions[$drinkId] = $this->sanitizeSuggestedOptions(
                $drink,
                [],
                $constraints,
                $preference,
                $context,
            );
        }

        return [$selected, $explanations, $suggestedOptions];
    }

    /**
     * Detect LLM text-level hallucinations: self-contradictions, out-of-menu drink mentions, or forbidden allergens.
     *
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @param  list<string>  $mergedAllergens
     */
    private function violatesTextGrounding(string $text, Collection $candidates, array $mergedAllergens): bool
    {
        $normalized = $this->allergyFilterService->normalizeText($text);
        if ($normalized === '') {
            return false;
        }

        $contradictionPhrases = [
            'khong de xuat',
            'se khong de xuat',
            'khong goi y mon nay',
            'thay vao do',
            'ngoai menu',
            'ngoai thuc don',
            'thu mot tach',
            'thu mot ly khac',
            'khong co trong thuc don',
        ];
        foreach ($contradictionPhrases as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        $candidateNames = $candidates
            ->map(fn (array $candidate): string => $this->allergyFilterService->normalizeText((string) ($candidate['name'] ?? '')))
            ->filter()
            ->implode(' | ');

        $offMenuDrinks = [
            'tra thao moc',
            'tra hoa cuc',
            'tra gung',
            'tra bac ha',
            'sua am',
            'sua nong',
            'nuoc gung',
            'nuoc am',
            'chamomile',
            'herbal tea',
        ];
        foreach ($offMenuDrinks as $offMenu) {
            if (str_contains($normalized, $offMenu) && ! str_contains($candidateNames, $offMenu)) {
                return true;
            }
        }

        if (in_array('dairy', $mergedAllergens, true)) {
            if (preg_match('/(?<!khong )(?<!tranh )(?<!loai )\b(?:sua am|sua nong|sua tuoi|tra sua)\b/', $normalized) === 1
                && ! str_contains($candidateNames, 'sua')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $proposed
     * @param  array<string, mixed>  $constraints
     * @param  array<string, mixed>  $context
     * @return array{sugar_level: string, ice_level: string, serving_temperature: string}
     */
    private function sanitizeSuggestedOptions(
        Drink $drink,
        array $proposed,
        array $constraints,
        ?UserPreference $preference,
        array $context,
    ): array {
        $validSugars = array_map(static fn (SugarLevel $case): string => $case->value, SugarLevel::cases());
        $validIces = array_map(static fn (IceLevel $case): string => $case->value, IceLevel::cases());

        $defaultSugar = match ($constraints['sweetness_preference'] ?? null) {
            'no_sugar' => SugarLevel::Zero->value,
            'less_sweet' => SugarLevel::Thirty->value,
            'sweet' => SugarLevel::Seventy->value,
            default => $preference?->sugar_level_default?->value ?? SugarLevel::Fifty->value,
        };
        $sugarLevel = is_string($proposed['sugar_level'] ?? null) && in_array($proposed['sugar_level'], $validSugars, true)
            ? $proposed['sugar_level']
            : $defaultSugar;

        $tempFloat = is_numeric($context['temperature'] ?? null) ? (float) $context['temperature'] : null;
        $defaultServingTemp = match ($drink->temperature_type) {
            TemperatureType::Hot => 'hot',
            TemperatureType::Cold => 'cold',
            TemperatureType::Both => match (true) {
                ($constraints['preferred_temperature'] ?? null) === 'hot' => 'hot',
                ($constraints['preferred_temperature'] ?? null) === 'cold' => 'cold',
                $tempFloat !== null && $tempFloat <= (float) config('recommendation.context_popularity.cold_max_temp', 22.0) => 'hot',
                default => 'cold',
            },
        };

        $servingTemperature = match ($drink->temperature_type) {
            TemperatureType::Hot => 'hot',
            TemperatureType::Cold => 'cold',
            TemperatureType::Both => in_array($proposed['serving_temperature'] ?? null, ['hot', 'cold'], true)
                ? $proposed['serving_temperature']
                : $defaultServingTemp,
        };

        if ($servingTemperature === 'hot') {
            $iceLevel = IceLevel::NoIce->value;
        } else {
            $defaultIce = ($tempFloat !== null && $tempFloat <= 22.0)
                ? IceLevel::LessIce->value
                : ($preference?->ice_level_default?->value ?? IceLevel::NormalIce->value);
            $iceLevel = is_string($proposed['ice_level'] ?? null) && in_array($proposed['ice_level'], $validIces, true)
                ? $proposed['ice_level']
                : $defaultIce;
        }

        return [
            'sugar_level' => $sugarLevel,
            'ice_level' => $iceLevel,
            'serving_temperature' => $servingTemperature,
        ];
    }

    /**
     * @param  array<string, mixed>  $constraints
     * @param  array<string, mixed>  $context
     */
    private function fallbackItemExplanation(
        Drink $drink,
        array $constraints,
        array $context,
        bool $temperatureRelaxed = false,
    ): string {
        $parts = [];
        $priceFormatted = number_format((float) $drink->price, 0, ',', '.').'đ';
        $parts[] = "{$drink->name} ({$priceFormatted})";

        if (($constraints['max_calories'] ?? null) !== null && $drink->calories !== null) {
            $parts[] = "chỉ {$drink->calories} kcal phù hợp mục tiêu nhẹ bụng";
        }
        if (($constraints['caffeine_preference'] ?? null) === 'high') {
            $parts[] = 'giúp bạn giữ tỉnh táo tập trung';
        } elseif ($temperatureRelaxed && ($constraints['preferred_temperature'] ?? null) === 'hot') {
            $parts[] = 'hoàn toàn không chứa thành phần bạn cần tránh; món phục vụ lạnh nên bạn chọn Không đá để uống êm bụng nhất nhé';
        } elseif (($constraints['preferred_temperature'] ?? null) === 'hot' || (is_numeric($context['temperature'] ?? null) && (float) $context['temperature'] <= 22.0)) {
            $parts[] = in_array($drink->temperature_type, [TemperatureType::Hot, TemperatureType::Both], true)
                ? 'pha nóng uống rất ấm người'
                : 'bạn có thể chọn không đá hoặc ít đá cho êm họng';
        } else {
            $parts[] = 'rất hợp khẩu vị và yêu cầu bạn vừa chia sẻ';
        }

        return ucfirst(implode(' — ', $parts).'.');
    }

    /**
     * @param  array<string, mixed>  $constraints
     * @param  list<string>  $appliedProfileAllergens
     * @param  array<string, mixed>  $context
     */
    private function fallbackBaristaMessage(
        array $constraints,
        array $appliedProfileAllergens,
        array $context,
        bool $temperatureRelaxed,
    ): string {
        $notes = [];
        if ($constraints['max_price'] ?? null) {
            $notes[] = 'trong ngân sách ≤ '.number_format((int) $constraints['max_price'], 0, ',', '.').'đ';
        }
        if ($constraints['max_calories'] ?? null) {
            $notes[] = 'dưới '.$constraints['max_calories'].' kcal';
        }
        if ($appliedProfileAllergens !== [] || ($constraints['exclude_allergens'] ?? []) !== []) {
            $notes[] = 'đã loại trừ các thành phần bạn cần tránh';
        }

        $intro = $notes !== []
            ? 'Quán đã lọc menu thật ('.implode(', ', $notes).') và chọn ra những món hợp ý bạn nhất bên dưới!'
            : 'Dựa trên yêu cầu của bạn và khung giờ hiện tại, quán gợi ý vài lựa chọn nổi bật nhất bên dưới nhé!';

        if ($temperatureRelaxed) {
            $intro .= ' (Do các món đạt đủ điều kiện giá/dị ứng không có nhiệt độ như bạn tìm, quán giữ thêm các lựa chọn phù hợp nhất kèm gợi ý ít/không đá.)';
        }

        return $intro;
    }

    /**
     * @param  array<string, mixed>  $filterSummary
     * @param  array<string, mixed>  $constraints
     * @param  list<string>  $mergedAllergens
     */
    private function noMatchMessage(array $filterSummary, array $constraints, array $mergedAllergens): string
    {
        $reasons = [];
        if (($filterSummary['removed_by_allergy'] ?? 0) > 0 && $mergedAllergens !== []) {
            $reasons[] = 'tránh thành phần kiêng ('.implode(', ', $mergedAllergens).')';
        }
        if (($constraints['max_price'] ?? null) !== null) {
            $reasons[] = 'giá ≤ '.number_format((int) $constraints['max_price'], 0, ',', '.').'đ';
        }
        if (($constraints['max_calories'] ?? null) !== null) {
            $reasons[] = '≤ '.$constraints['max_calories'].' kcal';
        }

        $detail = $reasons !== [] ? implode(', ', $reasons) : 'các điều kiện vừa nhập';

        return "Rất tiếc, hiện menu không còn món nào thỏa đồng thời tất cả ràng buộc ({$detail}). Bạn thử nới nhẹ mức giá hoặc điều chỉnh lại yêu cầu nhé!";
    }

    /**
     * @param  array<string, mixed>  $constraints
     * @return array<string, mixed>
     */
    private function publicConstraints(array $constraints): array
    {
        return [
            'exclude_allergens' => $constraints['exclude_allergens'] ?? [],
            'preferred_temperature' => $constraints['preferred_temperature'] ?? null,
            'max_price' => $constraints['max_price'] ?? null,
            'max_calories' => $constraints['max_calories'] ?? null,
            'caffeine_preference' => $constraints['caffeine_preference'] ?? null,
            'sweetness_preference' => $constraints['sweetness_preference'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     * @return array{llm_latency_ms: int|null, prompt_tokens: int|null, completion_tokens: int|null, estimated_cost_usd: float|null}
     */
    private function combineUsage(array $first, array $second): array
    {
        $latencies = array_filter([$first['llm_latency_ms'] ?? null, $second['llm_latency_ms'] ?? null], 'is_numeric');
        $prompts = array_filter([$first['prompt_tokens'] ?? null, $second['prompt_tokens'] ?? null], 'is_numeric');
        $completions = array_filter([$first['completion_tokens'] ?? null, $second['completion_tokens'] ?? null], 'is_numeric');
        $costs = array_filter([$first['estimated_cost_usd'] ?? null, $second['estimated_cost_usd'] ?? null], 'is_numeric');

        return [
            'llm_latency_ms' => $latencies !== [] ? array_sum(array_map('intval', $latencies)) : null,
            'prompt_tokens' => $prompts !== [] ? array_sum(array_map('intval', $prompts)) : null,
            'completion_tokens' => $completions !== [] ? array_sum(array_map('intval', $completions)) : null,
            'estimated_cost_usd' => $costs !== [] ? round(array_sum(array_map('floatval', $costs)), 6) : null,
        ];
    }

    private function elapsedMs(int $startedAt): int
    {
        return max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000));
    }

    /**
     * @param  array<string, mixed>  $constraints
     * @param  array<string, mixed>  $context
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @param  Collection<int, array<string, mixed>>  $rankedCandidates
     * @param  array<int, string>|null  $explanations
     * @param  array<string, mixed>  $telemetry
     */
    private function writeLog(
        User $user,
        string $queryText,
        array $constraints,
        array $context,
        Collection $candidates,
        Collection $rankedCandidates,
        ?array $explanations,
        array $telemetry = [],
    ): ?int {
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
                'experiment_variant' => null,
                'query_text' => $queryText,
                'extracted_constraints' => $this->publicConstraints($constraints),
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
            Log::warning('AI Barista recommendation log could not be stored.', [
                'user_id' => $user->id,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }
}
