<?php

namespace App\Models;

use App\Enums\DrinkSize;
use App\Enums\IceLevel;
use App\Enums\SugarLevel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'order_id',
    'drink_id',
    'quantity',
    'size',
    'size_surcharge',
    'serving_temperature',
    'sugar_level',
    'ice_level',
    'toppings_snapshot',
    'note',
    'unit_price',
    'subtotal',
])]
class OrderItem extends Model
{
    /**
     * @var array<string, int|string>
     */
    protected $attributes = [
        'size' => 'M',
        'size_surcharge' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'size' => DrinkSize::class,
            'size_surcharge' => 'decimal:2',
            'sugar_level' => SugarLevel::class,
            'ice_level' => IceLevel::class,
            'toppings_snapshot' => 'array',
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function drink(): BelongsTo
    {
        return $this->belongsTo(Drink::class);
    }
}
