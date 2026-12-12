<?php

namespace App\Services\Production;

use App\Enums\OrderStatus;
use App\Models\Material;
use App\Models\ProductionOrder;
use App\Models\ProductionOutput;
use App\Models\ProductionStage;
use App\Models\ProductMaterial;
use App\Models\ProductStageTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Works out criteria C3, C4, and C5 for orders from the data recorded in the app (PRD 7.8 and 7.9):
 *
 * - C4, the remaining hours of the slowest step: (quantity - done) x standard minutes / 60 / workers present.
 * - C5, the progress: the sum of done x standard minutes, over quantity x the sum of standard minutes.
 * - C3, the days until the materials are complete: 0 when the stock allocated to the order covers what it still needs,
 *   else the longest lead time among the short materials.
 *
 * Stock is shared out to the open orders one by one: Dikerjakan first, then the nearest deadline, then the oldest
 * order. The SAW rank is left out on purpose, otherwise C3 would depend on a rank that depends on C3.
 * An order outside that list, such as a paused one, is measured against what is left and takes nothing from it.
 */
final class ProductionFigures
{
    private const EPSILON = 0.00005;

    /**
     * @var array<int, OrderFigures>
     */
    private array $byOrder = [];

    /**
     * @var array<int, float> stock left after every open order has been served, keyed by material id
     */
    private array $leftover = [];

    /**
     * @var array<int, array<int, array{need: float, allocated: float, shortage: float}>> per material, per order id
     */
    private array $shares = [];

    /**
     * @var Collection<int, ProductionStage>
     */
    private Collection $stages;

    /**
     * @var Collection<int, Material>
     */
    private Collection $materials;

    private Workforce $workforce;

    /**
     * @var array<int, array<int, float>> standard minutes per product per stage
     */
    private array $times = [];

    /**
     * @var array<int, Collection<int, ProductMaterial>>
     */
    private array $lines = [];

    /**
     * @var array<int, array<int, int>> pairs done per order per stage
     */
    private array $done = [];

    /**
     * @var array<int, ?Carbon>
     */
    private array $lastOutput = [];

    private function __construct(private readonly Carbon $date, private readonly int $staleDays) {}

    /**
     * @param  Collection<int, ProductionOrder>|null  $orders  the open orders that share the stock, all open orders when null
     */
    public static function build(CarbonInterface $date, int $staleDays, ?Collection $orders = null): self
    {
        $figures = new self(Carbon::instance($date)->startOfDay(), $staleDays);

        $figures->stages = ProductionStage::query()->active()->ordered()->get()->keyBy('id');
        $figures->materials = Material::query()->get()->keyBy('id');
        $figures->workforce = Workforce::on($figures->date);

        $orders ??= ProductionOrder::query()->open()->get();
        $orders = $orders->filter(fn (ProductionOrder $order): bool => $order->status->isOpen())->values();

        $figures->load($orders);

        $stock = $figures->materials->map(fn (Material $material): float => (float) $material->stock_quantity)->all();

        foreach ($figures->allocationOrder($orders) as $order) {
            $figures->byOrder[$order->id] = $figures->evaluate($order, $stock, true);
        }

        $figures->leftover = $stock;

        return $figures;
    }

    public function forOrder(ProductionOrder $order): OrderFigures
    {
        if (isset($this->byOrder[$order->id])) {
            return $this->byOrder[$order->id];
        }

        $this->load(collect([$order]));

        $stock = $this->leftover;

        return $this->evaluate($order, $stock, false);
    }

    /**
     * What the open orders still need of one material, how much of it the stock covers, and what is short,
     * for the list of materials and its detail page.
     *
     * @return array{need: float, shortage: float, orders: array<int, array{order_id: int, need: float, allocated: float, shortage: float}>}
     */
    public function demandFor(Material $material): array
    {
        $orders = [];
        $need = 0.0;
        $shortage = 0.0;

        foreach ($this->shares[$material->id] ?? [] as $orderId => $share) {
            $orders[] = ['order_id' => $orderId] + $share;
            $need += $share['need'];
            $shortage += $share['shortage'];
        }

        return ['need' => round($need, MaterialStock::SCALE), 'shortage' => round($shortage, MaterialStock::SCALE), 'orders' => $orders];
    }

