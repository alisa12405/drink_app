<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppSurface;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\NewOrderNotification;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = $this->scopedNotifications($request->user());
        $notifications = (clone $query)->latest()->limit(30)->get();
        $unreadCount = (clone $query)->whereNull('read_at')->count();

        return response()->json([
            'data' => $notifications->map(fn ($notification) => [
                'id' => $notification->id,
                'kind' => $notification->data['kind'] ?? 'general',
                'title' => $notification->data['title'] ?? 'Thông báo',
                'message' => $notification->data['message'] ?? '',
                'url' => $notification->data['url'] ?? null,
                'order_id' => $notification->data['order_id'] ?? null,
                'read_at' => $notification->read_at?->toISOString(),
                'created_at' => $notification->created_at?->toISOString(),
            ])->values(),
            'meta' => [
                'unread_count' => $unreadCount,
            ],
        ]);
    }

    public function markAsRead(Request $request, string $notification): JsonResponse
    {
        $record = $this->scopedNotifications($request->user())->whereKey($notification)->firstOrFail();
        $record->markAsRead();

        return response()->json(['message' => 'Đã đánh dấu thông báo là đã đọc.']);
    }

    public function markAllAsRead(Request $request): JsonResponse
    {
        $this->scopedNotifications($request->user())
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['message' => 'Đã đọc tất cả thông báo.']);
    }

    private function scopedNotifications(User $user): MorphMany
    {
        $query = $user->notifications();

        return match (AppSurface::current()) {
            AppSurface::Public => $query->where('type', '!=', NewOrderNotification::class),
            AppSurface::Admin => $query->where('type', NewOrderNotification::class),
            AppSurface::All => $query,
        };
    }
}
