<?php

namespace App\Http\Controllers\Api;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Table\StoreDiningTableRequest;
use App\Http\Requests\Table\UpdateDiningTableRequest;
use App\Http\Resources\DiningTableResource;
use App\Models\DiningTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DiningTableController extends Controller
{
    /**
     * Public: kiểm tra bàn đang hoạt động khi khách quét mã QR (?table=B01).
     */
    public function showPublic(string $code): DiningTableResource
    {
        $normalized = strtoupper(trim($code));

        $table = DiningTable::query()
            ->where('code', $normalized)
            ->where('is_active', true)
            ->firstOrFail();

        return new DiningTableResource($table);
    }

    /**
     * Admin: danh sách bàn kèm số lượng đơn đang chờ/pha chế.
     */
    public function adminIndex(): AnonymousResourceCollection
    {
        $tables = DiningTable::query()
            ->withCount([
                'orders as active_orders_count' => fn ($query) => $query->whereIn('status', [
                    OrderStatus::Pending->value,
                    OrderStatus::Confirmed->value,
                ]),
            ])
            ->orderBy('code')
            ->get();

        return DiningTableResource::collection($tables);
    }

    public function store(StoreDiningTableRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $table = DiningTable::query()->create([
            'code' => $validated['code'],
            'name' => $validated['name'],
            'capacity' => $validated['capacity'] ?? 4,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return (new DiningTableResource($table))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateDiningTableRequest $request, DiningTable $table): DiningTableResource
    {
        $validated = $request->validated();

        $table->update([
            'code' => $validated['code'],
            'name' => $validated['name'],
            'capacity' => $validated['capacity'] ?? $table->capacity,
            'is_active' => array_key_exists('is_active', $validated)
                ? (bool) $validated['is_active']
                : $table->is_active,
        ]);

        $table->loadCount([
            'orders as active_orders_count' => fn ($query) => $query->whereIn('status', [
                OrderStatus::Pending->value,
                OrderStatus::Confirmed->value,
            ]),
        ]);

        return new DiningTableResource($table);
    }

    public function destroy(DiningTable $table): JsonResponse
    {
        $hasActiveOrders = $table->orders()
            ->whereIn('status', [OrderStatus::Pending->value, OrderStatus::Confirmed->value])
            ->exists();

        if ($hasActiveOrders) {
            return response()->json([
                'message' => 'Bàn đang có đơn chờ hoặc đang pha chế. Hãy hoàn tất đơn hoặc tạm tắt bàn trước khi xoá.',
            ], 422);
        }

        $table->delete();

        return response()->json([
            'message' => 'Đã xoá bàn thành công.',
        ]);
    }
}
