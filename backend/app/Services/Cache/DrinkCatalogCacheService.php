<?php

namespace App\Services\Cache;

use App\Contracts\VectorIndexInterface;
use App\Models\Drink;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;

class DrinkCatalogCacheService
{
    public const CATALOG_CACHE_KEY = 'drinks:available:catalog:v1';

    public const MENU_VERSION_KEY = 'drinks:menu_version';

    /**
     * Explicit catalog columns omitting `description_embedding` to avoid pulling ~1.2 MB JSON per request.
     *
     * @var list<string>
     */
    public const CATALOG_COLUMNS = [
        'id',
        'name',
        'description',
        'ingredients',
        'category',
        'price',
        'size_options',
        'calories',
        'temperature_type',
        'tags',
        'allergens',
        'image_url',
        'image_path',
        'is_available',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        private readonly VectorIndexInterface $vectorIndex,
    ) {}

    /**
     * @return EloquentCollection<int, Drink>
     */
    public function getAvailableDrinks(): EloquentCollection
    {
        $cachedRows = Cache::get(self::CATALOG_CACHE_KEY);
        if (is_array($cachedRows)) {
            /** @var EloquentCollection<int, Drink> $hydrated */
            $hydrated = Drink::hydrate($cachedRows);

            return $hydrated;
        }

        $drinks = Drink::query()
            ->available()
            ->orderBy('id')
            ->get(self::CATALOG_COLUMNS);

        $rows = $drinks->map(static fn (Drink $drink): array => $drink->getAttributes())->all();
        $ttl = max(60, (int) config('recommendation.cache.catalog_ttl', 900));
        Cache::put(self::CATALOG_CACHE_KEY, $rows, $ttl);

        return $drinks;
    }

    /**
     * @return EloquentCollection<int, Drink>
     */
    public function getAvailableDrinksByCategory(?string $category = null): EloquentCollection
    {
        $drinks = $this->getAvailableDrinks();

        if ($category !== null && trim($category) !== '') {
            $filtered = $drinks->filter(static fn (Drink $drink): bool => $drink->category === $category);
        } else {
            $filtered = $drinks;
        }

        /** @var EloquentCollection<int, Drink> $sorted */
        $sorted = $filtered->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return $sorted;
    }

    public function menuVersion(): int
    {
        return max(1, (int) Cache::get(self::MENU_VERSION_KEY, 1));
    }

    public function bumpMenuVersion(): int
    {
        $next = $this->menuVersion() + 1;
        Cache::put(self::MENU_VERSION_KEY, $next, now()->addDays(30));

        return $next;
    }

    public function invalidateAll(): void
    {
        Cache::forget(self::CATALOG_CACHE_KEY);
        $this->vectorIndex->invalidateCache();
        $this->bumpMenuVersion();
    }

    public function invalidateVectorsOnly(): void
    {
        $this->vectorIndex->invalidateCache();
        $this->bumpMenuVersion();
    }
}
