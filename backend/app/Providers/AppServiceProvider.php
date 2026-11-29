<?php

namespace App\Providers;

use App\Contracts\VectorIndexInterface;
use App\Enums\UserRole;
use App\Models\Drink;
use App\Observers\DrinkObserver;
use App\Services\Vector\QdrantVectorIndex;
use App\Services\Vector\RedisNormalizedVectorIndex;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(VectorIndexInterface::class, function ($app): VectorIndexInterface {
            $driver = strtolower((string) config('recommendation.vector.driver', 'php_redis'));

            if ($driver === 'qdrant') {
                return $app->make(QdrantVectorIndex::class);
            }

            return $app->make(RedisNormalizedVectorIndex::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Drink::observe(DrinkObserver::class);

        RateLimiter::for('recommendations', function (Request $request) {
            if ($request->user()?->role === UserRole::Admin) {
                return Limit::none();
            }

            $limit = max(1, (int) config('services.recommendation.rate_limit_per_minute', 5));

            return Limit::perMinute($limit)
                ->by((string) $request->user()->getAuthIdentifier())
                ->response(fn (Request $request, array $headers) => response()->json([
                    'message' => 'Bạn đã yêu cầu gợi ý quá nhanh. Vui lòng chờ một phút rồi thử lại.',
                ], 429, $headers));
        });

        RateLimiter::for('api-context', function (Request $request) {
            $limit = max(1, (int) config('recommendation.rate_limits.context_per_minute', 60));

            return Limit::perMinute($limit)->by($request->ip());
        });

        RateLimiter::for('api-orders', function (Request $request) {
            $limit = max(1, (int) config('recommendation.rate_limits.orders_per_minute', 10));
            $key = $request->user()?->getAuthIdentifier()
                ? 'user:'.$request->user()->getAuthIdentifier()
                : 'ip:'.$request->ip();

            return Limit::perMinute($limit)->by($key);
        });
    }
}
