<?php

require_once __DIR__.'/ProductionWorld.php';

use App\Enums\LockType;
use App\Enums\MovementType;
use App\Enums\OrderStatus;
use App\Models\ActivityLog;
use App\Models\MaterialMovement;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOutput;
use App\Models\ProductMaterial;
use App\Models\ProductStageTime;
use App\Models\User;
use App\Services\Production\OutputRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->world = buildProductionWorld();
    $this->stages = $this->world['stages'];
    $this->materials = $this->world['materials'];
    $this->product = $this->world['product'];
    $this->supervisor = User::factory()->supervisor()->create();
    $this->manager = User::factory()->manager()->create();
    $this->recorder = app(OutputRecorder::class);
    $this->order = worldOrder($this->product, 1200);
});

function recordOutput(string $stage, int $quantity, ?ProductionOrder $order = null, $date = null, ?User $by = null, ?string $notes = null): ProductionOutput
{
    $test = test();

    return $test->recorder->record($order ?? $test->order, $test->stages[$stage], $date ?? today(), $quantity, $notes, $by ?? $test->supervisor);
}

function outputInvalid(callable $call, string $key, ?string $contains = null): void
{
    try {
        $call();
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($key);

        if ($contains !== null) {
            expect($exception->errors()[$key][0])->toContain($contains);
        }

        return;
    }

    throw new RuntimeException('Diharapkan ValidationException pada '.$key);
}

function stockOf(string $code): float
{
    return (float) test()->materials[$code]->fresh()->stock_quantity;
}

it('takes the materials of the step out of stock when output is recorded', function (): void {
    recordOutput('STI', 100);

    expect(stockOf('KULIT'))->toBe(375.0)
        ->and(stockOf('BENANG'))->toBe(29.0)
        ->and(stockOf('INSOLE'))->toBe(1000.0)
        ->and(stockOf('PU'))->toBe(300.0);

    $movement = MaterialMovement::query()->where('material_id', $this->materials['KULIT']->id)->sole();

    expect($movement->type)->toBe(MovementType::Usage)
        ->and((float) $movement->quantity)->toBe(-25.0)
        ->and($movement->production_output_id)->not->toBeNull()
        ->and($movement->reason)->toContain($this->order->number)->toContain('Stitching')->toContain('100 pasang');
});

it('moves the order to Dikerjakan on its first record and locks it', function (): void {
    expect($this->order->status)->toBe(OrderStatus::Queued);

    recordOutput('STI', 50);

    $fresh = $this->order->fresh();

    expect($fresh->status)->toBe(OrderStatus::InProgress)
        ->and($fresh->lock_type)->toBe(LockType::Auto)
        ->and($fresh->completed_quantity)->toBe(0);

    recordOutput('STI', 50, date: today()->subDay());

    expect($this->order->fresh()->status)->toBe(OrderStatus::InProgress);
});

it('counts the finished quantity from the last step and completes the order at the full quantity', function (): void {
    $this->materials['INSOLE']->forceFill(['stock_quantity' => 5000])->save();
    $this->materials['PU']->forceFill(['stock_quantity' => 5000])->save();

    foreach (['STI', 'STR', 'ASM', 'INJ'] as $stage) {
        recordOutput($stage, 1200);
    }

    expect($this->order->fresh()->completed_quantity)->toBe(0)
        ->and($this->order->fresh()->status)->toBe(OrderStatus::InProgress);

    recordOutput('FIN', 600);

    expect($this->order->fresh()->completed_quantity)->toBe(600)
        ->and($this->order->fresh()->status)->toBe(OrderStatus::InProgress);

    recordOutput('FIN', 600, date: today()->subDay());

    $done = $this->order->fresh();

    expect($done->completed_quantity)->toBe(1200)
        ->and($done->status)->toBe(OrderStatus::Done)
        ->and($done->lock_type)->toBe(LockType::None);
});

