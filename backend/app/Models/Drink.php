<?php

namespace App\Models;

use App\Enums\DrinkSize;
use App\Enums\TemperatureType;
use Database\Factories\DrinkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'name',
    'description',
    'ingredients',
    'category',
    'price',
    'size_options',
    'calories',
    'temperature_type',
    'tags',
    'allergens',
    'image_url',
    'image_path',
    'is_available',
    'description_embedding',
])]
#[Hidden(['description_embedding'])]
class Drink extends Model
{
    /** @use HasFactory<DrinkFactory> */
    use HasFactory, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'size_options' => 'array',
            'calories' => 'integer',
            'temperature_type' => TemperatureType::class,
            'tags' => 'array',
            'allergens' => 'array',
            'is_available' => 'boolean',
            'description_embedding' => 'array',
        ];
    }

    /**
     * Trả bảng phụ thu theo size (giữ đúng thứ tự S -> M -> L), fallback về config/menu.php.
     *
     * @return array<string, float>
     */
    public function effectiveSizeOptions(): array
    {
        $configured = is_array($this->size_options) && $this->size_options !== []
            ? $this->size_options
            : config('menu.default_size_options', ['S' => 0, 'M' => 5000, 'L' => 10000]);

        $resolved = [];
        foreach (DrinkSize::cases() as $size) {
            if (array_key_exists($size->value, $configured) && is_numeric($configured[$size->value])) {
                $resolved[$size->value] = max(0, (float) $configured[$size->value]);
            }
        }

        return $resolved !== [] ? $resolved : ['S' => 0.0, 'M' => 5000.0, 'L' => 10000.0];
    }

    public function defaultSize(): DrinkSize
    {
        $options = $this->effectiveSizeOptions();
        $defaultCode = (string) config('menu.default_size', DrinkSize::S->value);

        if (array_key_exists($defaultCode, $options)) {
            return DrinkSize::from($defaultCode);
        }

        return DrinkSize::from((string) array_key_first($options));
    }

    /**
     * @param  Builder<Drink>  $query
     * @return Builder<Drink>
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('is_available', true);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(Rating::class);
    }
}
