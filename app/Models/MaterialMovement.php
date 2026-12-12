<?php

namespace App\Models;

use App\Enums\MovementType;
use Database\Factories\MaterialMovementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of a material's stock. Positive quantities come in, negative ones go out. A movement is never
 * deleted or edited, a mistake is put right with a new movement (PRD F20).
 */
#[Fillable(['material_id', 'type', 'quantity', 'movement_date', 'production_output_id', 'reason', 'recorded_by'])]
class MaterialMovement extends Model
{
    /** @use HasFactory<MaterialMovementFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => MovementType::class,
            'quantity' => 'decimal:4',
            'movement_date' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * @return BelongsTo<ProductionOutput, $this>
     */
    public function output(): BelongsTo
    {
        return $this->belongsTo(ProductionOutput::class, 'production_output_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
