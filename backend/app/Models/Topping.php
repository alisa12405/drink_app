<?php

namespace App\Models;

use Database\Factories\ToppingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'name',
    'price',
    'allergens',
    'is_available',
])]
class Topping extends Model
{
    /** @use HasFactory<ToppingFactory> */
    use HasFactory, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'allergens' => 'array',
            'is_available' => 'boolean',
        ];
    }

    /**
     * @param  Builder<Topping>  $query
     * @return Builder<Topping>
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('is_available', true);
    }
}
