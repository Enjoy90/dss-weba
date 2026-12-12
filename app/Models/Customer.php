<?php

namespace App\Models;

use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'name', 'contact', 'is_active'])]
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory;

    /**
     * The category names of PRD 7.10, from the most to the least important customer.
     *
     * @var array<int, string>
     */
    public const URGENCY_LABELS = [
        5 => '5 - Utama',
        4 => '4 - Tetap',
        3 => '3 - Reguler',
        2 => '2 - Sesekali',
        1 => '1 - Baru',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'urgency_level' => 'integer',
            'urgency_set_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /**
     * The person who set the manual category. The urgency_level column holds the override, empty means the
     * category is worked out from the order history.
     *
     * @return BelongsTo<User, $this>
     */
    public function urgencySetter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'urgency_set_by');
    }

    /**
     * @return HasMany<ProductionOrder, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(ProductionOrder::class);
    }
}