    /**
     * @param  Collection<int, ProductionOrder>  $orders
     * @return Collection<int, ProductionOrder>
     */
    private function allocationOrder(Collection $orders): Collection
    {
        return $orders->sortBy([
            fn (ProductionOrder $a, ProductionOrder $b): int => ($b->status === OrderStatus::InProgress ? 1 : 0) <=> ($a->status === OrderStatus::InProgress ? 1 : 0),
            fn (ProductionOrder $a, ProductionOrder $b): int => $a->deadline_date->getTimestamp() <=> $b->deadline_date->getTimestamp(),
            fn (ProductionOrder $a, ProductionOrder $b): int => $a->order_date->getTimestamp() <=> $b->order_date->getTimestamp(),
            fn (ProductionOrder $a, ProductionOrder $b): int => $a->id <=> $b->id,
        ])->values();
    }

    /**
     * @param  Collection<int, ProductionOrder>  $orders
     */
    private function load(Collection $orders): void
    {
        $orders = $orders->reject(fn (ProductionOrder $order): bool => isset($this->done[$order->id]) || array_key_exists($order->id, $this->lastOutput))->values();

        if ($orders->isEmpty()) {
            return;
        }

        $outputs = ProductionOutput::query()
            ->whereIn('production_order_id', $orders->pluck('id'))
            ->whereDate('output_date', '<=', $this->date->toDateString())
            ->selectRaw('production_order_id, production_stage_id, sum(quantity) as total, max(output_date) as last_date')
            ->groupBy('production_order_id', 'production_stage_id')
            ->get();

        foreach ($orders as $order) {
            $this->done[$order->id] = [];
            $this->lastOutput[$order->id] = null;
        }

        foreach ($outputs as $row) {
            $this->done[$row->production_order_id][$row->production_stage_id] = (int) $row->total;

            $last = Carbon::parse($row->last_date)->startOfDay();

            if ($this->lastOutput[$row->production_order_id] === null || $last->gt($this->lastOutput[$row->production_order_id])) {
                $this->lastOutput[$row->production_order_id] = $last;
            }
        }

        $productIds = $orders->pluck('product_id')->unique()->diff(array_keys($this->times))->values();

        if ($productIds->isNotEmpty()) {
            foreach ($productIds as $productId) {
                $this->times[$productId] = [];
                $this->lines[$productId] = collect();
            }

            foreach (ProductStageTime::query()->whereIn('product_id', $productIds)->get() as $time) {
                $this->times[$time->product_id][$time->production_stage_id] = (float) $time->minutes_per_unit;
            }

            foreach (ProductMaterial::query()->whereIn('product_id', $productIds)->get()->groupBy('product_id') as $productId => $group) {
                $this->lines[$productId] = $group->values();
            }
        }
    }

    /**
     * @param  array<int, float>  $stock  stock still free per material, reduced when $consume is true
     */
    private function evaluate(ProductionOrder $order, array &$stock, bool $consume): OrderFigures
    {
        $quantity = $order->quantity;
        $times = $this->times[$order->product_id] ?? [];
        $done = $this->done[$order->id] ?? [];
        $warnings = [];

        $hasTimes = $this->stages->isNotEmpty()
            && $this->stages->every(fn (ProductionStage $stage): bool => array_key_exists($stage->id, $times))
            && array_sum(array_intersect_key($times, $this->stages->all())) > 0;

        $stageRows = [];
        $hours = null;
        $progress = null;
        $attendanceStale = false;

        if ($hasTimes) {
            $weighted = 0.0;
            $totalMinutes = 0.0;
            $hours = 0.0;

            foreach ($this->stages as $stage) {
                $minutes = $times[$stage->id];

                if ($minutes <= 0) {
                    continue;
                }

                $finished = min($quantity, $done[$stage->id] ?? 0);
                $remaining = max(0, $quantity - $finished);
                $present = $this->workforce->present($stage->id);
                $used = $present > 0 ? $present : 1;
                $stageHours = round($remaining * $minutes / 60 / $used, 4);

                if ($present === 0 && $remaining > 0) {
                    $warnings[] = 'Tahap '.$stage->name.' masih punya sisa pekerjaan tetapi tidak ada pekerja hadir, dihitung dengan 1 pekerja.';
                }

                if ($remaining > 0 && $this->attendanceIsStale($stage->id)) {
                    $attendanceStale = true;
                    $warnings[] = 'Kehadiran tahap '.$stage->name.' terakhir dicatat '.$this->workforce->recordedOn($stage->id)?->format('d/m/Y').', perlu diperbarui.';
                }

                $stageRows[] = [
                    'stage_id' => $stage->id,
                    'name' => $stage->name,
                    'minutes' => $minutes,
                    'workers' => $present,
                    'worker_source' => $this->workforce->source($stage->id),
                    'done' => $finished,
                    'remaining' => $remaining,
                    'hours' => $stageHours,
                ];

                $hours = max($hours, $stageHours);
                $weighted += $finished * $minutes;
                $totalMinutes += $minutes;
            }

            $progress = round($weighted / ($quantity * $totalMinutes) * 100, 4);
        } else {
            $warnings[] = 'Produk belum punya waktu baku di semua tahap aktif.';
        }

        $outputStale = $this->outputIsStale($order);

        if ($outputStale) {
            $warnings[] = 'Hasil produksi order ini terakhir dicatat '.($this->lastOutput[$order->id]?->format('d/m/Y') ?? 'belum pernah').', perlu diperbarui.';
        }

        [$days, $materialRows, $hasList] = $this->materialPart($order, $stock, $consume, $warnings);

        return new OrderFigures(
            $hours,
            $progress,
            $days,
            $stageRows,
            $materialRows,
            $hasTimes,
            $hasList,
            $outputStale,
            $attendanceStale,
            $this->lastOutput[$order->id] ?? null,
            $warnings,
        );
    }

