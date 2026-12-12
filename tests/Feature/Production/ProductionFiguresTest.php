<?php

require_once __DIR__.'/ProductionWorld.php';

use App\Enums\AssessmentSource;
use App\Enums\Completeness;
use App\Enums\OrderStatus;
use App\Models\Criterion;
use App\Models\Customer;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOutput;
use App\Models\ProductMaterial;
use App\Models\ProductStageTime;
use App\Models\StageAttendance;
use App\Models\User;
use App\Services\AssessmentResolver;
use App\Services\Production\MaterialStock;
use App\Services\Production\ProductionFigures;
use App\Services\ResolvedValue;
use Database\Seeders\CriteriaSeeder;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    $this->seed(CriteriaSeeder::class);
    $this->world = buildProductionWorld();
    $this->stages = $this->world['stages'];
    $this->materials = $this->world['materials'];
    $this->product = $this->world['product'];
    $this->monday = Carbon::parse('2026-12-07');
    $this->criteria = Criterion::query()->active()->with('scales')->ordered()->get();
});

/**
 * The three orders of PRD 11.8: A is being worked on with output at every step, B and C are waiting.
 * A 1.200 pairs due 9 Dec, B 900 pairs due 11 Dec, C 1.500 pairs due 9 Dec.
 *
 * @return array{A: ProductionOrder, B: ProductionOrder, C: ProductionOrder}
 */
function prdOrders(): array
{
    $test = test();

    $make = fn (int $quantity, OrderStatus $status, string $deadline): ProductionOrder => ProductionOrder::factory()->create([
        'customer_id' => Customer::factory(), 'product_id' => $test->product->id, 'quantity' => $quantity, 'status' => $status,
        'order_date' => '2026-12-01', 'deadline_date' => $deadline,
    ]);

    $a = $make(1200, OrderStatus::InProgress, '2026-12-09');
    $b = $make(900, OrderStatus::Queued, '2026-12-11');
    $c = $make(1500, OrderStatus::Queued, '2026-12-09');

    foreach (['STI' => 1200, 'STR' => 1000, 'ASM' => 720, 'INJ' => 720, 'FIN' => 600] as $code => $done) {
        ProductionOutput::factory()->create(['production_order_id' => $a->id, 'production_stage_id' => $test->stages[$code]->id, 'output_date' => '2026-12-06', 'quantity' => $done]);
    }

    return ['A' => $a, 'B' => $b, 'C' => $c];
}

/**
 * @return array<string, ResolvedValue> keyed by criterion code
 */
function valuesOf(ProductionOrder $order): array
{
    $test = test();
    $values = AssessmentResolver::make($test->monday)->resolveAll($order->load(['customer', 'assessments']), $test->criteria);

    return $test->criteria->mapWithKeys(fn (Criterion $criterion): array => [$criterion->code => $values[$criterion->id]])->all();
}

