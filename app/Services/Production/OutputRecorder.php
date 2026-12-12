<?php

namespace App\Services\Production;

use App\Enums\MovementType;
use App\Enums\OrderStatus;
use App\Models\ActivityLog;
use App\Models\Material;
use App\Models\ProductionOrder;
use App\Models\ProductionOutput;
use App\Models\ProductionStage;
use App\Models\ProductStageTime;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Records, corrects, and removes the pairs finished at each step of an order (PRD F21). It keeps three things in
 * line inside one transaction: the cumulative per step stays in order (a step cannot be ahead of the step before
 * it, nor above the order quantity), the stock of the materials of that step goes down or comes back, and the
 * order moves to Dikerjakan on its first record and to Selesai when the last step reaches the quantity.
 */
class OutputRecorder
{
    public function record(ProductionOrder $order, ProductionStage $stage, CarbonInterface $date, int $quantity, ?string $notes, User $by): ProductionOutput
    {
        Gate::forUser($by)->authorize('create', ProductionOutput::class);

        $day = Carbon::instance($date)->startOfDay();
        $notes = $this->cleanNotes($notes);

        return DB::transaction(function () use ($order, $stage, $day, $quantity, $notes, $by): ProductionOutput {
            $order = $this->lockedOrder($order);
            $this->assertEditable($order);

            $route = $this->route($order);

            if (! $route->has($stage->id)) {
                throw ValidationException::withMessages(['stage' => $stage->is_active
                    ? 'Produk '.$order->product->name.' tidak melalui tahap '.$stage->name.'.'
                    : 'Tahap '.$stage->name.' tidak aktif.']);
            }

            if ($quantity < 1) {
                throw ValidationException::withMessages(['quantity' => 'Jumlah hasil harus bilangan bulat lebih dari 0.']);
            }

            if ($day->gt(today())) {
                throw ValidationException::withMessages(['date' => 'Tanggal hasil tidak boleh melewati hari ini.']);
            }

            if ($day->lt($order->order_date->copy()->startOfDay())) {
                throw ValidationException::withMessages(['date' => 'Tanggal hasil tidak boleh sebelum order masuk ('.$order->order_date->format('d/m/Y').').']);
            }

            if ($order->outputs()->where('production_stage_id', $stage->id)->whereDate('output_date', $day->toDateString())->exists()) {
                throw ValidationException::withMessages(['date' => 'Hasil '.$stage->name.' pada tanggal ini sudah dicatat. Ubah catatan yang ada, jangan mencatat dua kali.']);
            }

            $before = $this->cumulative($order);
            $after = $before;
            $after[$stage->id] = ($before[$stage->id] ?? 0) + $quantity;

            $this->assertChain($order, $route, $before, $after, $stage);

            $output = $order->outputs()->create([
                'production_stage_id' => $stage->id,
                'output_date' => $day,
                'quantity' => $quantity,
                'notes' => $notes,
                'recorded_by' => $by->id,
            ]);

            $this->useMaterials($order, $stage, $output, $quantity, $day, $by);
            $this->syncOrder($order, $route, $after);

            ActivityLog::record('output.recorded', $order, null, [
                'stage' => $stage->code, 'date' => $day->toDateString(), 'quantity' => $quantity, 'cumulative' => $after[$stage->id], 'notes' => $notes,
            ], $by);

            return $output;
        });
    }

