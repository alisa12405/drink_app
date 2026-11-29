<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Recommendation\AskBaristaRequest;
use App\Http\Requests\Recommendation\GetRecommendationRequest;
use App\Http\Requests\Recommendation\StoreRecommendationEventRequest;
use App\Http\Resources\RecommendationResource;
use App\Models\RecommendationEvent;
use App\Models\RecommendationLog;
use App\Services\Recommendation\AiBaristaService;
use App\Services\RecommendationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class RecommendationController extends Controller
{
    public function __construct(
        private readonly RecommendationService $recommendationService,
        private readonly AiBaristaService $aiBaristaService,
    ) {}

    public function context(GetRecommendationRequest $request): JsonResponse
    {
        $validated = $request->validated();

        return response()->json([
            'data' => $this->recommendationService->context(
                isset($validated['lat']) ? (float) $validated['lat'] : null,
                isset($validated['lon']) ? (float) $validated['lon'] : null,
            ),
        ]);
    }

    public function index(GetRecommendationRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->recommendationService->recommend(
            $request->user(),
            isset($validated['lat']) ? (float) $validated['lat'] : null,
            isset($validated['lon']) ? (float) $validated['lon'] : null,
            $validated['occasion'] ?? null,
            $validated['strategy_override'] ?? null,
            $request->boolean('refresh'),
        );

        $cacheHit = (bool) ($result['meta']['cache_hit'] ?? false);

        return RecommendationResource::collection($result['recommendations'])
            ->additional(['meta' => $result['meta']])
            ->response()
            ->header('X-Cache', $cacheHit ? 'HIT' : 'MISS');
    }

    public function ask(AskBaristaRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();
        $result = $this->aiBaristaService->ask(
            $request->user(),
            (string) $validated['query'],
            isset($validated['lat']) ? (float) $validated['lat'] : null,
            isset($validated['lon']) ? (float) $validated['lon'] : null,
        );

        return RecommendationResource::collection($result['recommendations'])
            ->additional(['meta' => $result['meta']]);
    }

    public function storeEvent(
        StoreRecommendationEventRequest $request,
        RecommendationLog $recommendationLog,
    ): JsonResponse {
        $user = $request->user();
        if ((int) $recommendationLog->user_id !== (int) $user->id) {
            abort(403, 'Bạn không có quyền ghi nhận tương tác cho phiên gợi ý này.');
        }

        $validated = $request->validated();
        $drinkId = (int) $validated['drink_id'];
        $rankedIds = array_map('intval', is_array($recommendationLog->final_ranked_ids) ? $recommendationLog->final_ranked_ids : []);

        if (! in_array($drinkId, $rankedIds, true)) {
            throw ValidationException::withMessages([
                'drink_id' => ['Món này không nằm trong danh sách gợi ý của phiên đã chọn.'],
            ]);
        }

        $event = RecommendationEvent::query()->firstOrCreate(
            [
                'recommendation_log_id' => $recommendationLog->id,
                'user_id' => $user->id,
                'drink_id' => $drinkId,
                'event_type' => $validated['event_type'],
            ],
            [
                'rank_position' => (int) $validated['rank_position'],
            ],
        );

        return response()->json([
            'data' => [
                'id' => $event->id,
                'recommendation_log_id' => $event->recommendation_log_id,
                'drink_id' => $event->drink_id,
                'event_type' => $event->event_type,
                'rank_position' => $event->rank_position,
                'created_at' => $event->created_at?->toIso8601String(),
            ],
        ], $event->wasRecentlyCreated ? 201 : 200);
    }
}