describe('PRD 11.8 example', function (): void {
    it('works out C5 progress from the output of every step', function (): void {
        $orders = prdOrders();

        $a = valuesOf($orders['A'])['C5'];

        expect(round($a->raw, 2))->toBe(77.11)
            ->and($a->score)->toBe(4)
            ->and($a->source)->toBe(AssessmentSource::Automatic)
            ->and(valuesOf($orders['B'])['C5']->raw)->toBe(0.0)
            ->and(valuesOf($orders['B'])['C5']->score)->toBe(1)
            ->and(valuesOf($orders['C'])['C5']->score)->toBe(1);
    });

    it('works out C4 remaining hours from the slowest step', function (): void {
        $orders = prdOrders();

        $a = valuesOf($orders['A'])['C4'];
        $b = valuesOf($orders['B'])['C4'];
        $c = valuesOf($orders['C'])['C4'];

        expect(round($a->raw, 2))->toBe(10.0)->and($a->score)->toBe(4)
            ->and(round($b->raw, 2))->toBe(15.0)->and($b->score)->toBe(4)
            ->and(round($c->raw, 2))->toBe(25.0)->and($c->score)->toBe(3);

        $rows = collect($b->detail['rows'])->keyBy('name');

        expect($rows['Stitching']['hours'])->toBe(10.0)
            ->and($rows['Strobel']['hours'])->toBe(15.0)
            ->and($rows['Inject']['hours'])->toBe(12.5)
            ->and($rows['Finishing']['remaining'])->toBe(900)
            ->and($rows['Stitching']['workers'])->toBe(30);
    });

    it('changes the ranking inputs when only 10 stitchers are present, and not for the order past Stitching', function (): void {
        $orders = prdOrders();

        StageAttendance::factory()->create(['production_stage_id' => $this->stages['STI']->id, 'work_date' => '2026-12-07', 'workers_present' => 10]);

        $a = valuesOf($orders['A'])['C4'];
        $b = valuesOf($orders['B'])['C4'];
        $c = valuesOf($orders['C'])['C4'];

        expect(round($a->raw, 2))->toBe(10.0)->and($a->score)->toBe(4)
            ->and(round($b->raw, 2))->toBe(30.0)->and($b->score)->toBe(3)
            ->and(round($c->raw, 2))->toBe(50.0)->and($c->score)->toBe(2);
    });

    it('shares the stock in order and works out C3 days until the materials are complete', function (): void {
        $orders = prdOrders();

        $a = valuesOf($orders['A'])['C3'];
        $b = valuesOf($orders['B'])['C3'];
        $c = valuesOf($orders['C'])['C3'];

        expect($a->raw)->toBe(0.0)->and($a->score)->toBe(5)
            ->and($c->raw)->toBe(10.0)->and($c->score)->toBe(2)
            ->and($b->raw)->toBe(14.0)->and($b->score)->toBe(2);

        $rows = collect($c->detail['rows'])->keyBy('code');

        expect($rows['KULIT']['need'])->toBe(375.0)->and($rows['KULIT']['shortage'])->toBe(0.0)
            ->and($rows['INSOLE']['allocated'])->toBe(800.0)->and($rows['INSOLE']['shortage'])->toBe(700.0)
            ->and($rows['PU']['allocated'])->toBe(132.0)->and($rows['PU']['shortage'])->toBe(393.0);

        $rows = collect($b->detail['rows'])->keyBy('code');

        expect($rows['KULIT']['allocated'])->toBe(25.0)->and($rows['KULIT']['shortage'])->toBe(200.0)
            ->and($rows['BENANG']['need'])->toBe(9.0)->and($rows['BENANG']['shortage'])->toBe(0.0)
            ->and($rows['INSOLE']['shortage'])->toBe(900.0);

        $needA = collect($valuesA = valuesOf($orders['A'])['C3']->detail['rows'])->keyBy('code');

        expect($needA['INSOLE']['need'])->toBe(200.0)->and($needA['PU']['need'])->toBe(168.0)->and($needA->has('KULIT'))->toBeFalse();
    });

    it('lowers C3 of order B to 10 days once 200 meters of leather arrive', function (): void {
        $orders = prdOrders();

        app(MaterialStock::class)->receive($this->materials['KULIT'], 200, today(), 'Penerimaan susulan', User::factory()->manager()->create());

        expect(valuesOf($orders['B'])['C3']->raw)->toBe(10.0)
            ->and(valuesOf($orders['C'])['C3']->raw)->toBe(10.0)
            ->and(valuesOf($orders['A'])['C3']->raw)->toBe(0.0);
    });
});

