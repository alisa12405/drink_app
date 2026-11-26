<?php

namespace Tests\Unit\Services;

use App\Enums\AllergenTag;
use App\Models\Drink;
use App\Models\UserPreference;
use App\Services\DrinkAllergyFilterService;
use Tests\TestCase;

class DrinkAllergyFilterServiceTest extends TestCase
{
    public function test_infers_allergens_accurately_including_non_dairy_milk_exceptions(): void
    {
        $service = new DrinkAllergyFilterService;

        $milkTea = $service->inferAllergens(
            'Trà sữa trân châu đường đen',
            'Trà đen, sữa, trân châu đường đen',
            ['best_seller', 'sweet'],
            'trà sữa',
        );
        $this->assertEqualsCanonicalizing([AllergenTag::Dairy->value, AllergenTag::Caffeine->value], $milkTea);

        $oatAlmondLatte = $service->inferAllergens(
            'Latte hạnh nhân yến mạch',
            'Espresso, sữa yến mạch, syrup hạnh nhân, đá',
            ['coffee', 'oat_milk', 'almond'],
            'latte',
        );
        $this->assertNotContains(AllergenTag::Dairy->value, $oatAlmondLatte);
        $this->assertEqualsCanonicalizing(
            [AllergenTag::Caffeine->value, AllergenTag::Nuts->value, AllergenTag::Gluten->value],
            $oatAlmondLatte,
        );

        $redBeanMilkTea = $service->inferAllergens(
            'Trà sữa đậu đỏ',
            'Trà đen, sữa, đậu đỏ nấu ngọt, đường, đá',
            ['milk_tea', 'red_bean'],
            'trà sữa',
        );
        $this->assertNotContains(AllergenTag::Nuts->value, $redBeanMilkTea);
        $this->assertNotContains(AllergenTag::Soy->value, $redBeanMilkTea);
        $this->assertEqualsCanonicalizing([AllergenTag::Dairy->value, AllergenTag::Caffeine->value], $redBeanMilkTea);

        $orangeJuice = $service->inferAllergens('Nước cam ép', 'Cam tươi', ['fresh', 'vitamin_c'], 'nước ép');
        $this->assertSame([], $orangeJuice);
    }

    public function test_filters_by_structured_allergens_and_vietnamese_allergy_notes(): void
    {
        $service = new DrinkAllergyFilterService;

        $milkTea = new Drink([
            'name' => 'Trà sữa ô long',
            'ingredients' => 'Trà ô long, sữa, trân châu trắng',
            'category' => 'trà sữa',
            'tags' => ['milk_tea'],
            'allergens' => [AllergenTag::Dairy->value, AllergenTag::Caffeine->value],
        ]);
        $strawberryTea = new Drink([
            'name' => 'Trà ô long dâu tây',
            'ingredients' => 'Trà ô long, dâu tây, mứt dâu, syrup đường',
            'category' => 'trà trái cây',
            'tags' => ['fruit_tea', 'strawberry'],
            'allergens' => [AllergenTag::Caffeine->value],
        ]);
        $orangeJuice = new Drink([
            'name' => 'Nước cam ép',
            'ingredients' => 'Cam tươi',
            'category' => 'nước ép',
            'tags' => ['fresh'],
            'allergens' => [],
        ]);

        $preference = new UserPreference([
            'avoid_allergens' => [AllergenTag::Dairy->value],
            'allergy_notes' => 'Dị ứng dau tay',
        ]);

        $result = $service->filter(collect([$milkTea, $strawberryTea, $orangeJuice]), $preference);

        $this->assertSame(2, $result['removed_count']);
        $this->assertCount(1, $result['safe']);
        $this->assertSame('Nước cam ép', $result['safe']->first()->name);
    }

    public function test_never_relaxes_allergy_filter_when_all_drinks_conflict(): void
    {
        $service = new DrinkAllergyFilterService;

        $drink = new Drink([
            'name' => 'Cà phê sữa đá',
            'ingredients' => 'Cà phê phin, sữa đặc, đá',
            'category' => 'cà phê',
            'allergens' => [AllergenTag::Dairy->value, AllergenTag::Caffeine->value],
        ]);
        $preference = new UserPreference([
            'allergy_notes' => 'không uống được sữa bò',
        ]);

        $result = $service->filter(collect([$drink]), $preference);

        $this->assertSame(1, $result['removed_count']);
        $this->assertTrue($result['safe']->isEmpty());
    }

    public function test_filters_free_text_peach_allergy_and_conjunction_notes(): void
    {
        $service = new DrinkAllergyFilterService;

        $peachTea = new Drink([
            'name' => 'Trà đào cam sả',
            'ingredients' => 'Trà đen, đào ngâm, cam vàng, sả, syrup đào',
            'category' => 'trà trái cây',
            'tags' => ['fruit_tea', 'refreshing'],
            'allergens' => [AllergenTag::Caffeine->value],
        ]);
        $strawberryTea = new Drink([
            'name' => 'Trà ô long dâu tây',
            'ingredients' => 'Trà ô long, dâu tây, syrup đường',
            'category' => 'trà trái cây',
            'tags' => ['fruit_tea', 'strawberry'],
            'allergens' => [AllergenTag::Caffeine->value],
        ]);
        $orangeJuice = new Drink([
            'name' => 'Nước cam ép',
            'ingredients' => 'Cam tươi',
            'category' => 'nước ép',
            'tags' => ['fresh'],
            'allergens' => [],
        ]);

        $peachOnly = new UserPreference(['allergy_notes' => 'dị ứng đào']);
        $peachResult = $service->filter(collect([$peachTea, $strawberryTea, $orangeJuice]), $peachOnly);
        $this->assertSame(1, $peachResult['removed_count']);
        $this->assertSame(['Trà ô long dâu tây', 'Nước cam ép'], $peachResult['safe']->pluck('name')->all());

        $bothNotes = new UserPreference(['allergy_notes' => 'dị ứng đào và dâu tây']);
        $bothResult = $service->filter(collect([$peachTea, $strawberryTea, $orangeJuice]), $bothNotes);
        $this->assertSame(2, $bothResult['removed_count']);
        $this->assertSame(['Nước cam ép'], $bothResult['safe']->pluck('name')->all());
    }
}
