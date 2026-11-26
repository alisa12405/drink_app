<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Drink\StoreDrinkRequest;
use App\Http\Requests\Drink\UpdateDrinkRequest;
use App\Http\Requests\Drink\UploadDrinkImageRequest;
use App\Http\Resources\DrinkResource;
use App\Jobs\UpdateDrinkEmbeddingJob;
use App\Models\Drink;
use App\Services\Recommendation\CollaborativeSignalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DrinkController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $drinks = Drink::query()
            ->available()
            ->when(
                $request->filled('category'),
                fn ($query) => $query->where('category', $request->string('category')->toString()),
            )
            ->orderBy('name')
            ->get();

        return DrinkResource::collection($drinks);
    }

    public function show(Drink $drink): DrinkResource
    {
        abort_unless($drink->is_available, 404);

        return new DrinkResource($drink);
    }

    public function related(Drink $drink, CollaborativeSignalService $collaborativeService): AnonymousResourceCollection
    {
        abort_unless($drink->is_available, 404);

        $result = $collaborativeService->relatedDrinks($drink);

        return DrinkResource::collection($result['drinks'])->additional([
            'meta' => [
                'source' => $result['source'],
            ],
        ]);
    }

    public function adminIndex(Request $request): AnonymousResourceCollection
    {
        $drinks = Drink::query()
            ->when(
                $request->filled('category'),
                fn ($query) => $query->where('category', $request->string('category')->toString()),
            )
            ->orderBy('name')
            ->get();

        $allDrinks = Drink::query()->get(['id', 'description_embedding']);
        $total = $allDrinks->count();
        $embedded = $allDrinks
            ->filter(static fn (Drink $drink): bool => is_array($drink->description_embedding) && $drink->description_embedding !== [])
            ->count();

        return DrinkResource::collection($drinks)->additional([
            'meta' => [
                'embedding_stats' => [
                    'total' => $total,
                    'embedded' => $embedded,
                    'missing' => $total - $embedded,
                ],
            ],
        ]);
    }

    public function backfillEmbeddings(Request $request): JsonResponse
    {
        $apiKey = trim((string) config('services.openai.key', ''));
        if ($apiKey === '') {
            return response()->json([
                'message' => 'Chưa cấu hình OPENAI_API_KEY nên chưa thể chạy backfill vector AI.',
            ], 422);
        }

        $force = $request->boolean('force');
        $drinks = Drink::query()->orderBy('id')->get();
        $total = $drinks->count();
        $embedded = $drinks
            ->filter(static fn (Drink $drink): bool => is_array($drink->description_embedding) && $drink->description_embedding !== [])
            ->count();
        $missing = $total - $embedded;

        $targets = $force
            ? $drinks
            : $drinks->filter(static fn (Drink $drink): bool => ! is_array($drink->description_embedding) || $drink->description_embedding === []);

        foreach ($targets as $drink) {
            UpdateDrinkEmbeddingJob::dispatch($drink);
        }

        $dispatched = $targets->count();

        return response()->json([
            'message' => $dispatched > 0
                ? "Đã đưa {$dispatched} món vào hàng đợi tạo vector AI."
                : 'Tất cả món đã có vector AI, không cần backfill thêm.',
            'data' => [
                'total' => $total,
                'embedded' => $embedded,
                'missing' => $missing,
                'dispatched' => $dispatched,
                'force' => $force,
            ],
        ], $dispatched > 0 ? 202 : 200);
    }

    public function adminShow(Drink $drink): DrinkResource
    {
        return new DrinkResource($drink);
    }

    public function image(Drink $drink): StreamedResponse
    {
        abort_if($drink->image_path === null || ! Storage::disk('public')->exists($drink->image_path), 404);

        return Storage::disk('public')->response($drink->image_path);
    }

    public function uploadImage(UploadDrinkImageRequest $request, Drink $drink): DrinkResource
    {
        $previousPath = $drink->image_path;
        $newPath = $request->file('image')->store('drinks', 'public');

        $drink->update([
            'image_path' => $newPath,
            'image_url' => null,
        ]);

        if ($previousPath !== null && $previousPath !== $newPath) {
            Storage::disk('public')->delete($previousPath);
        }

        return new DrinkResource($drink->refresh());
    }

    public function store(StoreDrinkRequest $request): JsonResponse
    {
        $drink = Drink::query()->create($request->validated());

        UpdateDrinkEmbeddingJob::dispatch($drink);

        return (new DrinkResource($drink))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateDrinkRequest $request, Drink $drink): DrinkResource
    {
        $drink->update($request->validated());

        if ($drink->wasChanged(['name', 'description', 'ingredients', 'tags'])) {
            UpdateDrinkEmbeddingJob::dispatch($drink);
        }

        return new DrinkResource($drink->refresh());
    }

    public function destroy(Drink $drink): Response
    {
        $drink->delete();

        return response()->noContent();
    }
}