    public function update(ProductionOutput $output, int $quantity, ?string $notes, User $by): ProductionOutput
    {
        Gate::forUser($by)->authorize('update', $output);

        $notes = $this->cleanNotes($notes);

        return DB::transaction(function () use ($output, $quantity, $notes, $by): ProductionOutput {
            $order = $this->lockedOrder($output->order);
            $output = $output->fresh() ?? $output;
            $stage = $output->stage;

            $this->assertEditable($order);

            $route = $this->route($order);

            if (! $route->has($stage->id)) {
                throw ValidationException::withMessages(['stage' => 'Tahap '.$stage->name.' tidak aktif atau tidak dilalui produk ini lagi, catatannya tidak bisa diubah.']);
            }

            if ($quantity < 1) {
                throw ValidationException::withMessages(['quantity' => 'Jumlah hasil harus bilangan bulat lebih dari 0.']);
            }

            if ($quantity === $output->quantity && $notes === $output->notes) {
                return $output;
            }

            $before = $this->cumulative($order);
            $after = $before;
            $after[$stage->id] = $before[$stage->id] - $output->quantity + $quantity;

            $this->assertChain($order, $route, $before, $after, $stage);

            $oldQuantity = $output->quantity;
            $oldNotes = $output->notes;

            $output->forceFill(['quantity' => $quantity, 'notes' => $notes])->save();

            $this->useMaterials($order, $stage, $output, $quantity, $output->output_date, $by);
            $this->syncOrder($order, $route, $after);

            ActivityLog::record('output.updated', $order, ['stage' => $stage->code, 'date' => $output->output_date->toDateString(), 'quantity' => $oldQuantity, 'notes' => $oldNotes], [
                'stage' => $stage->code, 'date' => $output->output_date->toDateString(), 'quantity' => $quantity, 'cumulative' => $after[$stage->id], 'notes' => $notes,
            ], $by);

            return $output;
        });
    }

    public function delete(ProductionOutput $output, User $by): void
    {
        Gate::forUser($by)->authorize('delete', $output);

        DB::transaction(function () use ($output, $by): void {
            $order = $this->lockedOrder($output->order);
            $output = $output->fresh() ?? $output;
            $stage = $output->stage;

            $this->assertEditable($order);

            $route = $this->route($order);
            $before = $this->cumulative($order);
            $after = $before;
            $after[$stage->id] = $before[$stage->id] - $output->quantity;

            $this->assertChain($order, $route, $before, $after, $stage);

            $this->useMaterials($order, $stage, $output, 0, $output->output_date, $by, 'Pembatalan hasil');

            $old = ['stage' => $stage->code, 'date' => $output->output_date->toDateString(), 'quantity' => $output->quantity, 'notes' => $output->notes];

            $output->delete();

            $this->syncOrder($order, $route, $after);

            ActivityLog::record('output.deleted', $order, $old, ['cumulative' => $after[$stage->id]], $by);
        });
    }

    /**
     * Pairs finished per step so far, keyed by stage id.
     *
     * @return array<int, int>
     */
    public function cumulative(ProductionOrder $order): array
    {
        return $order->outputs()
            ->selectRaw('production_stage_id, sum(quantity) as total')
            ->groupBy('production_stage_id')
            ->pluck('total', 'production_stage_id')
            ->map(fn (mixed $total): int => (int) $total)
            ->all();
    }

    /**
     * The steps the product passes, in order. A step with a standard time of zero is skipped. A product with no
     * standard time at all passes every active step, so output can still be recorded while the times are missing.
     *
     * @return Collection<int, ProductionStage> keyed by stage id
     */
    public function route(ProductionOrder $order): Collection
    {
        $stages = ProductionStage::query()->active()->ordered()->get();
        $times = ProductStageTime::query()->where('product_id', $order->product_id)->pluck('minutes_per_unit', 'production_stage_id');

        if ($times->isNotEmpty() && $times->sum() > 0) {
            $stages = $stages->filter(fn (ProductionStage $stage): bool => (float) ($times[$stage->id] ?? 0) > 0);
        }

        return $stages->keyBy('id');
    }