    /**
     * @param  array<int, float>  $stock
     * @param  array<int, string>  $warnings
     * @return array{0: ?float, 1: array<int, array<string, mixed>>, 2: bool}
     */
    private function materialPart(ProductionOrder $order, array &$stock, bool $consume, array &$warnings): array
    {
        $lines = $this->lines[$order->product_id] ?? collect();

        if ($lines->isEmpty()) {
            $warnings[] = 'bahan: Produk belum punya daftar bahan.';

            return [null, [], false];
        }

        $done = $this->done[$order->id] ?? [];
        $needs = [];

        foreach ($lines as $line) {
            $remaining = max(0, $order->quantity - ($done[$line->production_stage_id] ?? 0));
            $needs[$line->material_id] = ($needs[$line->material_id] ?? 0.0) + $remaining * (float) $line->quantity_per_unit;
        }

        $rows = [];
        $days = 0;

        foreach ($needs as $materialId => $need) {
            $need = round($need, MaterialStock::SCALE);
            $material = $this->materials[$materialId] ?? null;

            if ($material === null || $need <= 0) {
                continue;
            }

            $free = $stock[$materialId] ?? 0.0;
            $allocated = round(min($free, $need), MaterialStock::SCALE);
            $shortage = round($need - $allocated, MaterialStock::SCALE);

            if ($shortage < self::EPSILON) {
                $shortage = 0.0;
            }

            if ($consume) {
                $stock[$materialId] = round($free - $allocated, MaterialStock::SCALE);
                $this->shares[$materialId][$order->id] = ['need' => $need, 'allocated' => $allocated, 'shortage' => $shortage];
            }

            if ($shortage > 0) {
                $days = max($days, (int) $material->lead_time_days);
            }

            $rows[] = [
                'material_id' => $materialId,
                'code' => $material->code,
                'name' => $material->name,
                'unit' => $material->unit,
                'lead_time_days' => (int) $material->lead_time_days,
                'need' => $need,
                'allocated' => $allocated,
                'shortage' => $shortage,
            ];
        }

        return [(float) $days, $rows, true];
    }

    /**
     * An order being worked on whose output was not recorded for longer than the allowed days. An order still in the
     * queue is not expected to have output, so it is never stale.
     */
    private function outputIsStale(ProductionOrder $order): bool
    {
        if ($order->status !== OrderStatus::InProgress) {
            return false;
        }

        $reference = $this->lastOutput[$order->id] ?? $order->locked_at?->copy()->startOfDay() ?? $order->order_date->copy()->startOfDay();

        return $reference->diffInDays($this->date) > $this->staleDays;
    }

    private function attendanceIsStale(int $stageId): bool
    {
        if ($this->workforce->source($stageId) !== Workforce::CARRIED) {
            return false;
        }

        return $this->workforce->recordedOn($stageId)->diffInDays($this->date) > $this->staleDays;
    }
}
