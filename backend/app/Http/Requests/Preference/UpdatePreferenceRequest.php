<?php

namespace App\Http\Requests\Preference;

use App\Enums\AllergenTag;
use App\Enums\IceLevel;
use App\Enums\SugarLevel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdatePreferenceRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const SWEETNESS_TAGS = ['sweet', 'less_sweet', 'no_added_sugar'];

    /**
     * @var list<string>
     */
    private const MILK_TAGS = ['no_milk', 'milky'];

    /**
     * @var array<string, list<string>>
     */
    private const ALLOWED_SUGAR_BY_TAG = [
        'no_added_sugar' => [SugarLevel::Zero->value],
        'less_sweet' => [SugarLevel::Zero->value, SugarLevel::Thirty->value, SugarLevel::Fifty->value],
        'sweet' => [SugarLevel::Seventy->value, SugarLevel::Hundred->value],
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'taste_tags' => ['sometimes', 'nullable', 'array'],
            'taste_tags.*' => ['string', 'max:50'],
            'avoid_allergens' => ['sometimes', 'nullable', 'array'],
            'avoid_allergens.*' => [Rule::enum(AllergenTag::class)],
            'sugar_level_default' => ['sometimes', Rule::enum(SugarLevel::class)],
            'ice_level_default' => ['sometimes', Rule::enum(IceLevel::class)],
            'allergy_notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $existing = $this->user()?->preference()->first();

                $rawTags = $this->has('taste_tags')
                    ? ($this->input('taste_tags') ?? [])
                    : ($existing?->taste_tags ?? []);
                $tags = array_values(array_unique(array_filter(
                    is_array($rawTags) ? $rawTags : [],
                    static fn (mixed $tag): bool => is_string($tag) && trim($tag) !== '',
                )));

                $sweetnessTags = array_values(array_intersect($tags, self::SWEETNESS_TAGS));
                if (count($sweetnessTags) > 1) {
                    $validator->errors()->add(
                        'taste_tags',
                        'Không thể chọn đồng thời các sở thích độ ngọt trái ngược nhau (Ngọt, Ít ngọt, Không thêm đường).',
                    );
                }

                $milkTags = array_values(array_intersect($tags, self::MILK_TAGS));
                if (count($milkTags) > 1) {
                    $validator->errors()->add(
                        'taste_tags',
                        'Không thể chọn đồng thời "Không sữa" và "Béo sữa".',
                    );
                }

                if (count($sweetnessTags) !== 1) {
                    return;
                }

                $effectiveSugar = $this->has('sugar_level_default')
                    ? (string) $this->input('sugar_level_default')
                    : ($existing?->sugar_level_default?->value ?? SugarLevel::Hundred->value);

                $activeTag = $sweetnessTags[0];
                $allowedSugars = self::ALLOWED_SUGAR_BY_TAG[$activeTag] ?? [];

                if ($allowedSugars !== [] && ! in_array($effectiveSugar, $allowedSugars, true)) {
                    $message = match ($activeTag) {
                        'no_added_sugar' => 'Sở thích "Không thêm đường" chỉ phù hợp với mức đường 0%.',
                        'less_sweet' => 'Sở thích "Ít ngọt" chỉ phù hợp với mức đường từ 0% đến 50%.',
                        'sweet' => 'Sở thích "Ngọt" chỉ phù hợp với mức đường 70% hoặc 100%.',
                        default => 'Mức đường mặc định không khớp với sở thích độ ngọt đã chọn.',
                    };

                    $validator->errors()->add('sugar_level_default', $message);
                }
            },
        ];
    }
}