    private function lockedOrder(ProductionOrder $order): ProductionOrder
    {
        return ProductionOrder::query()->with('product')->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    private function assertEditable(ProductionOrder $order): void
    {
        if (! $order->status->isOpen()) {
            throw ValidationException::withMessages(['order' => match ($order->status) {
                OrderStatus::Paused => 'Order '.$order->number.' sedang ditunda. Lanjutkan order lebih dulu sebelum mencatat hasil.',
                OrderStatus::Done => 'Order '.$order->number.' sudah selesai, hasilnya tidak bisa diubah.',
                default => 'Order '.$order->number.' sudah dibatalkan, hasilnya tidak bisa diubah.',
            }]);
        }
    }

    /**
     * @param  Collection<int, ProductionStage>  $route
     * @param  array<int, int>  $before
     * @param  array<int, int>  $after
     */
    private function assertChain(ProductionOrder $order, Collection $route, array $before, array $after, ProductionStage $changed): void
    {
        $previous = null;

        foreach ($route as $stage) {
            $count = $after[$stage->id] ?? 0;

            if ($count > $order->quantity) {
                $room = max(0, $order->quantity - ($before[$stage->id] ?? 0));

                throw ValidationException::withMessages(['quantity' => 'Hasil '.$stage->name.' akan menjadi '.$count.' pasang, melebihi jumlah order '.$order->quantity.' pasang. Paling banyak yang bisa dicatat sekarang: '.$room.' pasang.']);
            }

            if ($previous !== null) {
                $ahead = $after[$previous->id] ?? 0;

                if ($count > $ahead) {
                    $room = max(0, $ahead - ($before[$stage->id] ?? 0));

                    throw ValidationException::withMessages(['quantity' => $stage->id === $changed->id
                        ? $stage->name.' tidak boleh melebihi '.$previous->name.'. '.$previous->name.' baru '.$ahead.' pasang, sedangkan '.$stage->name.' akan menjadi '.$count.' pasang. Paling banyak yang bisa dicatat sekarang: '.$room.' pasang.'
                        : $changed->name.' tidak bisa dikurangi menjadi '.$ahead.' pasang karena '.$stage->name.' sudah '.$count.' pasang.']);
                }
            }

            $previous = $stage;
        }
    }

    /**
     * Brings the stock in line with the output: what the step used for this quantity against what was already taken
     * for this record. A first record takes the full amount, a correction takes or returns the difference, and a
     * removal (quantity 0) returns everything.
     */
    private function useMaterials(ProductionOrder $order, ProductionStage $stage, ProductionOutput $output, int $quantity, CarbonInterface $date, User $by, ?string $label = null): void
    {
        $perUnit = $order->product->materialLines()
            ->where('production_stage_id', $stage->id)
            ->pluck('quantity_per_unit', 'material_id')
            ->map(fn (mixed $value): float => (float) $value);

        $taken = $output->movements()
            ->selectRaw('material_id, sum(quantity) as total')
            ->groupBy('material_id')
            ->pluck('total', 'material_id')
            ->map(fn (mixed $total): float => -(float) $total);

        $isFirst = $taken->isEmpty() && $label === null && $output->wasRecentlyCreated;
        $reason = ($label ?? ($isFirst ? 'Pemakaian' : 'Koreksi hasil')).' '.$order->number.', tahap '.$stage->name.', '.($label === null ? $quantity : $output->quantity).' pasang';

        $stock = app(MaterialStock::class);

        foreach ($perUnit->keys()->merge($taken->keys())->unique() as $materialId) {
            $needed = round($quantity * ($perUnit[$materialId] ?? 0.0), MaterialStock::SCALE);
            $delta = round($needed - ($taken[$materialId] ?? 0.0), MaterialStock::SCALE);

            if ($delta === 0.0) {
                continue;
            }

            $stock->move(Material::query()->findOrFail($materialId), MovementType::Usage, -$delta, $date, $output, $reason, $by);
        }
    }

    /**
     * @param  Collection<int, ProductionStage>  $route
     * @param  array<int, int>  $cumulative
     */
    private function syncOrder(ProductionOrder $order, Collection $route, array $cumulative): void
    {
        $last = $route->last();
        $completed = $last === null ? 0 : ($cumulative[$last->id] ?? 0);
        $hasOutput = array_sum($cumulative) > 0;

        $order->completed_quantity = $completed;

        if ($order->status === OrderStatus::Queued && $hasOutput) {
            $order->status = OrderStatus::InProgress;
        }

        if ($last !== null && $completed >= $order->quantity) {
            $order->status = OrderStatus::Done;
        }

        $order->save();
    }

    private function cleanNotes(?string $notes): ?string
    {
        $notes = trim((string) $notes);

        if (mb_strlen($notes) > 255) {
            throw ValidationException::withMessages(['notes' => 'Keterangan paling banyak 255 huruf.']);
        }

        return $notes === '' ? null : $notes;
    }
}
