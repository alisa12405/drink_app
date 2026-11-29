<?php

namespace App\Services\Recommendation;

use App\Enums\IceLevel;
use App\Enums\SugarLevel;
use App\Models\UserPreference;
use App\Services\Telemetry\ExternalCallLogger;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class BaristaReranker
{
    private const CIRCUIT_CACHE_KEY = 'openai:reranker:unavailable';

    public function __construct(
        private readonly ExternalCallLogger $callLogger,
    ) {}

    /**
     * Re-rank filtered real menu candidates and generate natural barista advice + suggested drink options.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $constraints
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $extra
     * @return array{
     *     barista_message: string,
     *     recommendations: array<int, array{
     *         drink_id: int,
     *         explanation: string,
     *         suggested_sugar_level: string,
     *         suggested_ice_level: string,
     *         suggested_serving_temperature: string
     *     }>,
     *     usage: array{
     *         llm_latency_ms: int,
     *         prompt_tokens: int|null,
     *         completion_tokens: int|null,
     *         estimated_cost_usd: float|null
     *     }
     * }|null
     */
    public function rerank(
        string $query,
        array $candidates,
        array $constraints,
        array $context,
        ?UserPreference $preference = null,
        array $extra = [],
    ): ?array {
        $key = (string) config('services.openai.key');
        if ($key === '' || $candidates === [] || Cache::get(self::CIRCUIT_CACHE_KEY) === true) {
            return null;
        }

        $sugarValues = array_map(static fn (SugarLevel $case): string => $case->value, SugarLevel::cases());
        $iceValues = array_map(static fn (IceLevel $case): string => $case->value, IceLevel::cases());

        $input = [
            'customer_query' => $query,
            'extracted_constraints' => $constraints,
            'context' => [
                'hour' => $context['hour'] ?? null,
                'weather' => $context['weather'] ?? null,
                'temperature_c' => $context['temperature'] ?? null,
            ],
            'user_defaults' => [
                'sugar_level' => $preference?->sugar_level_default?->value,
                'ice_level' => $preference?->ice_level_default?->value,
                'taste_tags' => array_slice(array_values(array_filter($preference?->taste_tags ?? [])), 0, 5),
            ],
            'applied_profile_allergens' => $extra['applied_profile_allergens'] ?? [],
            'merged_allergens' => $extra['merged_allergens'] ?? [],
            'temperature_relaxed' => (bool) ($extra['temperature_relaxed'] ?? false),
            'candidates' => array_map(static fn (array $candidate): array => [
                'drink_id' => $candidate['drink_id'],
                'name' => $candidate['name'],
                'category' => $candidate['category'],
                'ingredients' => mb_substr((string) ($candidate['drink']?->ingredients ?? ''), 0, 140),
                'description' => mb_substr((string) ($candidate['drink']?->description ?? ''), 0, 140),
                'price' => (int) round((float) ($candidate['drink']?->price ?? 0)),
                'calories' => $candidate['drink']?->calories,
                'temperature_type' => $candidate['temperature_type'],
                'tags' => $candidate['tags'],
                'allergens' => $candidate['drink']?->allergens ?? [],
                'low_rated' => (bool) ($candidate['low_rated'] ?? false),
                'score' => $candidate['score'],
            ], $candidates),
        ];

        $instructions = implode(' ', [
            'Bạn là nhân viên pha chế (AI Barista) thân thiện, am hiểu khẩu vị tại quán Smart Drink.',
            'NHIỆM VỤ: Từ danh sách candidates ĐÃ ĐƯỢC LỌC SẴN bên dưới, chọn tối đa 5 món phù hợp nhất (nếu candidates có ít hơn 5 món thì chọn tất cả candidates).',
            'QUY TẮC THẾ GIỚI ĐÓNG BẮT BUỘC (KHÔNG NGOẠI LỆ):',
            '1) TUYỆT ĐỐI CHỈ ĐƯỢC DÙNG drink_id và TÊN MÓN CÓ TRONG candidates. CẤM tuyệt đối nhắc tới, gợi mở hay khuyên dùng bất kỳ đồ uống nào KHÔNG có trong candidates (như trà thảo mộc, trà hoa cúc, trà gừng, sữa ấm, nước lọc...) trong cả barista_message lẫn explanation.',
            '2) CẤM tự bác bỏ món đang nằm trong recommendations (tuyệt đối KHÔNG viết kiểu "mình sẽ không đề xuất món này", "thay vào đó hãy thử...").',
            '3) CẤM khuyên hay gợi ý đồ uống chứa thành phần nằm trong merged_allergens (ví dụ nếu có "dairy" thì cấm nhắc sữa ấm/sữa tươi). Không đưa tuyên bố y tế tuyệt đối.',
            '4) Nếu temperature_relaxed=true (quán hiện không có món nóng/lạnh thỏa đồng thời mọi điều kiện kiêng của khách), trong barista_message hãy nói thật khéo rằng menu hiện chưa có món đúng nhiệt độ đạt hết điều kiện kiêng nên quán gợi ý các món an toàn gần nhất và khuyên chọn Không đá cho dịu bụng.',
            '5) CHỈ được mô tả màu sắc, độ bắt mắt, tầng lớp hoặc hương vị dựa trên name, ingredients và description có thật của món đó; CẤM tự bịa topping, hình trang trí hay lớp kem/sữa không có trong ingredients. Với món phục vụ nóng (suggested_serving_temperature="hot"), KHÔNG nhắc khách chọn "Không đá".',
            'Viết barista_message bằng tiếng Việt tự nhiên, ấm áp như đang trò chuyện với khách tại quầy (2-3 câu ngắn).',
            'Với mỗi món trong recommendations:',
            '- explanation: 1-2 câu tự nhiên (20-38 từ) chỉ tập trung mô tả đúng món đó, hương vị thực tế, vì sao hợp điều kiện an toàn của khách và gợi ý đường/đá (ví dụ chọn Không đá nếu trời lạnh hoặc cần êm bụng).',
            '- suggested_serving_temperature: "hot" nếu món có temperature_type="hot" hoặc "both" khi khách cần đồ ấm; bắt buộc "cold" nếu temperature_type="cold".',
            '- suggested_sugar_level: chọn 1 trong ["0","30","50","70","100"] phù hợp yêu cầu (ví dụ ít ngọt/giảm cân -> "30" hoặc "0"; bình thường ưu tiên user_defaults.sugar_level nếu hợp lý).',
            '- suggested_ice_level: nếu suggested_serving_temperature="hot" bắt buộc chọn "no_ice"; ngược lại chọn trong ["no_ice","less_ice","normal_ice","extra_ice"] (nếu khách thích đồ ấm mà món là cold -> chọn "no_ice").',
        ]);

        $startedAt = hrtime(true);

        try {
            $response = Http::baseUrl(rtrim((string) config('services.openai.base_url'), '/'))
                ->withToken($key)
                ->acceptJson()
                ->timeout((int) config('recommendation.barista.rerank_timeout', 12))
                ->connectTimeout(2)
                ->post('/responses', [
                    'model' => config('services.openai.rerank_model', 'gpt-4o-mini'),
                    'store' => false,
                    'instructions' => $instructions,
                    'input' => json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'max_output_tokens' => 1300,
                    'text' => [
                        'format' => [
                            'type' => 'json_schema',
                            'name' => 'barista_recommendations',
                            'strict' => true,
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'barista_message' => ['type' => 'string'],
                                    'recommendations' => [
                                        'type' => 'array',
                                        'maxItems' => 5,
                                        'items' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'drink_id' => ['type' => 'integer'],
                                                'explanation' => ['type' => 'string'],
                                                'suggested_sugar_level' => [
                                                    'type' => 'string',
                                                    'enum' => $sugarValues,
                                                ],
                                                'suggested_ice_level' => [
                                                    'type' => 'string',
                                                    'enum' => $iceValues,
                                                ],
                                                'suggested_serving_temperature' => [
                                                    'type' => 'string',
                                                    'enum' => ['hot', 'cold'],
                                                ],
                                            ],
                                            'required' => [
                                                'drink_id',
                                                'explanation',
                                                'suggested_sugar_level',
                                                'suggested_ice_level',
                                                'suggested_serving_temperature',
                                            ],
                                            'additionalProperties' => false,
                                        ],
                                    ],
                                ],
                                'required' => ['barista_message', 'recommendations'],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                ])
                ->throw();
        } catch (Throwable $exception) {
            Cache::put(self::CIRCUIT_CACHE_KEY, true, 300);
            $this->callLogger->logFailure(
                'openai',
                'barista_rerank',
                $exception instanceof RequestException ? $exception->response->status() : null,
                max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000)),
                $exception,
            );

            throw $exception;
        }

        $llmLatencyMs = max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000));
        $payload = $response->json();
        $usage = $this->extractUsage(is_array($payload) ? $payload : [], $llmLatencyMs);
        $this->callLogger->logSuccess('openai', 'barista_rerank', $response->status(), $llmLatencyMs, [
            'tokens_in' => $usage['prompt_tokens'],
            'tokens_out' => $usage['completion_tokens'],
            'estimated_cost_usd' => $usage['estimated_cost_usd'],
        ]);
        $decoded = json_decode($this->outputText(is_array($payload) ? $payload : []), true);

        if (
            ! is_array($decoded)
            || ! is_string($decoded['barista_message'] ?? null)
            || ! is_array($decoded['recommendations'] ?? null)
        ) {
            throw new RuntimeException('OpenAI returned an invalid barista recommendation payload.');
        }

        return [
            'barista_message' => mb_substr(trim($decoded['barista_message']), 0, 550),
            'recommendations' => $decoded['recommendations'],
            'usage' => $usage,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{llm_latency_ms: int, prompt_tokens: int|null, completion_tokens: int|null, estimated_cost_usd: float|null}
     */
    private function extractUsage(array $payload, int $latencyMs): array
    {
        $usage = is_array($payload['usage'] ?? null) ? $payload['usage'] : [];
        $promptTokens = is_numeric($usage['input_tokens'] ?? null)
            ? (int) $usage['input_tokens']
            : (is_numeric($usage['prompt_tokens'] ?? null) ? (int) $usage['prompt_tokens'] : null);
        $completionTokens = is_numeric($usage['output_tokens'] ?? null)
            ? (int) $usage['output_tokens']
            : (is_numeric($usage['completion_tokens'] ?? null) ? (int) $usage['completion_tokens'] : null);

        $cost = null;
        if ($promptTokens !== null || $completionTokens !== null) {
            $inRate = (float) config('recommendation.llm_pricing.input_per_1m_usd', 0.15);
            $outRate = (float) config('recommendation.llm_pricing.output_per_1m_usd', 0.60);
            $cost = round(((($promptTokens ?? 0) / 1_000_000) * $inRate) + ((($completionTokens ?? 0) / 1_000_000) * $outRate), 6);
        }

        return [
            'llm_latency_ms' => $latencyMs,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'estimated_cost_usd' => $cost,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function outputText(array $payload): string
    {
        foreach ($payload['output'] ?? [] as $output) {
            foreach ($output['content'] ?? [] as $content) {
                if (($content['type'] ?? null) === 'output_text' && is_string($content['text'] ?? null)) {
                    return $content['text'];
                }
            }
        }

        throw new RuntimeException('OpenAI barista response did not contain output text.');
    }
}
