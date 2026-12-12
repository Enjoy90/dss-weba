<?php

use App\Enums\MovementType;
use App\Models\ActivityLog;
use App\Models\Material;
use App\Models\MaterialMovement;
use App\Models\User;
use App\Services\Production\MaterialStock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->manager = User::factory()->manager()->create();
    $this->material = Material::factory()->create(['code' => 'KULIT', 'name' => 'Kulit sintetis', 'unit' => 'meter']);
    $this->stock = app(MaterialStock::class);
});

function stockInvalid(callable $call, string $key, ?string $contains = null): void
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

it('records a receipt, raises the stock, and writes one log row', function (): void {
    $before = ActivityLog::query()->count();

    $movement = $this->stock->receive($this->material, 400, today(), 'Pembelian dari pemasok', $this->manager);

    expect($movement->type)->toBe(MovementType::Receipt)
        ->and((float) $movement->quantity)->toBe(400.0)
        ->and((float) $this->material->fresh()->stock_quantity)->toBe(400.0)
        ->and(ActivityLog::query()->count())->toBe($before + 1);

    $log = ActivityLog::query()->where('action', 'material.received')->sole();

    expect($log->subjectLabel())->toBe('Bahan KULIT')
        ->and($log->new_values)->toMatchArray(['quantity' => 400, 'stock' => 400])
        ->and($log->actionLabel())->toBe('Bahan diterima');
});

it('keeps the stock equal to the sum of the movements', function (): void {
    $this->stock->receive($this->material, 400.5, today(), null, $this->manager);
    $this->stock->receive($this->material, 100.25, today()->subDay(), null, $this->manager);
    $this->stock->adjustTo($this->material, 480, today(), 'Stok opname', $this->manager);

    expect((float) $this->material->fresh()->stock_quantity)->toBe(480.0)
        ->and((float) MaterialMovement::query()->where('material_id', $this->material->id)->sum('quantity'))->toBe(480.0)
        ->and(MaterialMovement::query()->count())->toBe(3);
});

it('refuses a bad receipt and writes nothing', function (): void {
    stockInvalid(fn () => $this->stock->receive($this->material, 0, today(), null, $this->manager), 'quantity');
    stockInvalid(fn () => $this->stock->receive($this->material, -5, today(), null, $this->manager), 'quantity');
    stockInvalid(fn () => $this->stock->receive($this->material, 5, today()->addDay(), null, $this->manager), 'date');
    stockInvalid(fn () => $this->stock->receive($this->material, 5, today(), str_repeat('a', 256), $this->manager), 'reason');

    $this->material->update(['is_active' => false]);
    stockInvalid(fn () => $this->stock->receive($this->material, 5, today(), null, $this->manager), 'material');

    expect(MaterialMovement::query()->count())->toBe(0)
        ->and((float) $this->material->fresh()->stock_quantity)->toBe(0.0);
});

it('sets the stock to the counted quantity with the difference as a movement', function (): void {
    $this->stock->receive($this->material, 400, today(), null, $this->manager);

    $down = $this->stock->adjustTo($this->material, 385.5, today(), 'Sisa potongan terbuang', $this->manager);
    $up = $this->stock->adjustTo($this->material, 390, today(), 'Hitung ulang', $this->manager);

    expect($down->type)->toBe(MovementType::Adjustment)
        ->and((float) $down->quantity)->toBe(-14.5)
        ->and((float) $up->quantity)->toBe(4.5)
        ->and((float) $this->material->fresh()->stock_quantity)->toBe(390.0)
        ->and($down->reason)->toBe('Sisa potongan terbuang');

    $log = ActivityLog::query()->where('action', 'material.adjusted')->oldest('id')->first();

    expect($log->old_values)->toMatchArray(['stock' => 400])
        ->and($log->new_values)->toMatchArray(['stock' => 385.5, 'reason' => 'Sisa potongan terbuang']);
});

it('requires a reason for stock taking and refuses a negative or unchanged count', function (): void {
    $this->stock->receive($this->material, 400, today(), null, $this->manager);

    stockInvalid(fn () => $this->stock->adjustTo($this->material, 300, today(), '  ', $this->manager), 'reason');
    stockInvalid(fn () => $this->stock->adjustTo($this->material, -1, today(), 'Salah', $this->manager), 'quantity');
    stockInvalid(fn () => $this->stock->adjustTo($this->material, 400, today(), 'Sama', $this->manager), 'quantity');
    stockInvalid(fn () => $this->stock->adjustTo($this->material, 300, today()->addDay(), 'Besok', $this->manager), 'date');

    expect((float) $this->material->fresh()->stock_quantity)->toBe(400.0)
        ->and(MaterialMovement::query()->count())->toBe(1);
});

it('refuses a movement that would take the stock below zero and names the shortage', function (): void {
    $this->stock->receive($this->material, 100, today(), null, $this->manager);

    stockInvalid(
        fn () => DB::transaction(fn () => $this->stock->move($this->material, MovementType::Usage, -130.5, today(), null, 'Uji', $this->manager)),
        'stock',
        'Stok Kulit sintetis tidak cukup: dibutuhkan 130,5 meter, tersedia 100 meter, kurang 30,5 meter.',
    );

    expect((float) $this->material->fresh()->stock_quantity)->toBe(100.0)
        ->and(MaterialMovement::query()->count())->toBe(1);
});

it('lets only the production manager record receipts and stock taking', function (): void {
    foreach ([User::factory()->admin()->create(), User::factory()->supervisor()->create(), User::factory()->leader()->create()] as $user) {
        expect(fn () => $this->stock->receive($this->material, 5, today(), null, $user))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->stock->adjustTo($this->material, 5, today(), 'Uji', $user))->toThrow(AuthorizationException::class);
    }

    expect(MaterialMovement::query()->count())->toBe(0);
});

it('formats quantities without trailing zeros', function (): void {
    expect(MaterialStock::format(25.0))->toBe('25')
        ->and(MaterialStock::format(0.35))->toBe('0,35')
        ->and(MaterialStock::format(1250.0))->toBe('1.250')
        ->and(MaterialStock::format(1250.5))->toBe('1.250,5');
});
