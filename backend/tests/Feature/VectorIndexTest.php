<?php

namespace Tests\Feature;

use App\Contracts\VectorIndexInterface;
use App\Models\Drink;
use App\Services\Cache\DrinkCatalogCacheService;
use App\Services\EmbeddingService;
use App\Services\Vector\QdrantVectorIndex;
use App\Services\Vector\RedisNormalizedVectorIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VectorIndexTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_redis_normalized_dot_product_matches_cosine_similarity_within_tolerance(): void
    {
        $query = [0.3, -0.7, 0.5, 0.2];
        $drinkVector = [0.8, 0.1, -0.4, 0.6];

        $drink = Drink::factory()->create([
            'description_embedding' => $drinkVector,
        ]);

        $cosine = app(EmbeddingService::class)->cosineSimilarity($query, $drinkVector);
        $scores = app(RedisNormalizedVectorIndex::class)->scoreCandidates($query, [$drink->id]);

        $this->assertArrayHasKey($drink->id, $scores);
        $this->assertEqualsWithDelta(max(0.0, $cosine), $scores[$drink->id], 1e-6);
    }

    public function test_drink_observer_invalidates_catalog_and_vector_cache_and_bumps_menu_version(): void
    {
        $drink = Drink::factory()->create([
            'name' => 'Trà vải lạnh',
            'description_embedding' => [0.5, 0.5, 0.5],
        ]);

        $catalogCache = app(DrinkCatalogCacheService::class);
        $vectorIndex = app(VectorIndexInterface::class);

        $initialVersion = $catalogCache->menuVersion();
        $catalogCache->getAvailableDrinks();
        $vectorIndex->scoreCandidates([1.0, 0.0, 0.0], [$drink->id]);

        $this->assertTrue(Cache::has(DrinkCatalogCacheService::CATALOG_CACHE_KEY));
        $this->assertTrue(Cache::has(RedisNormalizedVectorIndex::CACHE_KEY));

        $drink->update(['name' => 'Trà vải hoa hồng']);

        $this->assertFalse(Cache::has(DrinkCatalogCacheService::CATALOG_CACHE_KEY));
        $this->assertFalse(Cache::has(RedisNormalizedVectorIndex::CACHE_KEY));
        $this->assertGreaterThan($initialVersion, $catalogCache->menuVersion());
    }

    public function test_public_drinks_endpoint_does_not_select_description_embedding_column(): void
    {
        Drink::factory()->create([
            'name' => 'Americano Đá',
            'tags' => ['coffee', 'less_sweet'],
            'allergens' => ['caffeine'],
            'description_embedding' => [0.1, 0.2, 0.3],
        ]);

        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson('/api/drinks')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Americano Đá')
            ->assertJsonPath('data.0.tags.0', 'coffee')
            ->assertJsonPath('data.0.allergens.0', 'caffeine');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        foreach ($queries as $entry) {
            $this->assertStringNotContainsString('description_embedding', (string) ($entry['query'] ?? ''));
        }
    }

    public function test_qdrant_vector_index_uses_rest_api_and_falls_back_to_redis_on_failure(): void
    {
        config([
            'recommendation.vector.qdrant.url' => 'http://qdrant.test:6333',
            'recommendation.vector.qdrant.collection' => 'drinks',
        ]);

        $drink = Drink::factory()->create([
            'description_embedding' => [1.0, 0.0, 0.0],
        ]);

        Http::fake([
            'qdrant.test:6333/collections/drinks/points/search' => Http::sequence()
                ->push([
                    'result' => [
                        ['id' => $drink->id, 'score' => 0.9123],
                    ],
                ], 200)
                ->push(['error' => 'down'], 503),
        ]);

        $qdrant = app(QdrantVectorIndex::class);
        $scores = $qdrant->scoreCandidates([1.0, 0.0, 0.0], [$drink->id]);

        $this->assertEqualsWithDelta(0.9123, $scores[$drink->id], 1e-4);

        $fallbackScores = $qdrant->scoreCandidates([1.0, 0.0, 0.0], [$drink->id]);
        $this->assertEqualsWithDelta(1.0, $fallbackScores[$drink->id], 1e-6);
    }
}
