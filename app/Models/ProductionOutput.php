<?php

namespace App\Models;

use Database\Factories\ProductionOutputFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pairs finished at one step of one order on one day (PRD F21). Written only through OutputRecorder, which
 * keeps the order status, the finished quantity, and the stock of materials in line.
 */
#[Fillable(['production_order_id', 'production_stage_id', 'output_date', 'quantity', 'notes', 'recorded_by'])]
class ProductionOutput extends Model
{
    /** @use HasFactory<ProductionOutputFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'output_date' => 'date',
            'quantity' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ProductionOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    /**
     * @return BelongsTo<ProductionStage, $this>
     */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(ProductionStage::class, 'production_stage_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * @return HasMany<MaterialMovement, $this>
     */
    public function movements(): HasMany
    {
        return $this->hasMany(MaterialMovement::class);
    }
}
