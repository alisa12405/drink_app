<?php

namespace Tests\Feature;

use App\Models\Drink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ObservabilityHealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_responses_always_include_and_preserve_valid_request_id(): void
    {
        $autoResponse = $this->getJson('/api/health')->assertOk();
        $autoId = $autoResponse->headers->get('X-Request-Id');
        $this->assertNotEmpty($autoId);

        $customId = 'trace-demo-987654';
        $this->withHeaders(['X-Request-Id' => $customId])
            ->getJson('/api/health')
            ->assertOk()
            ->assertHeader('X-Request-Id', $customId);
    }

    public function test_public_health_returns_compact_status_without_internal_metrics(): void
    {
        $response = $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonStructure(['status', 'timestamp']);

        $this->assertArrayNotHasKey('llm_budget', $response->json());
        $this->assertArrayNotHasKey('redis', $response->json());
    }

    public function test_admin_system_health_returns_full_telemetry_and_blocks_non_admins(): void
    {
        $this->getJson('/api/admin/system/health')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/system/health')->assertForbidden();

        Drink::factory()->create(['description_embedding' => [0.5, 0.5]]);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/admin/system/health')
            ->assertOk()
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.database.status', 'ok')
            ->assertJsonPath('data.vector_index.driver', 'php_redis')
            ->assertJsonPath('data.vector_index.indexed_count', 1)
            ->assertJsonStructure([
                'data' => [
                    'status',
                    'timestamp',
                    'database' => ['status', 'latency_ms'],
                    'redis' => ['status', 'driver', 'latency_ms'],
                    'queue' => ['connection', 'embeddings_pending', 'default_pending', 'failed_jobs'],
                    'vector_index' => ['driver', 'indexed_count', 'healthy', 'menu_version'],
                    'circuit_breakers' => ['openai_reranker_open', 'openai_barista_extractor_open'],
                    'llm_budget' => ['enabled', 'date', 'daily_cost_usd', 'daily_budget_usd', 'remaining_usd', 'usage_percent', 'exceeded'],
                ],
            ]);
    }
}
