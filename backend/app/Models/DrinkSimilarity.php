<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'drink_id',
    'similar_drink_id',
    'score',
    'co_order_count',
    'computed_at',
])]
class DrinkSimilarity extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'score' => 'float',
            'co_order_count' => 'integer',
            'computed_at' => 'datetime',
        ];
    }

    public function drink(): BelongsTo
    {
        return $this->belongsTo(Drink::class, 'drink_id');
    }

    public function similarDrink(): BelongsTo
    {
        return $this->belongsTo(Drink::class, 'similar_drink_id');
    }
}
