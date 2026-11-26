<?php

namespace App\Services;

use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\RecommendationLog;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\Recommendation\DiversityRanker;
use App\Services\Recommendation\HybridScoringService;
use Illuminate\Support\Collection;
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
    ): array {
        $context = $this->context($lat, $lon);
        $context['occasion'] = $occasion;

        $allDrinks = Drink::query()->available()->orderBy('id')->get();
        if ($allDrinks->isEmpty()) {
            return $this->emptyResult($context);
        }

        $preference = $user->preference()->first();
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

            return $this->allergyFilteredEmptyResult($context, $filterSummary);
        }

        $drinks = $this->temperatureCandidates($safeDrinks, $context['temperature']);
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

        $strategy = $hasSemanticRanking
            ? 'semantic_fallback'
            : ($preference === null ? 'popular_fallback' : 'profile_rule_fallback');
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

        [$rankedCandidates, $explanations] = $this->finalRanking($candidates, $llmRanked['recommendations'] ?? null, $context);
        if ($llmRanked !== null) {
            $strategy = 'hybrid_llm';
        }

        $recommendations = $rankedCandidates->values()->map(
            fn (array $candidate, int $index): array => [
                'rank' => $index + 1,
                'drink' => $candidate['drink'],
                'score' => $candidate['score'],
                'score_breakdown' => $candidate['score_breakdown'] ?? null,
                'explanation' => $explanations[$candidate['drink_id']] ?? $this->fallbackExplanation($candidate, $context),
            ],
        )->all();

        $logId = $this->writeLog(
            $user,
            $context,
            $candidates,
            $rankedCandidates,
            $llmRanked === null ? null : $explanations,
        );

        return [
            'recommendations' => $recommendations,
            'meta' => [
                'strategy' => $strategy,
                'user_tier' => $userTier,
                'weights' => $weights,
                'fallback' => $strategy !== 'hybrid_llm',
                'context' => $context,
                'filter_summary' => $filterSummary,
                'recommendation_log_id' => $logId,
                'reason_summary' => $llmRanked !== null && $llmRanked['summary'] !== ''
                    ? $llmRanked['summary']
                    : $this->reasonSummary($context, $preference),
            ],
        ];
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
    ): string {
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

        return $drinks->contains(fn (Drink $drink): bool => is_array($drink->description_embedding)
            && count($drink->description_embedding) === count($profileVector));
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
     */
    private function writeLog(
        User $user,
        array $context,
        Collection $candidates,
        Collection $rankedCandidates,
        ?array $explanations,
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
                'context_snapshot' => $context,
                'candidate_drink_ids' => $candidates->pluck('drink_id')->all(),
                'final_ranked_ids' => $rankedCandidates->pluck('drink_id')->all(),
                'score_breakdown' => $scoreBreakdown,
                'llm_explanation' => $explanations === null
                    ? null
                    : json_encode($explanations, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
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
    private function allergyFilteredEmptyResult(array $context, array $filterSummary): array
    {
        return [
            'recommendations' => [],
            'meta' => [
                'strategy' => 'allergy_filtered_empty',
                'fallback' => true,
                'context' => $context,
                'filter_summary' => $filterSummary,
                'recommendation_log_id' => null,
                'reason_summary' => 'Không có món nào đáp ứng đồng thời toàn bộ điều kiện dị ứng của bạn. Bạn có thể điều chỉnh lại lưu ý dị ứng trong hồ sơ sở thích.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{recommendations: array<int, never>, meta: array<string, mixed>}
     */
    private function emptyResult(array $context): array
    {
        return [
            'recommendations' => [],
            'meta' => [
                'strategy' => 'empty_menu',
                'fallback' => true,
                'context' => $context,
                'filter_summary' => [
                    'total_available' => 0,
                    'removed_by_allergy' => 0,
                    'removed_by_temperature' => 0,
                    'remaining_candidates' => 0,
                ],
                'recommendation_log_id' => null,
                'reason_summary' => 'Menu hiện chưa có món khả dụng để tạo gợi ý.',
            ],
        ];
    }
}
