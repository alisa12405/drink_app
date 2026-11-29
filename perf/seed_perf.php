<?php

declare(strict_types=1);

use App\Contracts\VectorIndexInterface;
use App\Models\Drink;
use App\Models\User;
use App\Models\UserPreference;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Contracts\Console\Kernel;

require '/var/www/html/vendor/autoload.php';

$app = require '/var/www/html/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Seed baseline menu, tables, toppings, test customer and admin
$app->make(DatabaseSeeder::class)->run();

function deterministicNormalizedVector(int $seed, int $dims = 1536): array
{
    $vec = [];
    $normSq = 0.0;
    for ($i = 0; $i < $dims; $i++) {
        $val = sin(($seed + 1) * ($i + 1) * 0.13) * cos(($i + 7) * 0.07);
        $vec[] = $val;
        $normSq += $val * $val;
    }
    $norm = sqrt($normSq) ?: 1.0;

    return array_map(static fn (float $v): float => round($v / $norm, 6), $vec);
}

$drinks = Drink::query()->where('is_available', true)->orderBy('id')->get();
$vectorIndex = $app->make(VectorIndexInterface::class);

foreach ($drinks as $drink) {
    if (! is_array($drink->description_embedding) || count($drink->description_embedding) === 0) {
        $drink->forceFill([
            'description_embedding' => deterministicNormalizedVector($drink->id),
        ])->saveQuietly();
    }
    $vectorIndex->upsertDrink($drink);
}

// Create 30 load-test customer accounts + one dedicated rate-limit check user
$customerTokens = [];
for ($i = 1; $i <= 30; $i++) {
    $email = "perf{$i}@example.com";
    $user = User::query()->firstOrCreate(
        ['email' => $email],
        [
            'name' => "Perf Customer {$i}",
            'password' => 'password',
            'role' => 'customer',
            'is_active' => true,
        ],
    );

    UserPreference::query()->updateOrCreate(
        ['user_id' => $user->id],
        [
            'taste_tags' => ['ít ngọt', 'thanh mát'],
            'sugar_level_default' => '50',
            'ice_level_default' => 'less_ice',
            'avoid_allergens' => [],
            'profile_text' => "Sở thích: ít ngọt, thanh mát (perf {$i})",
            'profile_embedding' => deterministicNormalizedVector(1000 + $i),
        ],
    );

    $user->tokens()->delete();
    $customerTokens[] = $user->createToken('auth:public | k6', ['surface:public'])->plainTextToken;
}

// Admin user is exempt from recommendation rate-limit, ideal for pure Cache HIT/MISS measurement
$admin = User::query()->where('email', 'admin@example.com')->firstOrFail();
$admin->tokens()->delete();
$adminPublicToken = $admin->createToken('auth:public | k6-admin', ['surface:public'])->plainTextToken;

$rateLimitUser = User::query()->firstOrCreate(
    ['email' => 'perf-ratelimit@example.com'],
    [
        'name' => 'Perf RateLimit Customer',
        'password' => 'password',
        'role' => 'customer',
        'is_active' => true,
    ],
);
UserPreference::query()->updateOrCreate(
    ['user_id' => $rateLimitUser->id],
    [
        'taste_tags' => ['đậm vị'],
        'sugar_level_default' => '70',
        'ice_level_default' => 'normal_ice',
        'avoid_allergens' => [],
        'profile_text' => 'Sở thích: đậm vị, cà phê',
        'profile_embedding' => deterministicNormalizedVector(2099),
    ],
);
$rateLimitUser->tokens()->delete();
$rateLimitToken = $rateLimitUser->createToken('auth:public | k6-rl', ['surface:public'])->plainTextToken;

$payload = [
    'drink_ids' => $drinks->pluck('id')->values()->all(),
    'customer_tokens' => $customerTokens,
    'admin_public_token' => $adminPublicToken,
    'rate_limit_token' => $rateLimitToken,
];

$outPath = '/results/fixtures.json';
if (! is_dir('/results')) {
    mkdir('/results', 0777, true);
}
file_put_contents($outPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

echo "Seeded {$drinks->count()} drinks + 30 perf users + admin/rate-limit tokens -> {$outPath}\n";
