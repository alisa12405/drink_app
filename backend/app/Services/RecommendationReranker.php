<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class RecommendationReranker
{
    /**
     * @var array<string, string>
     */
    private const TASTE_TAG_LABELS = [
        'sweet' => 'ngọt đậm',
        'less_sweet' => 'ít ngọt',
        'no_added_sugar' => 'không thêm đường',
        'coffee' => 'cà phê',
        'no_milk' => 'không sữa',
        'fruit_tea' => 'trà trái cây',
        'refreshing' => 'vị thanh nhẹ, dễ uống',
        'fresh' => 'trái cây tươi',
        'matcha' => 'matcha',
        'chocolate' => 'chocolate',
        'milky' => 'béo sữa',
        'oat_milk' => 'sữa yến mạch',
    ];

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $context
     * @param  array<int, string>  $tasteTags
     * @param  array<string, mixed>  $extra
     * @return array{summary: string, recommendations: array<int, array{drink_id: int, explanation: string}>}|null
     */
    public function rerank(
        array $candidates,
        array $context,
        array $tasteTags = [],
        array $extra = [],
    ): ?array {
        $key = (string) config('services.openai.key');
        if ($key === '' || $candidates === [] || Cache::get('openai:reranker:unavailable') === true) {
            return null;
        }

        $slicedTags = array_slice($tasteTags, 0, 5);
        $tasteLabels = array_map(
            static fn (string $tag): string => self::TASTE_TAG_LABELS[$tag] ?? $tag,
            $slicedTags,
        );

        $input = [
            'context' => array_diff_key($context, ['suggestion' => true, 'filter_summary' => true]),
            'weather_feeling' => $extra['weather_feeling'] ?? null,
            'weather_guidance' => $extra['weather_guidance'] ?? null,
            'taste_tags' => $slicedTags,
            'taste_labels' => $tasteLabels,
            'sugar_level_default' => $extra['sugar_level_default'] ?? null,
            'removed_by_allergy' => (int) ($extra['removed_by_allergy'] ?? 0),
            'candidates' => array_map(static fn (array $candidate): array => [
                'drink_id' => $candidate['drink_id'],
                'name' => $candidate['name'],
                'category' => $candidate['category'],
                'tags' => $candidate['tags'],
                'temperature_type' => $candidate['temperature_type'],
                'low_rated' => (bool) ($candidate['low_rated'] ?? false),
                'score' => $candidate['score'],
            ], $candidates),
        ];

        $instructions = implode(' ', [
            'Bạn là nhân viên pha chế và tư vấn đồ uống thân thiện, hiểu vị tại quán Smart Drink, đang trực tiếp tiếp chuyện khi khách vừa bước vào quán hỏi hôm nay uống gì ngon.',
            'BẮT BUỘC chọn ĐỦ 5 đồ uống phù hợp nhất (hoặc toàn bộ candidates nếu danh sách ít hơn 5 món), chỉ dùng drink_id có trong candidates, và viết explanation riêng biệt cho TỪNG món.',
            'KHÔNG được trả về ít hơn 5 món chỉ vì phần lớn ứng viên là đồ lạnh (cold). Tránh ưu tiên các món có low_rated=true nếu còn lựa chọn phù hợp khác.',
            'QUY TẮC THỜI TIẾT BẮT BUỘC (theo cảm nhận Việt Nam/Hà Nội): luôn tuân thủ chặt weather_feeling và weather_guidance trong input.',
            'Cụ thể: nhiệt độ <= 18°C là trời rét/rất lạnh; 18.1–22°C là trời lạnh — TUYỆT ĐỐI KHÔNG gọi 18–22°C là "thời tiết mát mẻ" và KHÔNG mời đồ "mát lạnh giải nhiệt".',
            'Khi trời lạnh (<= 22°C), hãy xếp món nóng (hot) hoặc món dùng được nóng (both) lên đầu tiên nếu hợp khẩu vị, sau đó chọn thêm các món hợp gu nhất để đủ 5 món và tinh tế nhắc khách gọi ít đá hoặc không đá cho các món cold để uống êm họng.',
            'Khi nhiệt độ >= 28°C là trời nóng, hãy gợi ý đồ uống mát lạnh giải nhiệt và không gọi là mát mẻ.',
            'Viết summary bằng tiếng Việt tự nhiên, ấm áp như lời nhân viên bán hàng trò chuyện trực tiếp với khách tại quầy (xưng "quán" hoặc "mình", gọi khách là "bạn"), dài 2 đến 3 câu trọn vẹn (khoảng 55–85 từ):',
            'mở đầu bắt chuyện đúng cảm nhận thời tiết và khung giờ hiện tại, kết nối tự nhiên với khẩu vị/mức đường/ngữ cảnh của khách (nếu removed_by_allergy > 0 thì nhắc nhẹ quán đã lọc sẵn tránh các thành phần bạn cần kiêng), và gọi tên gợi mở 1–2 món tiêu biểu cùng cách thưởng thức (uống nóng hoặc ít đá).',
            'Với MỖI món trong 5 recommendations, viết explanation riêng gồm 2 câu ngắn tự nhiên (25–42 từ) như lời barista giới thiệu tại quầy: mô tả hương vị đặc trưng, cảm giác khi uống, lý do hợp khẩu vị khách và mẹo gọi nóng/ít đá phù hợp thời tiết.',
            'Không đưa tuyên bố an toàn y tế tuyệt đối.',
        ]);

        try {
            $response = Http::baseUrl(rtrim((string) config('services.openai.base_url'), '/'))
                ->withToken($key)
                ->acceptJson()
                ->timeout((int) config('services.openai.rerank_timeout', 3))
                ->connectTimeout(2)
                ->post('/responses', [
                    'model' => config('services.openai.rerank_model'),
                    'store' => false,
                    'instructions' => $instructions,
                    'input' => json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'max_output_tokens' => 1200,
                    'text' => [
                        'format' => [
                            'type' => 'json_schema',
                            'name' => 'drink_recommendations',
                            'strict' => true,
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'summary' => ['type' => 'string'],
                                    'recommendations' => [
                                        'type' => 'array',
                                        'maxItems' => 5,
                                        'items' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'drink_id' => ['type' => 'integer'],
                                                'explanation' => ['type' => 'string'],
                                            ],
                                            'required' => ['drink_id', 'explanation'],
                                            'additionalProperties' => false,
                                        ],
                                    ],
                                ],
                                'required' => ['summary', 'recommendations'],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                ])
                ->throw();
        } catch (Throwable $exception) {
            Cache::put('openai:reranker:unavailable', true, 300);

            throw $exception;
        }

        $text = $this->outputText($response->json());
        $decoded = json_decode($text, true);
        if (! is_array($decoded) || ! is_array($decoded['recommendations'] ?? null) || ! is_string($decoded['summary'] ?? null)) {
            throw new RuntimeException('OpenAI returned an invalid recommendation payload.');
        }

        return [
            'summary' => mb_substr(trim($decoded['summary']), 0, 550),
            'recommendations' => $decoded['recommendations'],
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

        throw new RuntimeException('OpenAI response did not contain output text.');
    }
}
