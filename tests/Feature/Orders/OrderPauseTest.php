<?php

use App\Enums\ImportMode;
use App\Enums\LockType;
use App\Enums\OrderPriority;
use App\Enums\OrderStatus;
use App\Models\ActivityLog;
use App\Models\Assessment;
use App\Models\Criterion;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Services\Evaluation\EvaluationService;
use App\Services\Import\ImportReport;
use App\Services\Import\OrderImporter;
use App\Services\Import\OrderSheetReader;
use App\Services\Import\RowResult;
use App\Services\OrderLocker;
use App\Services\OrderPauser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\ManualCriteriaSeeder;

beforeEach(function (): void {
    $this->manager = User::factory()->manager()->create();
    $this->supervisor = User::factory()->supervisor()->create();
    $this->pauser = app(OrderPauser::class);
});

function pauseInvalid(callable $call, string $field): void
{
    try {
        $call();
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);

        return;
    }

    throw new RuntimeException('Diharapkan ValidationException pada '.$field);
}

function pauseImport(array $rows, ImportMode $mode): ImportReport
{
    $read = (new OrderSheetReader)->read(makeXlsx([templateHeader(), ...$rows]));

    return app(OrderImporter::class)->analyze($read['rows'], $mode);
}

/**
 * An order with the manual values C3 to C5 filled in, so the evaluation can include it.
 */
function pauseReadyOrder(array $state = []): ProductionOrder
{
    $order = ProductionOrder::factory()->create($state);

    foreach (['C3' => 100, 'C4' => 10, 'C5' => 50] as $code => $value) {
        Assessment::factory()->create([
            'production_order_id' => $order->id,
            'criterion_id' => Criterion::query()->where('code', $code)->value('id'),
            'raw_value' => $value,
            'value_updated_at' => now(),
        ]);
    }

    return $order;
}

it('pauses an order with a reason, releases its locks and label, and logs once', function (): void {
    $order = ProductionOrder::factory()->create(['priority' => OrderPriority::Top]);
    app(OrderLocker::class)->lock($order, $this->manager, 'Pelanggan penting');
    $before = ActivityLog::query()->count();

    $this->pauser->pause($order->fresh(), $this->supervisor, '  Menunggu bahan susulan  ');

    $fresh = $order->fresh();

    expect($fresh->status)->toBe(OrderStatus::Paused)
        ->and($fresh->pause_reason)->toBe('Menunggu bahan susulan')
        ->and($fresh->paused_by)->toBe($this->supervisor->id)
        ->and($fresh->paused_at)->not->toBeNull()
        ->and($fresh->lock_type)->toBe(LockType::None)
        ->and($fresh->lock_reason)->toBeNull()
        ->and($fresh->priority)->toBe(OrderPriority::Normal)
        ->and(ActivityLog::query()->count())->toBe($before + 1);

    $log = ActivityLog::query()->where('action', 'order.paused')->sole();

    expect($log->user_id)->toBe($this->supervisor->id)
        ->and($log->old_values)->toMatchArray(['status' => 'queued', 'lock_type' => 'manual', 'priority' => 'top'])
        ->and($log->new_values)->toMatchArray(['status' => 'paused', 'lock_type' => 'none', 'priority' => 'normal', 'reason' => 'Menunggu bahan susulan'])
        ->and($log->actionLabel())->toBe('Order ditunda');
});

it('takes the automatic lock off an order in progress when it is paused', function (): void {
    $order = ProductionOrder::factory()->inProgress()->create();

    expect($order->fresh()->lock_type)->toBe(LockType::Auto);

    $this->pauser->pause($order, $this->manager, 'Mesin inject rusak');

    expect($order->fresh()->lock_type)->toBe(LockType::None)
        ->and($order->fresh()->isLocked())->toBeFalse();
});

it('refuses to pause without a reason and writes nothing', function (): void {
    $order = ProductionOrder::factory()->create();
    $before = ActivityLog::query()->count();

    pauseInvalid(fn () => $this->pauser->pause($order, $this->manager, '   '), 'reason');
    pauseInvalid(fn () => $this->pauser->pause($order, $this->manager, str_repeat('a', 256)), 'reason');

    expect($order->fresh()->status)->toBe(OrderStatus::Queued)
        ->and(ActivityLog::query()->count())->toBe($before);
});

it('refuses to pause an order that is finished, canceled, or already paused', function (OrderStatus $status): void {
    $order = ProductionOrder::factory()->status(OrderStatus::Queued)->create();
    $order->forceFill(['status' => $status, 'pause_reason' => $status === OrderStatus::Paused ? 'Sudah' : null])->save();

    pauseInvalid(fn () => $this->pauser->pause($order->fresh(), $this->manager, 'Alasan'), 'reason');
})->with([OrderStatus::Done, OrderStatus::Canceled, OrderStatus::Paused]);

it('lets only the manager and the supervisor pause and resume', function (string $role, bool $allowed): void {
    $user = User::factory()->{$role}()->create();
    $order = ProductionOrder::factory()->create();

    $call = fn () => $this->pauser->pause($order, $user, 'Alasan');

    if ($allowed) {
        $call();
        expect($order->fresh()->status)->toBe(OrderStatus::Paused);

        $this->pauser->resume($order->fresh(), $user);
        expect($order->fresh()->status)->toBe(OrderStatus::Queued);
    } else {
        expect($call)->toThrow(AuthorizationException::class);
        expect($order->fresh()->status)->toBe(OrderStatus::Queued);
    }
})->with([
    'admin' => ['admin', false],
    'manager' => ['manager', true],
    'supervisor' => ['supervisor', true],
    'leader' => ['leader', false],
]);

