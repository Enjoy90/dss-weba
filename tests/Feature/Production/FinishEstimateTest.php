<?php

require_once __DIR__.'/ProductionWorld.php';

use App\Enums\OrderStatus;
use App\Filament\Resources\Evaluations\Pages\ViewEvaluation;
use App\Filament\Resources\ProductionOrders\Pages\ListProductionOrders;
use App\Filament\Resources\ProductionOrders\Pages\ViewProductionOrder;
use App\Filament\Widgets\EstimatedLateOrdersWidget;
use App\Models\Customer;
use App\Models\EvaluationItem;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOutput;
use App\Models\StageAttendance;
use App\Models\User;
use App\Services\Evaluation\EvaluationAdjuster;
use App\Services\Evaluation\EvaluationEstimates;
use App\Services\Evaluation\EvaluationService;
use Database\Seeders\CriteriaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(CriteriaSeeder::class);
    $this->world = buildProductionWorld();
    $this->manager = User::factory()->manager()->create();
    $this->monday = Carbon::parse('2026-12-07');

    foreach (['STI' => 30, 'STR' => 8, 'ASM' => 12, 'INJ' => 6, 'FIN' => 8] as $code => $workers) {
        StageAttendance::factory()->create(['production_stage_id' => $this->world['stages'][$code]->id, 'work_date' => '2026-12-07', 'workers_present' => $workers]);
    }

    $make = fn (int $quantity, OrderStatus $status, string $deadline): ProductionOrder => ProductionOrder::factory()->create([
        'customer_id' => Customer::factory(), 'product_id' => $this->world['product']->id, 'quantity' => $quantity, 'status' => $status,
        'order_date' => '2026-12-01', 'deadline_date' => $deadline,
    ]);

    $this->a = $make(1200, OrderStatus::InProgress, '2026-12-09');
    $this->b = $make(900, OrderStatus::Queued, '2026-12-11');
    $this->c = $make(1500, OrderStatus::Queued, '2026-12-09');

    foreach (['STI' => 1200, 'STR' => 1000, 'ASM' => 720, 'INJ' => 720, 'FIN' => 600] as $code => $done) {
        ProductionOutput::factory()->create(['production_order_id' => $this->a->id, 'production_stage_id' => $this->world['stages'][$code]->id, 'output_date' => '2026-12-06', 'quantity' => $done]);
    }
});

/**
 * Runs the evaluation and puts the orders in the order A, B, C, as the example of PRD 11.8 assumes.
 */
function evaluateInOrderABC(): array
{
    $test = test();
    $evaluation = app(EvaluationService::class)->run($test->manager, acknowledgeWarnings: true, at: $test->monday);

    $items = fn (): array => EvaluationItem::query()->where('evaluation_id', $evaluation->id)->get()->keyBy('production_order_id')->all();

    foreach ([[$test->a, 1], [$test->b, 2], [$test->c, 3]] as [$order, $rank]) {
        $item = $items()[$order->id];

        if ($item->final_rank !== $rank) {
            app(EvaluationAdjuster::class)->move($item, $rank, 'Mengikuti urutan contoh', $test->manager);
        }
    }

    return [$evaluation, $items()];
}

it('saves the estimated finish date of every order with the evaluation', function (): void {
    [, $items] = evaluateInOrderABC();

    $a = $items[test()->a->id]->estimate;
    $b = $items[test()->b->id]->estimate;
    $c = $items[test()->c->id]->estimate;

    expect($a['work_days'])->toBe(2)
        ->and($a['finish_date'])->toBe('2026-12-08')
        ->and($b['finish_date'])->toBe('2026-12-10')
        ->and($c['work_days'])->toBe(7)
        ->and($c['finish_date'])->toBe('2026-12-14')
        ->and($c['late_days'])->toBe(5)
        ->and(EvaluationEstimates::label($c))->toContain('telat 5 hari');
});

it('gives later dates when only ten stitchers are present', function (): void {
    StageAttendance::query()->where('production_stage_id', test()->world['stages']['STI']->id)->update(['workers_present' => 10]);

    [, $items] = evaluateInOrderABC();

    expect($items[test()->b->id]->estimate['finish_date'])->toBe('2026-12-10')
        ->and($items[test()->c->id]->estimate['finish_date'])->toBe('2026-12-17')
        ->and($items[test()->c->id]->estimate['late_days'])->toBe(8);
});

