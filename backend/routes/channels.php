<?php

use App\Enums\AppSurface;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('admin.orders', function (User $user): bool {
    return AppSurface::current()->allowsAdmin() && $user->isAdmin();
});

Broadcast::channel('user.{userId}.orders', function (User $user, int $userId): bool {
    return AppSurface::current()->allowsPublic() && (int) $user->id === $userId;
});
