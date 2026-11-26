<?php

namespace App\Services;

use App\Enums\AllergenTag;
use App\Models\Drink;
use App\Models\UserPreference;
use Illuminate\Support\Collection;

class DrinkAllergyFilterService
{
    /**
     * Non-dairy milk/cream phrases removed before checking dairy keywords.
     *
     * @var list<string>
     */
    private const NON_DAIRY_PHRASES = [
        'sua yen mach',
        'oat milk',
        'oat_milk',
        'sua dau nanh',
        'soy milk',
        'soy_milk',
        'sua hanh nhan',
        'almond milk',
        'sua hat',
        'nut milk',
        'sua dua',
        'kem dua',
        'foam dua',
        'coconut milk',
        'coconut cream',
        'khong sua',
        'no milk',
        'no_milk',
        'dairy free',
        'dairy-free',
    ];

    /**
     * @var array<string, list<string>>
     */
    private const ALLERGEN_PATTERNS = [
        AllergenTag::Dairy->value => [
            'sua tuoi',
            'sua dac',
            'sua chua',
            'sua bo',
            'tra sua',
            'bot sua',
            'kem pho mai',
            'pho mai',
            'kem tuoi',
            'whipping',
            'dairy',
            'lactose',
            'fresh_milk',
            'milk_tea',
            'milk_foam',
            'cheese_foam',
            'cheese',
            'yogurt',
            'milky',
            'milk',
            'sua',
            'kem',
        ],
        AllergenTag::Caffeine->value => [
            'ca phe',
            'espresso',
            'cold brew',
            'cold_brew',
            'americano',
            'cappuccino',
            'macchiato',
            'bac xiu',
            'caffeine',
            'coffee',
            'vietnamese_coffee',
            'matcha',
            'hong tra',
            'tra den',
            'tra xanh',
            'tra nhai',
            'tra o long',
            'tra olong',
            'tra sua',
            'tra dao',
            'tra vai',
            'tra dua',
            'oolong',
            'black_tea',
            'fruit_tea',
            'milk_tea',
            'tea',
            'tra',
        ],
        AllergenTag::Nuts->value => [
            'dau phong',
            'hanh nhan',
            'hat phi',
            'hat de',
            'hat dieu',
            'oc cho',
            'macca',
            'pistachio',
            'peanut',
            'almond',
            'hazelnut',
            'chestnut',
            'cashew',
            'walnut',
            'nuts',
            'nut',
            'lac',
        ],
        AllergenTag::Soy->value => [
            'dau nanh',
            'sua dau nanh',
            'soy_milk',
            'soybean',
            'soya',
            'soy',
            'tofu',
        ],
        AllergenTag::Gluten->value => [
            'yen mach',
            'lua mach',
            'banh quy',
            'cookie',
            'oreo',
            'oat_milk',
            'gluten',
            'wheat',
            'barley',
            'oat',
        ],
    ];

    /**
     * @var list<string>
     */
    private const NOTE_PREFIXES = [
        'bi di ung voi',
        'di ung voi',
        'bi di ung',
        'di ung',
        'khong uong duoc',
        'khong dung duoc',
        'khong an duoc',
        'khong uong',
        'khong dung',
        'khong an',
        'tranh dung',
        'tranh uong',
        'tranh',
        'kieng',
        'allergic to',
        'allergy to',
        'allergy',
        'avoid',
        'without',
        'no',
    ];

    /**
     * Infer structured allergen tags from a drink's metadata.
     *
     * @param  array<int, string>|null  $tags
     * @return list<string>
     */
    public function inferAllergens(
        string $name,
        ?string $ingredients = null,
        ?array $tags = [],
        ?string $category = null,
    ): array {
        $combined = $this->normalizeText(implode(' ', array_filter([
            $name,
            $ingredients ?? '',
            implode(' ', $tags ?? []),
            $category ?? '',
        ])));

        if ($combined === '') {
            return [];
        }

        $dairyHaystack = $this->stripPhrases($combined, self::NON_DAIRY_PHRASES);
        $detected = [];

        foreach (AllergenTag::cases() as $allergen) {
            $haystack = $allergen === AllergenTag::Dairy ? $dairyHaystack : $combined;

            if ($this->containsAnyTerm($haystack, self::ALLERGEN_PATTERNS[$allergen->value])) {
                $detected[] = $allergen->value;
            }
        }

        return $detected;
    }