it('works the estimate out again when the rank is adjusted by hand', function (): void {
    [$evaluation, $items] = evaluateInOrderABC();

    app(EvaluationAdjuster::class)->move($items[test()->c->id], 2, 'Pelanggan C mendesak', test()->manager);

    $after = EvaluationItem::query()->where('evaluation_id', $evaluation->id)->get()->keyBy('production_order_id');

    expect($after[test()->c->id]->estimate['finish_date'])->toBe('2026-12-11')
        ->and($after[test()->c->id]->estimate['late_days'])->toBe(2)
        ->and($after[test()->b->id]->estimate['work_days'])->toBe(7)
        ->and($after[test()->b->id]->estimate['finish_date'])->toBe('2026-12-14')
        ->and($after[test()->b->id]->estimate['loads'])->not->toBeNull();
});

it('summarizes the days the whole queue needs and the step that holds it up', function (): void {
    [$evaluation] = evaluateInOrderABC();

    $summary = app(EvaluationEstimates::class)->summary(EvaluationItem::query()->where('evaluation_id', $evaluation->id)->get());

    expect($summary)->toBe(['work_days' => 7, 'bottleneck' => 'Finishing', 'late_count' => 1, 'unknown_count' => 0]);
});

it('keeps the estimate when the live data changes after the evaluation', function (): void {
    [$evaluation, $items] = evaluateInOrderABC();

    StageAttendance::query()->update(['workers_present' => 1]);
    app(EvaluationAdjuster::class)->move($items[test()->c->id], 2, 'Pelanggan C mendesak', test()->manager);

    $c = EvaluationItem::query()->where('evaluation_id', $evaluation->id)->where('production_order_id', test()->c->id)->first();

    expect($c->estimate['finish_date'])->toBe('2026-12-11');
});

it('shows the estimate on the evaluation result, the order list, the order detail, and the dashboard', function (): void {
    [$evaluation, $items] = evaluateInOrderABC();
    $late = $items[test()->c->id]->estimate;
    actingAs(test()->manager);
    Filament::setCurrentPanel('admin');

    Livewire::test(ViewEvaluation::class, ['record' => $evaluation->getKey()])
        ->assertSee('Perkiraan selesai')
        ->assertSee('7 hari kerja sampai semua order selesai')
        ->assertSee('tahap penghambat Finishing')
        ->assertSee('1 order diperkirakan telat')
        ->assertSee('telat 5 hari');

    Livewire::test(ListProductionOrders::class)
        ->assertTableColumnStateSet('estimate', EvaluationEstimates::dateLabel($late), test()->c);

    Livewire::test(ViewProductionOrder::class, ['record' => test()->c->getKey()])
        ->assertSee('telat 5 hari');

    Livewire::test(EstimatedLateOrdersWidget::class)
        ->assertSee(test()->c->number)
        ->assertSee('5 hari')
        ->assertDontSee(test()->a->number);
});

it('tells the manager and the leader about late orders and only the manager about low stock', function (): void {
    $leader = User::factory()->leader()->create();
    $supervisor = User::factory()->supervisor()->create();
    test()->world['materials']['INSOLE']->update(['minimum_stock' => 5000]);

    app(EvaluationService::class)->run(test()->manager, acknowledgeWarnings: true, at: test()->monday);

    $codes = fn (User $user): array => $user->notifications()->get()->map(fn ($note): ?string => $note->data['viewData']['code'] ?? null)->sort()->values()->all();

    expect($codes(test()->manager))->toContain('N11', 'N12')
        ->and($codes($leader))->toContain('N11')
        ->and($codes($leader))->not->toContain('N12')
        ->and($codes($supervisor))->toBe([]);

    $body = test()->manager->notifications()->get()->first(fn ($note): bool => $note->data['viewData']['code'] === 'N12')->data['body'];

    expect($body)->toContain('Insole kain strobel')->toContain('lead time 7 hari');
});

it('sends no late warning when every order is expected on time', function (): void {
    ProductionOrder::query()->update(['deadline_date' => '2026-12-30']);

    app(EvaluationService::class)->run(test()->manager, acknowledgeWarnings: true, at: test()->monday);

    expect(test()->manager->notifications()->get()->pluck('data.viewData.code')->all())->not->toContain('N11');
});

it('marks an order without standard times as impossible to estimate', function (): void {
    $other = ProductionOrder::factory()->create([
        'customer_id' => Customer::factory(), 'product_id' => Product::factory(), 'quantity' => 100, 'status' => OrderStatus::Queued,
        'order_date' => '2026-12-01', 'deadline_date' => '2026-12-20',
    ]);

    [, $items] = evaluateInOrderABC();

    expect($items[$other->id]->estimate['state'])->toBe('unknown')
        ->and(EvaluationEstimates::label($items[$other->id]->estimate))->toBe('Tidak dapat diperkirakan')
        ->and($items[test()->a->id]->estimate['state'])->toBe('ok');
});
