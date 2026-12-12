<?php

namespace App\Models;

use Database\Factories\StageAttendanceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How many workers were present at one step on one day. Written only through AttendanceRecorder.
 */
#[Fillable(['production_stage_id', 'work_date', 'workers_present', 'recorded_by'])]
class StageAttendance extends Model
{
    /** @use HasFactory<StageAttendanceFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'workers_present' => 'integer',
        ];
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
}
