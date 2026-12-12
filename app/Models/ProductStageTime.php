<?php

namespace App\Models;

use Database\Factories\ProductStageTimeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The standard time of a product at one step: minutes of work by one person for one pair (PRD 7.8).
 * Zero means the product does not pass through that step.
 */
#[Fillable(['product_id', 'production_stage_id', 'minutes_per_unit'])]
class ProductStageTime extends Model
{
    /** @use HasFactory<ProductStageTimeFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'minutes_per_unit' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ProductionStage, $this>
     */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(ProductionStage::class, 'production_stage_id');
    }
}