it('refuses a step that gets ahead of the step before it and names the limit', function (): void {
    recordOutput('STI', 150);

    outputInvalid(fn () => recordOutput('STR', 200), 'quantity', 'Stitching baru 150 pasang');

    try {
        recordOutput('STR', 200);
    } catch (ValidationException $exception) {
        expect($exception->errors()['quantity'][0])->toContain('Strobel tidak boleh melebihi Stitching')->toContain('Paling banyak yang bisa dicatat sekarang: 150 pasang');
    }

    expect(ProductionOutput::query()->count())->toBe(1)
        ->and(stockOf('INSOLE'))->toBe(1000.0);

    recordOutput('STR', 150);

    expect(ProductionOutput::query()->count())->toBe(2);
});

it('refuses output above the order quantity', function (): void {
    recordOutput('STI', 1100);

    outputInvalid(fn () => recordOutput('STI', 150, date: today()->subDay()), 'quantity', 'melebihi jumlah order 1200 pasang');
    outputInvalid(fn () => recordOutput('STI', 0), 'quantity');
    outputInvalid(fn () => recordOutput('STI', -3), 'quantity');

    expect(ProductionOutput::query()->count())->toBe(1);
});

it('allows one record per step per day and adds up the days', function (): void {
    recordOutput('STI', 100, date: today()->subDay());

    outputInvalid(fn () => recordOutput('STI', 50, date: today()->subDay()), 'date', 'sudah dicatat');

    recordOutput('STI', 50);

    expect($this->recorder->cumulative($this->order)[$this->stages['STI']->id])->toBe(150);
});

it('refuses a date before the order came in or after today', function (): void {
    outputInvalid(fn () => recordOutput('STI', 10, date: today()->subDays(11)), 'date', 'sebelum order masuk');
    outputInvalid(fn () => recordOutput('STI', 10, date: today()->addDay()), 'date', 'melewati hari ini');

    recordOutput('STI', 10, date: today()->subDays(10));

    expect(ProductionOutput::query()->count())->toBe(1);
});

it('refuses to record on an order that is paused, finished, or canceled', function (OrderStatus $status): void {
    $order = worldOrder($this->product, 100, ['status' => OrderStatus::Queued]);
    $order->forceFill(['status' => $status, 'pause_reason' => $status === OrderStatus::Paused ? 'Menunggu bahan' : null])->save();

    outputInvalid(fn () => recordOutput('STI', 10, $order), 'order');

    expect(ProductionOutput::query()->count())->toBe(0)
        ->and(stockOf('KULIT'))->toBe(400.0);
})->with([OrderStatus::Paused, OrderStatus::Done, OrderStatus::Canceled]);

it('refuses a step the product skips and an inactive step', function (): void {
    ProductStageTime::query()->where('product_id', $this->product->id)->where('production_stage_id', $this->stages['STR']->id)->update(['minutes_per_unit' => 0]);

    outputInvalid(fn () => recordOutput('STR', 10), 'stage', 'tidak melalui tahap Strobel');

    $this->stages['ASM']->update(['is_active' => false]);

    outputInvalid(fn () => recordOutput('ASM', 10), 'stage');
});

it('lets the next step follow the one before when a step is skipped', function (): void {
    ProductStageTime::query()->where('product_id', $this->product->id)->where('production_stage_id', $this->stages['STR']->id)->update(['minutes_per_unit' => 0]);

    recordOutput('STI', 100);

    outputInvalid(fn () => recordOutput('ASM', 150), 'quantity', 'Assembling tidak boleh melebihi Stitching');

    recordOutput('ASM', 100);

    expect($this->order->fresh()->completed_quantity)->toBe(0);
});

it('allows output on a product that has no standard time yet', function (): void {
    $bare = worldOrder(Product::factory()->create(), 100);

    recordOutput('STI', 40, $bare);
    recordOutput('STR', 30, $bare);

    expect($bare->fresh()->status)->toBe(OrderStatus::InProgress);
});