describe('stock allocation order', function (): void {
    it('serves the order being worked on first even when its deadline is later', function (): void {
        $this->materials['KULIT']->forceFill(['stock_quantity' => 100])->save();

        $waiting = worldOrder($this->product, 400, ['deadline_date' => '2026-12-08', 'order_date' => '2026-12-01']);
        $working = worldOrder($this->product, 400, ['deadline_date' => '2026-12-20', 'order_date' => '2026-12-02', 'status' => OrderStatus::InProgress]);

        $figures = ProductionFigures::build($this->monday, 3);

        expect($figures->forOrder($working)->materialDays)->toBe(0.0)
            ->and($figures->forOrder($waiting)->materialDays)->toBe(14.0)
            ->and(collect($figures->forOrder($working)->materialRows)->firstWhere('code', 'KULIT')['allocated'])->toBe(100.0)
            ->and(collect($figures->forOrder($waiting)->materialRows)->firstWhere('code', 'KULIT')['allocated'])->toBe(0.0);
    });

    it('serves the nearest deadline, then the oldest order', function (): void {
        $this->materials['KULIT']->forceFill(['stock_quantity' => 100])->save();

        $late = worldOrder($this->product, 400, ['deadline_date' => '2026-12-15', 'order_date' => '2026-12-01']);
        $soon = worldOrder($this->product, 400, ['deadline_date' => '2026-12-10', 'order_date' => '2026-12-03']);
        $sameDeadlineOlder = worldOrder($this->product, 400, ['deadline_date' => '2026-12-10', 'order_date' => '2026-12-02']);

        $figures = ProductionFigures::build($this->monday, 3);
        $allocated = fn (ProductionOrder $order): float => collect($figures->forOrder($order)->materialRows)->firstWhere('code', 'KULIT')['allocated'];

        expect($allocated($sameDeadlineOlder))->toBe(100.0)
            ->and($allocated($soon))->toBe(0.0)
            ->and($allocated($late))->toBe(0.0);
    });

    it('gives a paused order nothing and takes nothing from the others', function (): void {
        $this->materials['KULIT']->forceFill(['stock_quantity' => 100])->save();

        $paused = worldOrder($this->product, 400, ['deadline_date' => '2026-12-08', 'order_date' => '2026-12-01']);
        $paused->forceFill(['status' => OrderStatus::Paused, 'pause_reason' => 'Menunggu bahan'])->save();
        $active = worldOrder($this->product, 400, ['deadline_date' => '2026-12-20', 'order_date' => '2026-12-02']);

        $figures = ProductionFigures::build($this->monday, 3);

        expect(collect($figures->forOrder($active)->materialRows)->firstWhere('code', 'KULIT')['allocated'])->toBe(100.0)
            ->and(collect($figures->forOrder($paused)->materialRows)->firstWhere('code', 'KULIT')['allocated'])->toBe(0.0)
            ->and($figures->forOrder($paused)->materialDays)->toBe(14.0)
            ->and(collect($figures->forOrder($active)->materialRows)->firstWhere('code', 'KULIT')['allocated'])->toBe(100.0);
    });

    it('is not affected by the order the orders are given in', function (): void {
        $this->materials['KULIT']->forceFill(['stock_quantity' => 100])->save();
        $a = worldOrder($this->product, 400, ['deadline_date' => '2026-12-15']);
        $b = worldOrder($this->product, 400, ['deadline_date' => '2026-12-10']);

        $forward = ProductionFigures::build($this->monday, 3, collect([$a, $b]));
        $backward = ProductionFigures::build($this->monday, 3, collect([$b, $a]));

        expect($forward->forOrder($b)->materialDays)->toBe($backward->forOrder($b)->materialDays)
            ->and($forward->forOrder($a)->materialDays)->toBe($backward->forOrder($a)->materialDays)
            ->and($forward->forOrder($b)->materialDays)->toBe(0.0)
            ->and($forward->forOrder($a)->materialDays)->toBe(14.0);
    });

    it('counts a stock that exactly covers the need as ready', function (): void {
        $this->materials['KULIT']->forceFill(['stock_quantity' => 100])->save();
        $order = worldOrder($this->product, 400);
        Material::query()->whereIn('code', ['BENANG', 'INSOLE', 'PU'])->update(['stock_quantity' => 100000]);

        $figures = ProductionFigures::build($this->monday, 3);

        expect($figures->forOrder($order)->materialDays)->toBe(0.0);
    });

    it('reports the demand and shortage of a material over the open orders', function (): void {
        $orders = prdOrders();

        $demand = ProductionFigures::build($this->monday, 3)->demandFor($this->materials['KULIT']);

        expect($demand['need'])->toBe(600.0)
            ->and($demand['shortage'])->toBe(200.0)
            ->and(collect($demand['orders'])->pluck('shortage', 'order_id')->all())->toBe([$orders['C']->id => 0.0, $orders['B']->id => 200.0]);
    });
});

describe('workers', function (): void {
    it('uses one worker and warns when a step with remaining work has nobody present', function (): void {
        $order = worldOrder($this->product, 600);

        StageAttendance::factory()->create(['production_stage_id' => $this->stages['STR']->id, 'work_date' => '2026-12-07', 'workers_present' => 0]);

        $value = valuesOf($order)['C4'];
        $rows = collect($value->detail['rows'])->keyBy('name');

        expect($rows['Strobel']['workers'])->toBe(0)
            ->and($rows['Strobel']['hours'])->toBe(80.0)
            ->and(round($value->raw, 2))->toBe(80.0)
            ->and(collect($value->detail['warnings'])->contains(fn (string $text): bool => str_contains($text, 'Strobel') && str_contains($text, 'tidak ada pekerja hadir')))->toBeTrue();
    });

    it('carries the latest recorded count forward and falls back to the fixed workers', function (): void {
        $order = worldOrder($this->product, 600);

        StageAttendance::factory()->create(['production_stage_id' => $this->stages['STI']->id, 'work_date' => '2026-12-05', 'workers_present' => 15]);

        $rows = collect(valuesOf($order)['C4']->detail['rows'])->keyBy('name');

        expect($rows['Stitching']['workers'])->toBe(15)->and($rows['Stitching']['worker_source'])->toBe('carried')
            ->and($rows['Strobel']['workers'])->toBe(8)->and($rows['Strobel']['worker_source'])->toBe('fixed');
    });

    it('does not count a step the product skips', function (): void {
        ProductStageTime::query()->where('product_id', $this->product->id)->where('production_stage_id', $this->stages['STR']->id)->update(['minutes_per_unit' => 0]);
        $order = worldOrder($this->product, 600);

        $value = valuesOf($order)['C4'];

        expect(collect($value->detail['rows'])->pluck('name')->all())->toBe(['Stitching', 'Assembling', 'Inject', 'Finishing']);
    });
});