    /**
     * Filter drinks strictly so no drink violating a user's allergens or allergy notes remains.
     *
     * @param  Collection<int, Drink>  $drinks
     * @return array{safe: Collection<int, Drink>, removed_count: int}
     */
    public function filter(Collection $drinks, ?UserPreference $preference): array
    {
        if ($preference === null || $drinks->isEmpty()) {
            return [
                'safe' => $drinks->values(),
                'removed_count' => 0,
            ];
        }

        $rules = $this->extractRules($preference);
        if ($rules['allergens'] === [] && $rules['keywords'] === []) {
            return [
                'safe' => $drinks->values(),
                'removed_count' => 0,
            ];
        }

        $safe = $drinks
            ->reject(fn (Drink $drink): bool => $this->hasConflict($drink, $rules))
            ->values();

        return [
            'safe' => $safe,
            'removed_count' => $drinks->count() - $safe->count(),
        ];
    }

    /**
     * Filter drinks using the user's preference rules merged with additional allergen tags (e.g. from NL prompt).
     *
     * @param  Collection<int, Drink>  $drinks
     * @param  array<int, string>  $extraAllergens
     * @return array{
     *     safe: Collection<int, Drink>,
     *     removed_count: int,
     *     profile_allergens: list<string>,
     *     merged_allergens: list<string>
     * }
     */
    public function filterWithExtraAllergens(
        Collection $drinks,
        ?UserPreference $preference,
        array $extraAllergens = [],
    ): array {
        $rules = $preference !== null
            ? $this->extractRules($preference)
            : ['allergens' => [], 'keywords' => []];

        $profileAllergens = $rules['allergens'];
        $validValues = AllergenTag::values();
        $normalizedExtras = array_values(array_unique(array_filter(
            $extraAllergens,
            static fn (mixed $item): bool => is_string($item) && in_array($item, $validValues, true),
        )));

        $mergedAllergens = array_values(array_unique(array_merge($profileAllergens, $normalizedExtras)));
        $mergedRules = [
            'allergens' => $mergedAllergens,
            'keywords' => $rules['keywords'],
        ];

        if ($drinks->isEmpty() || ($mergedRules['allergens'] === [] && $mergedRules['keywords'] === [])) {
            return [
                'safe' => $drinks->values(),
                'removed_count' => 0,
                'profile_allergens' => $profileAllergens,
                'merged_allergens' => $mergedAllergens,
            ];
        }

        $safe = $drinks
            ->reject(fn (Drink $drink): bool => $this->hasConflict($drink, $mergedRules))
            ->values();

        return [
            'safe' => $safe,
            'removed_count' => $drinks->count() - $safe->count(),
            'profile_allergens' => $profileAllergens,
            'merged_allergens' => $mergedAllergens,
        ];
    }

    /**
     * Return allergen enum values resolved from a user's profile (avoid_allergens + allergy_notes).
     *
     * @return list<string>
     */
    public function resolvedProfileAllergens(?UserPreference $preference): array
    {
        if ($preference === null) {
            return [];
        }

        return $this->extractRules($preference)['allergens'];
    }

    /**
     * Determine whether a drink violates the user's declared allergens or allergy notes.
     */
    public function violates(Drink $drink, ?UserPreference $preference): bool
    {
        if ($preference === null) {
            return false;
        }

        $rules = $this->extractRules($preference);
        if ($rules['allergens'] === [] && $rules['keywords'] === []) {
            return false;
        }

        return $this->hasConflict($drink, $rules);
    }

    /**
     * @return array{allergens: list<string>, keywords: list<string>}
     */
    private function extractRules(UserPreference $preference): array
    {
        $validValues = AllergenTag::values();
        $avoidAllergens = array_values(array_unique(array_filter(
            is_array($preference->avoid_allergens) ? $preference->avoid_allergens : [],
            static fn (mixed $item): bool => is_string($item) && in_array($item, $validValues, true),
        )));

        $keywords = [];
        $rawNotes = trim((string) ($preference->allergy_notes ?? ''));

        if ($rawNotes !== '') {
            $segments = preg_split('/[,;\n|\/+&]+|\s+(?:và|va|and)\s+/iu', $rawNotes) ?: [];

            foreach ($segments as $segment) {
                $cleaned = $this->stripLeadingPrefixes($this->normalizeText($segment));
                if ($cleaned === '' || mb_strlen($cleaned) < 2) {
                    continue;
                }

                $matchedAllergens = $this->mapNoteToAllergens($cleaned);
                if ($matchedAllergens !== []) {
                    foreach ($matchedAllergens as $allergen) {
                        if (! in_array($allergen, $avoidAllergens, true)) {
                            $avoidAllergens[] = $allergen;
                        }
                    }
                } else {
                    $keywords[] = $cleaned;
                }
            }
        }

        return [
            'allergens' => $avoidAllergens,
            'keywords' => array_values(array_unique($keywords)),
        ];
    }

