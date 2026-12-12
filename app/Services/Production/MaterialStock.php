<?php

namespace App\Services\Production;

use App\Enums\MovementType;
use App\Models\ActivityLog;
use App\Models\Material;
use App\Models\MaterialMovement;
use App\Models\ProductionOutput;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The only place that changes the stock of a material (PRD F20). Every change is a movement, the stock column is
 * the sum of the movements, and a stock below zero is refused so the numbers always match what is on the shelf.
 */
class MaterialStock
{
    public const SCALE = 4;

    public function receive(Material $material, float $quantity, CarbonInterface $date, ?string $reason, User $by): MaterialMovement
    {
        Gate::forUser($by)->authorize('adjustStock', $material);

        $this->assertNotFuture($date);

        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Jumlah penerimaan harus lebih dari 0.']);
        }

        if (! $material->is_active) {
            throw ValidationException::withMessages(['material' => 'Bahan nonaktif tidak bisa menerima stok baru.']);
        }

        $reason = $this->cleanReason($reason, false);

        return DB::transaction(function () use ($material, $quantity, $date, $reason, $by): MaterialMovement {
            $movement = $this->move($material, MovementType::Receipt, $quantity, $date, null, $reason, $by);

            ActivityLog::record('material.received', $material, null, ['quantity' => round($quantity, self::SCALE), 'reason' => $reason, 'stock' => (float) $movement->material->stock_quantity], $by);

            return $movement;
        });
    }

    /**
     * Stock taking: sets the stock to the counted quantity. The reason is required.
     */
    public function adjustTo(Material $material, float $newQuantity, CarbonInterface $date, ?string $reason, User $by): MaterialMovement
    {
        Gate::forUser($by)->authorize('adjustStock', $material);

        $this->assertNotFuture($date);

        if ($newQuantity < 0) {
            throw ValidationException::withMessages(['quantity' => 'Stok hasil hitung tidak boleh negatif.']);
        }

        $reason = $this->cleanReason($reason, true);

        return DB::transaction(function () use ($material, $newQuantity, $date, $reason, $by): MaterialMovement {
            $current = (float) Material::query()->whereKey($material->id)->lockForUpdate()->value('stock_quantity');
            $difference = round($newQuantity - $current, self::SCALE);

            if ($difference === 0.0) {
                throw ValidationException::withMessages(['quantity' => 'Stok hasil hitung sama dengan stok di sistem, tidak ada yang perlu disesuaikan.']);
            }

            $movement = $this->move($material, MovementType::Adjustment, $difference, $date, null, $reason, $by);

            ActivityLog::record('material.adjusted', $material, ['stock' => $current], ['stock' => round($newQuantity, self::SCALE), 'reason' => $reason], $by);

            return $movement;
        });
    }

    /**
     * Adds a movement and moves the stock with it. Must run inside a transaction. A negative quantity that would
     * take the stock below zero is refused with a message that names the material and the shortage.
     */
    public function move(Material $material, MovementType $type, float $quantity, CarbonInterface $date, ?ProductionOutput $output, ?string $reason, User $by): MaterialMovement
    {
        $locked = Material::query()->whereKey($material->id)->lockForUpdate()->firstOrFail();
        $quantity = round($quantity, self::SCALE);
        $after = round((float) $locked->stock_quantity + $quantity, self::SCALE);

        if ($after < 0) {
            $shortage = round(-$after, self::SCALE);

            throw ValidationException::withMessages(['stock' => 'Stok '.$locked->name.' tidak cukup: dibutuhkan '.self::format(-$quantity).' '.$locked->unit.', tersedia '.self::format((float) $locked->stock_quantity).' '.$locked->unit.', kurang '.self::format($shortage).' '.$locked->unit.'.']);
        }

        $movement = MaterialMovement::query()->create([
            'material_id' => $locked->id,
            'type' => $type,
            'quantity' => $quantity,
            'movement_date' => Carbon::instance($date)->startOfDay(),
            'production_output_id' => $output?->id,
            'reason' => $reason,
            'recorded_by' => $by->id,
        ]);

        $locked->forceFill(['stock_quantity' => $after])->saveQuietly();
        $material->setRawAttributes($locked->getAttributes(), true);
        $movement->setRelation('material', $material);

        return $movement;
    }

    /**
     * A quantity for a message, without trailing zeros: 25, 0,35, 1.250.
     */
    public static function format(float $value): string
    {
        $text = number_format($value, self::SCALE, ',', '.');

        return str_contains($text, ',') ? rtrim(rtrim($text, '0'), ',') : $text;
    }

    private function assertNotFuture(CarbonInterface $date): void
    {
        if (Carbon::instance($date)->startOfDay()->gt(today())) {
            throw ValidationException::withMessages(['date' => 'Tanggal tidak boleh melewati hari ini.']);
        }
    }

    private function cleanReason(?string $reason, bool $required): ?string
    {
        $reason = trim((string) $reason);

        if ($reason === '') {
            if ($required) {
                throw ValidationException::withMessages(['reason' => 'Alasan penyesuaian wajib diisi.']);
            }

            return null;
        }

        if (mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Alasan paling banyak 255 huruf.']);
        }

        return $reason;
    }
}
