<?php

use App\Services\DrinkAllergyFilterService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('drinks', function (Blueprint $table) {
            $table->json('allergens')->nullable()->after('tags');
        });

        $classifier = app(DrinkAllergyFilterService::class);

        DB::table('drinks')
            ->select(['id', 'name', 'ingredients', 'tags', 'category', 'allergens'])
            ->orderBy('id')
            ->chunkById(100, function ($rows) use ($classifier): void {
                foreach ($rows as $row) {
                    if ($row->allergens !== null) {
                        continue;
                    }

                    $tags = is_string($row->tags) ? json_decode($row->tags, true) : [];
                    $allergens = $classifier->inferAllergens(
                        (string) $row->name,
                        $row->ingredients !== null ? (string) $row->ingredients : null,
                        is_array($tags) ? $tags : [],
                        $row->category !== null ? (string) $row->category : null,
                    );

                    DB::table('drinks')
                        ->where('id', $row->id)
                        ->update([
                            'allergens' => json_encode($allergens, JSON_UNESCAPED_UNICODE),
                        ]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('drinks', function (Blueprint $table) {
            $table->dropColumn('allergens');
        });
    }
};
