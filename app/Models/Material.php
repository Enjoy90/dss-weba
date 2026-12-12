<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Database\Factories\MaterialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A raw material with its stock and the days it takes to get more (PRD 7.9). The stock is the sum of all
 * movements and is only changed through MaterialStock, never by editing the column.
 */
#[Fillable(['code', 'name', 'unit', 'lead_time_days', 'minimum_stock', 'is_active'])]
class Material extends Model
{
    /** @use HasFactory<MaterialFactory> */
    use HasFactory, LogsActivity {
        LogsActivity::loggableAttributes as private baseLoggableAttributes;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lead_time_days' => 'integer',
            'minimum_stock' => 'decimal:4',
            'stock_quantity' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    protected function activityPrefix(): string
    {
        return 'material';
    }

    /**
     * @return HasMany<MaterialMovement, $this>
     */
    public function movements(): HasMany
    {
        return $this->hasMany(MaterialMovement::class);
    }

    /**
     * @return HasMany<ProductMaterial, $this>
     */
    public function productLines(): HasMany
    {
        return $this->hasMany(ProductMaterial::class);
    }

    /**
     * @param  Builder<Material>  $query
     * @return Builder<Material>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isBelowMinimum(): bool
    {
        return (float) $this->stock_quantity < (float) $this->minimum_stock;
    }

    protected function loggableAttributes(array $attributes): array
    {
        return array_diff_key($this->baseLoggableAttributes($attributes), ['stock_quantity' => true]);
    }
}