it('rolls everything back when the stock is not enough', function (): void {
    $this->materials['KULIT']->forceFill(['stock_quantity' => 20])->save();

    outputInvalid(fn () => recordOutput('STI', 100), 'stock', 'Stok Kulit sintetis tidak cukup: dibutuhkan 25 meter, tersedia 20 meter, kurang 5 meter');

    expect(ProductionOutput::query()->count())->toBe(0)
        ->and(MaterialMovement::query()->count())->toBe(0)
        ->and(stockOf('KULIT'))->toBe(20.0)
        ->and(stockOf('BENANG'))->toBe(30.0)
        ->and($this->order->fresh()->status)->toBe(OrderStatus::Queued);
});

it('writes one log row for each record', function (): void {
    $before = ActivityLog::query()->where('action', 'like', 'output.%')->count();

    recordOutput('STI', 100, notes: '  Shift pagi  ');

    expect(ActivityLog::query()->where('action', 'like', 'output.%')->count())->toBe($before + 1);

    $log = ActivityLog::query()->where('action', 'output.recorded')->sole();

    expect($log->subject_id)->toBe($this->order->id)
        ->and($log->new_values)->toMatchArray(['stage' => 'STI', 'quantity' => 100, 'cumulative' => 100, 'notes' => 'Shift pagi'])
        ->and($log->actionLabel())->toBe('Hasil produksi dicatat');
});

it('lets only the production manager and the supervisor record', function (): void {
    foreach ([User::factory()->admin()->create(), User::factory()->leader()->create()] as $user) {
        expect(fn () => recordOutput('STI', 10, by: $user))->toThrow(AuthorizationException::class);
    }

    recordOutput('STI', 10, by: $this->manager);
    recordOutput('STI', 10, date: today()->subDay(), by: $this->supervisor);

    expect(ProductionOutput::query()->count())->toBe(2);
});

describe('correcting a record', function (): void {
    it('takes or returns the difference in materials', function (): void {
        $output = recordOutput('STI', 100);

        $this->recorder->update($output, 140, 'Koreksi hitung', $this->supervisor);

        expect($output->fresh()->quantity)->toBe(140)
            ->and($output->fresh()->notes)->toBe('Koreksi hitung')
            ->and(stockOf('KULIT'))->toBe(365.0);

        $this->recorder->update($output, 60, null, $this->supervisor);

        expect(stockOf('KULIT'))->toBe(385.0)
            ->and(stockOf('BENANG'))->toBe(29.4)
            ->and((float) MaterialMovement::query()->where('material_id', $this->materials['KULIT']->id)->sum('quantity'))->toBe(-15.0);

        expect($this->recorder->cumulative($this->order)[$this->stages['STI']->id])->toBe(60);
    });

    it('does nothing when nothing changed and logs a real change once', function (): void {
        $output = recordOutput('STI', 100);
        $before = ActivityLog::query()->where('action', 'like', 'output.%')->count();

        $this->recorder->update($output, 100, null, $this->supervisor);

        expect(ActivityLog::query()->where('action', 'like', 'output.%')->count())->toBe($before);

        $this->recorder->update($output, 90, null, $this->supervisor);

        $log = ActivityLog::query()->where('action', 'output.updated')->sole();

        expect($log->old_values['quantity'])->toBe(100)->and($log->new_values['quantity'])->toBe(90);
    });

    it('refuses to lower a step below the step that follows it', function (): void {
        $sewing = recordOutput('STI', 200);
        recordOutput('STR', 150);

        outputInvalid(fn () => $this->recorder->update($sewing, 100, null, $this->supervisor), 'quantity', 'Stitching tidak bisa dikurangi menjadi 100 pasang karena Strobel sudah 150 pasang');

        expect($sewing->fresh()->quantity)->toBe(200)
            ->and(stockOf('KULIT'))->toBe(350.0);
    });

    it('refuses to raise a step above the order quantity or the step before', function (): void {
        $first = recordOutput('STI', 100);
        $second = recordOutput('STR', 80);

        outputInvalid(fn () => $this->recorder->update($second, 120, null, $this->supervisor), 'quantity', 'Strobel tidak boleh melebihi Stitching');
        outputInvalid(fn () => $this->recorder->update($first, 1300, null, $this->supervisor), 'quantity', 'melebihi jumlah order');
        outputInvalid(fn () => $this->recorder->update($first, 0, null, $this->supervisor), 'quantity');
    });

    it('refuses when the stock cannot cover the extra pairs', function (): void {
        $output = recordOutput('STI', 100);
        $this->materials['KULIT']->forceFill(['stock_quantity' => 5])->save();

        outputInvalid(fn () => $this->recorder->update($output, 200, null, $this->supervisor), 'stock', 'Stok Kulit sintetis tidak cukup');

        expect($output->fresh()->quantity)->toBe(100)
            ->and(stockOf('KULIT'))->toBe(5.0);
    });

    it('is closed once the order is finished, canceled, or paused', function (): void {
        $output = recordOutput('STI', 100);

        foreach ([OrderStatus::Canceled] as $status) {
            $this->order->forceFill(['status' => $status])->save();

            outputInvalid(fn () => $this->recorder->update($output, 90, null, $this->supervisor), 'order');
            outputInvalid(fn () => $this->recorder->delete($output, $this->supervisor), 'order');
        }

        expect($output->fresh()->quantity)->toBe(100);
    });
});