    /**
     * @param  array{allergens: list<string>, keywords: list<string>}  $rules
     */
    private function hasConflict(Drink $drink, array $rules): bool
    {
        $drinkAllergens = $this->resolvedDrinkAllergens($drink);

        if ($rules['allergens'] !== [] && array_intersect($drinkAllergens, $rules['allergens']) !== []) {
            return true;
        }

        if ($rules['keywords'] === []) {
            return false;
        }

        $haystack = $this->normalizeText(implode(' ', array_filter([
            $drink->name,
            $drink->ingredients ?? '',
            implode(' ', $drink->tags ?? []),
            $drink->category,
        ])));

        return $this->containsAnyTerm($haystack, $rules['keywords']);
    }

    /**
     * @return list<string>
     */
    private function resolvedDrinkAllergens(Drink $drink): array
    {
        if (is_array($drink->allergens)) {
            $validValues = AllergenTag::values();

            return array_values(array_unique(array_filter(
                $drink->allergens,
                static fn (mixed $item): bool => is_string($item) && in_array($item, $validValues, true),
            )));
        }

        return $this->inferAllergens(
            $drink->name,
            $drink->ingredients,
            $drink->tags ?? [],
            $drink->category,
        );
    }

    /**
     * @return list<string>
     */
    private function mapNoteToAllergens(string $normalizedSegment): array
    {
        $matched = [];
        $dairySegment = $this->stripPhrases($normalizedSegment, self::NON_DAIRY_PHRASES);

        foreach (AllergenTag::cases() as $allergen) {
            $target = $allergen === AllergenTag::Dairy ? $dairySegment : $normalizedSegment;
            if ($this->containsAnyTerm($target, self::ALLERGEN_PATTERNS[$allergen->value])) {
                $matched[] = $allergen->value;
            }
        }

        return $matched;
    }

    private function stripLeadingPrefixes(string $text): string
    {
        $result = trim($text);
        $changed = true;

        while ($changed && $result !== '') {
            $changed = false;
            foreach (self::NOTE_PREFIXES as $prefix) {
                if (preg_match('/^'.preg_quote($prefix, '/').'(?:\s+|$)/', $result) === 1) {
                    $result = trim(substr($result, strlen($prefix)));
                    $changed = true;
                    break;
                }
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $phrases
     */
    private function stripPhrases(string $text, array $phrases): string
    {
        $cleaned = $text;

        foreach ($phrases as $phrase) {
            $cleaned = (string) preg_replace(
                '/(?<![a-z0-9_])'.preg_quote($phrase, '/').'(?![a-z0-9_])/',
                ' ',
                $cleaned,
            );
        }

        return trim((string) preg_replace('/\s+/', ' ', $cleaned));
    }

    /**
     * @param  list<string>  $terms
     */
    private function containsAnyTerm(string $haystack, array $terms): bool
    {
        if ($haystack === '') {
            return false;
        }

        foreach ($terms as $term) {
            $normalizedTerm = $this->normalizeText($term);
            if ($normalizedTerm === '') {
                continue;
            }

            if (preg_match('/(?<![a-z0-9_])'.preg_quote($normalizedTerm, '/').'(?![a-z0-9_])/', $haystack) === 1) {
                return true;
            }
        }

        return false;
    }

    public function normalizeText(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');

        $transliterated = strtr($lower, [
            'à' => 'a', 'á' => 'a', 'ả' => 'a', 'ã' => 'a', 'ạ' => 'a',
            'ă' => 'a', 'ằ' => 'a', 'ắ' => 'a', 'ẳ' => 'a', 'ẵ' => 'a', 'ặ' => 'a',
            'â' => 'a', 'ầ' => 'a', 'ấ' => 'a', 'ẩ' => 'a', 'ẫ' => 'a', 'ậ' => 'a',
            'đ' => 'd',
            'è' => 'e', 'é' => 'e', 'ẻ' => 'e', 'ẽ' => 'e', 'ẹ' => 'e',
            'ê' => 'e', 'ề' => 'e', 'ế' => 'e', 'ể' => 'e', 'ễ' => 'e', 'ệ' => 'e',
            'ì' => 'i', 'í' => 'i', 'ỉ' => 'i', 'ĩ' => 'i', 'ị' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ỏ' => 'o', 'õ' => 'o', 'ọ' => 'o',
            'ô' => 'o', 'ồ' => 'o', 'ố' => 'o', 'ổ' => 'o', 'ỗ' => 'o', 'ộ' => 'o',
            'ơ' => 'o', 'ờ' => 'o', 'ớ' => 'o', 'ở' => 'o', 'ỡ' => 'o', 'ợ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'ủ' => 'u', 'ũ' => 'u', 'ụ' => 'u',
            'ư' => 'u', 'ừ' => 'u', 'ứ' => 'u', 'ử' => 'u', 'ữ' => 'u', 'ự' => 'u',
            'ỳ' => 'y', 'ý' => 'y', 'ỷ' => 'y', 'ỹ' => 'y', 'ỵ' => 'y',
        ]);

        return trim((string) preg_replace('/[^a-z0-9_]+/', ' ', $transliterated));
    }
}
