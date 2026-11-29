<?php

namespace App\Observers;

use App\Contracts\VectorIndexInterface;
use App\Models\Drink;
use App\Services\Cache\DrinkCatalogCacheService;

class DrinkObserver
{
    public function __construct(
        private readonly DrinkCatalogCacheService $catalogCache,
        private readonly VectorIndexInterface $vectorIndex,
    ) {}

    public function saved(Drink $drink): void
    {
        $this->catalogCache->invalidateAll();
    }

    public function deleted(Drink $drink): void
    {
        $this->vectorIndex->deleteDrink((int) $drink->id);
        $this->catalogCache->invalidateAll();
    }

    public function restored(Drink $drink): void
    {
        $this->catalogCache->invalidateAll();
    }
}