describe('removing a record', function (): void {
    it('returns the materials and removes the record', function (): void {
        $output = recordOutput('STI', 100);

        $this->recorder->delete($output, $this->supervisor);

        expect(ProductionOutput::query()->count())->toBe(0)
            ->and(stockOf('KULIT'))->toBe(400.0)
            ->and(stockOf('BENANG'))->toBe(30.0)
            ->and(MaterialMovement::query()->where('material_id', $this->materials['KULIT']->id)->count())->toBe(2)
            ->and((float) MaterialMovement::query()->where('material_id', $this->materials['KULIT']->id)->sum('quantity'))->toBe(0.0);

        $reversal = MaterialMovement::query()->where('material_id', $this->materials['KULIT']->id)->where('quantity', '>', 0)->sole();

        expect($reversal->reason)->toContain('Pembatalan hasil')->toContain('100 pasang');

        $log = ActivityLog::query()->where('action', 'output.deleted')->sole();

        expect($log->old_values)->toMatchArray(['stage' => 'STI', 'quantity' => 100]);
    });

    it('returns what was really used even when the list of materials changed since', function (): void {
        $output = recordOutput('STI', 100);

        ProductMaterial::query()->where('material_id', $this->materials['KULIT']->id)->update(['quantity_per_unit' => 0.5]);

        $this->recorder->delete($output, $this->supervisor);

        expect(stockOf('KULIT'))->toBe(400.0);
    });

    it('refuses to remove a step that the next step depends on', function (): void {
        $sewing = recordOutput('STI', 100);
        recordOutput('STR', 100);

        outputInvalid(fn () => $this->recorder->delete($sewing, $this->supervisor), 'quantity', 'Stitching tidak bisa dikurangi menjadi 0 pasang karena Strobel sudah 100 pasang');

        expect(ProductionOutput::query()->count())->toBe(2);
    });
});

describe('order quantity', function (): void {
    it('cannot drop below what a step has already finished', function (): void {
        recordOutput('STI', 500);

        try {
            $this->order->update(['quantity' => 400]);
        } catch (ValidationException $exception) {
            expect($exception->errors()['quantity'][0])->toContain('500 pasang');
        }

        expect($this->order->fresh()->quantity)->toBe(1200);

        $this->order->update(['quantity' => 500]);

        expect($this->order->fresh()->quantity)->toBe(500);
    });
});