describe('missing data', function (): void {
    it('cannot work out C4 and C5 for a product without a complete standard time', function (): void {
        $bare = Product::factory()->create();
        $order = worldOrder($bare, 100);

        $values = valuesOf($order);

        foreach (['C4', 'C5'] as $code) {
            expect($values[$code]->raw)->toBeNull()
                ->and($values[$code]->source)->toBe(AssessmentSource::Empty)
                ->and($values[$code]->score)->toBe(1)
                ->and($values[$code]->detail['summary'])->toContain('belum punya waktu baku');
        }

        ProductStageTime::factory()->create(['product_id' => $bare->id, 'production_stage_id' => $this->stages['STI']->id, 'minutes_per_unit' => 20]);

        expect(valuesOf($order->fresh())['C4']->raw)->toBeNull();
    });

    it('cannot work out C3 for a product without a list of materials', function (): void {
        $bare = Product::factory()->create();
        $order = worldOrder($bare, 100);

        $value = valuesOf($order)['C3'];

        expect($value->raw)->toBeNull()
            ->and($value->source)->toBe(AssessmentSource::Empty)
            ->and($value->detail['summary'])->toContain('belum punya daftar bahan')
            ->and($value->detail['warnings'])->toBe(['Produk belum punya daftar bahan.']);
    });

    it('marks an order incomplete while a production value is missing', function (): void {
        $bare = Product::factory()->create();
        $order = worldOrder($bare, 100)->load(['customer', 'assessments']);

        $resolver = AssessmentResolver::make($this->monday);

        expect($resolver->completeness($resolver->resolveAll($order, $this->criteria)))->toBe(Completeness::Incomplete);

        $complete = worldOrder($this->product, 100)->load(['customer', 'assessments']);

        expect($resolver->completeness($resolver->resolveAll($complete, $this->criteria)))->toBe(Completeness::Complete);
    });

    it('works with no steps defined at all', function (): void {
        ProductStageTime::query()->delete();
        ProductMaterial::query()->delete();
        $order = worldOrder($this->product, 100);

        $values = valuesOf($order);

        expect($values['C3']->raw)->toBeNull()->and($values['C4']->raw)->toBeNull()->and($values['C5']->raw)->toBeNull();
    });
});

describe('freshness', function (): void {
    it('flags an order in progress whose output is older than the allowed days', function (): void {
        $order = worldOrder($this->product, 600, ['status' => OrderStatus::InProgress, 'order_date' => '2026-11-20']);
        ProductionOutput::factory()->create(['production_order_id' => $order->id, 'production_stage_id' => $this->stages['STI']->id, 'output_date' => '2026-12-03', 'quantity' => 100]);

        $values = valuesOf($order);

        expect($values['C4']->stale)->toBeTrue()
            ->and($values['C5']->stale)->toBeTrue()
            ->and($values['C3']->stale)->toBeFalse()
            ->and($values['C5']->detail['warnings'][0])->toContain('03/12/2026');

        ProductionOutput::factory()->create(['production_order_id' => $order->id, 'production_stage_id' => $this->stages['STI']->id, 'output_date' => '2026-12-06', 'quantity' => 50]);

        expect(valuesOf($order->fresh())['C5']->stale)->toBeFalse();
    });

    it('never flags an order that is still waiting', function (): void {
        $order = worldOrder($this->product, 600, ['order_date' => '2026-11-01']);

        expect(valuesOf($order)['C4']->stale)->toBeFalse()->and(valuesOf($order)['C5']->stale)->toBeFalse();
    });

    it('flags the sewing time when the attendance is old and the step still has work', function (): void {
        $order = worldOrder($this->product, 600);
        StageAttendance::factory()->create(['production_stage_id' => $this->stages['STI']->id, 'work_date' => '2026-11-30', 'workers_present' => 25]);

        expect(valuesOf($order)['C4']->stale)->toBeTrue()
            ->and(valuesOf($order)['C5']->stale)->toBeFalse();
    });
});

it('evaluates an order outside the open list against what is left', function (): void {
    $orders = prdOrders();
    $orders['C']->forceFill(['status' => OrderStatus::Canceled])->save();

    $figures = ProductionFigures::build($this->monday, 3);

    expect($figures->forOrder($orders['B'])->materialDays)->toBe(10.0)
        ->and($figures->forOrder($orders['C'])->materialDays)->toBe(14.0);
});