it('resumes to Antri and clears the reason while the log keeps it', function (): void {
    $order = ProductionOrder::factory()->enteredDaysAgo(6)->create();
    $this->pauser->pause($order, $this->manager, 'Menunggu konfirmasi warna');

    $this->pauser->resume($order->fresh(), $this->manager);

    $fresh = $order->fresh();

    expect($fresh->status)->toBe(OrderStatus::Queued)
        ->and($fresh->pause_reason)->toBeNull()
        ->and($fresh->paused_by)->toBeNull()
        ->and($fresh->paused_at)->toBeNull()
        ->and($fresh->waitingDays())->toBe(6)
        ->and(ActivityLog::query()->where('action', 'order.paused')->sole()->new_values['reason'])->toBe('Menunggu konfirmasi warna')
        ->and(ActivityLog::query()->where('action', 'order.resumed')->sole()->new_values['status'])->toBe('queued');
});

it('resumes to Dikerjakan and gets the automatic lock back', function (): void {
    $order = ProductionOrder::factory()->inProgress()->create();
    $this->pauser->pause($order, $this->manager, 'Bahan habis');

    $this->pauser->resume($order->fresh(), $this->manager, OrderStatus::InProgress);

    expect($order->fresh()->status)->toBe(OrderStatus::InProgress)
        ->and($order->fresh()->lock_type)->toBe(LockType::Auto);
});

it('refuses to resume an order that is not paused or to a closed status', function (): void {
    $order = ProductionOrder::factory()->create();

    pauseInvalid(fn () => $this->pauser->resume($order, $this->manager), 'status');

    $this->pauser->pause($order, $this->manager, 'Alasan');

    pauseInvalid(fn () => $this->pauser->resume($order->fresh(), $this->manager, OrderStatus::Done), 'status');
});

it('refuses to save a paused status without a reason', function (): void {
    $order = ProductionOrder::factory()->create();

    pauseInvalid(fn () => $order->update(['status' => OrderStatus::Paused]), 'status');

    expect($order->fresh()->status)->toBe(OrderStatus::Queued);
});

it('does not lock a paused order', function (): void {
    $order = ProductionOrder::factory()->create();
    $this->pauser->pause($order, $this->manager, 'Alasan');

    pauseInvalid(fn () => app(OrderLocker::class)->lock($order->fresh(), $this->manager, 'Penting'), 'reason');
});

it('still counts a paused order as late once its deadline has passed', function (): void {
    $order = ProductionOrder::factory()->late(3)->create();
    $this->pauser->pause($order, $this->manager, 'Alasan');

    expect($order->fresh()->isLate())->toBeTrue()
        ->and(ProductionOrder::query()->late()->pluck('id')->all())->toBe([$order->id])
        ->and(ProductionOrder::query()->open()->count())->toBe(0)
        ->and(ProductionOrder::query()->unfinished()->count())->toBe(1);
});

it('leaves a paused order out of a new evaluation', function (): void {
    $this->seed(ManualCriteriaSeeder::class);
    $kept = pauseReadyOrder();
    $paused = pauseReadyOrder();
    $this->pauser->pause($paused, $this->manager, 'Menunggu bahan');

    $evaluation = app(EvaluationService::class)->run($this->manager, acknowledgeWarnings: true);

    expect($evaluation->items()->pluck('production_order_id')->all())->toBe([$kept->id]);
});

it('blocks the evaluation when every order is paused', function (): void {
    $this->seed(ManualCriteriaSeeder::class);
    $order = pauseReadyOrder();
    $this->pauser->pause($order, $this->manager, 'Menunggu bahan');

    expect(app(EvaluationService::class)->preflight()->canRun())->toBeFalse();
});

describe('import', function (): void {
    beforeEach(function (): void {
        $this->seed(ManualCriteriaSeeder::class);
        Customer::factory()->create(['code' => 'PLG-001']);
        Product::factory()->create(['code' => 'PRD-001', 'unit_price' => 150000]);
    });

    it('refuses to give the Ditunda status through an import', function (): void {
        $report = pauseImport([templateRow(['number' => 'T-1', 'status' => 'Ditunda'])], ImportMode::AddOnly);

        expect($report->rows[0]->action)->toBe(RowResult::ERROR)
            ->and($report->rows[0]->messages[0])->toContain('Ditunda');
    });

    it('imports an exported paused order again without changing its status', function (): void {
        $order = ProductionOrder::factory()->create([
            'number' => 'T-2',
            'customer_id' => Customer::query()->value('id'),
            'product_id' => Product::query()->value('id'),
        ]);
        $this->pauser->pause($order, $this->manager, 'Menunggu bahan');

        $report = pauseImport([templateRow(['number' => 'T-2', 'status' => 'Ditunda', 'quantity' => 250])], ImportMode::AddOrUpdate);

        expect($report->rows[0]->action)->toBe(RowResult::UPDATE);

        app(OrderImporter::class)->commit($report, $this->manager);

        expect($order->fresh()->status)->toBe(OrderStatus::Paused)
            ->and($order->fresh()->pause_reason)->toBe('Menunggu bahan')
            ->and($order->fresh()->quantity)->toBe(250);
    });
});
