<?php

use App\Enums\LockType;
use App\Enums\MovementType;
use App\Enums\OrderStatus;
use App\Filament\Resources\ProductionOrders\Pages\ListProductionOrders;
use App\Models\Customer;
use App\Models\Material;
use App\Models\MaterialMovement;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOutput;
use App\Models\ProductionStage;
use App\Models\ProductMaterial;
use App\Models\ProductStageTime;
use App\Models\StageAttendance;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoMasterSeeder;
use Database\Seeders\DemoUserSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(DatabaseSeeder::class);
});

it('seeds four demo accounts, five customers, four products and 36 orders (25 current and 11 history)', function (): void {
    expect(User::count())->toBe(4)
        ->and(Customer::count())->toBe(5)
        ->and(Product::count())->toBe(4)
        ->and(ProductionOrder::count())->toBe(36)
        ->and(ProductionOrder::query()->where('number', 'like', 'RIW-%')->count())->toBe(11);
});

it('can be seeded twice without duplicating master data', function (): void {
    $this->seed(DemoUserSeeder::class);
    $this->seed(DemoMasterSeeder::class);

    expect(User::count())->toBe(4)
        ->and(Customer::count())->toBe(5)
        ->and(Product::count())->toBe(4);
});

it('covers every order situation the next phases need', function (): void {
    expect(ProductionOrder::query()->where('status', OrderStatus::Done)->count())->toBe(14)
        ->and(ProductionOrder::query()->where('status', OrderStatus::Canceled)->count())->toBe(1)
        ->and(ProductionOrder::query()->where('status', OrderStatus::InProgress)->count())->toBe(6)
        ->and(ProductionOrder::query()->late()->count())->toBeGreaterThanOrEqual(3)
        ->and(ProductionOrder::query()->nearDeadline()->count())->toBeGreaterThanOrEqual(2);
});

it('includes queued orders that have waited longer than seven days with far deadlines', function (): void {
    $longWaiting = ProductionOrder::query()
        ->where('status', OrderStatus::Queued)
        ->whereDate('order_date', '<=', today()->subDays(8))
        ->whereDate('deadline_date', '>=', today()->addDays(14))
        ->count();

    expect($longWaiting)->toBeGreaterThanOrEqual(3);
});

it('locks orders in progress automatically and has one manual lock with a reason', function (): void {
    $inProgress = ProductionOrder::query()->where('status', OrderStatus::InProgress)->get();

    expect($inProgress->every(fn (ProductionOrder $order): bool => $order->lock_type === LockType::Auto))->toBeTrue();

    $manual = ProductionOrder::query()->where('lock_type', LockType::Manual)->get();

    expect($manual)->toHaveCount(1)
        ->and($manual->first()->lock_reason)->not->toBeEmpty()
        ->and($manual->first()->locker->email)->toBe('pimpinan@spk.test');
});

it('renders every Phase 2 page with data for every role', function (): void {
    $order = ProductionOrder::query()->firstOrFail();

    foreach (User::all() as $user) {
        $this->flushSession();
        $this->actingAs($user);

        foreach (['/admin/production-orders', "/admin/production-orders/{$order->getRouteKey()}", '/admin/customers', '/admin/products'] as $path) {
            $this->get($path)->assertOk();
        }
    }
});

it('shows seeded customers and products in their lists', function (): void {
    $this->actingAs(User::query()->where('email', 'manajer@spk.test')->firstOrFail());

    $this->get('/admin/customers')->assertSee('PT Langkah Mandiri');
    $this->get('/admin/products')->assertSee('Sepatu Pantofel Pria');
    $number = 'ORD-'.today()->format('Y').'-0001';

    Livewire::test(ListProductionOrders::class)
        ->searchTable($number)
        ->assertCanSeeTableRecords(ProductionOrder::query()->where('number', $number)->get());
});

it('seeds the production data so the production pages are never empty', function (): void {
    expect(ProductionStage::count())->toBe(5)
        ->and(StageAttendance::count())->toBe(70)
        ->and(ProductStageTime::count())->toBe(20)
        ->and(Material::count())->toBe(8)
        ->and(ProductMaterial::count())->toBeGreaterThan(10)
        ->and(ProductionOutput::count())->toBeGreaterThan(20)
        ->and(MaterialMovement::query()->where('type', MovementType::Usage)->count())->toBeGreaterThan(10)
        ->and(Material::query()->where('stock_quantity', '<', 0)->count())->toBe(0);
});

it('keeps the finished orders and the orders in progress in line with their recorded output', function (): void {
    $done = ProductionOrder::query()->where('status', OrderStatus::Done)->get();
    $working = ProductionOrder::query()->where('status', OrderStatus::InProgress)->get();

    expect($done->every(fn (ProductionOrder $order): bool => $order->completed_quantity === $order->quantity))->toBeTrue()
        ->and($working->every(fn (ProductionOrder $order): bool => $order->completed_quantity < $order->quantity && $order->outputs()->exists()))->toBeTrue();
});

it('renders the production pages with data for every role', function (): void {
    $material = Material::query()->where('code', 'KLT-ASL')->firstOrFail();

    foreach (User::all() as $user) {
        $this->flushSession();
        $this->actingAs($user);

        foreach (['/admin/materials', "/admin/materials/{$material->getRouteKey()}", '/admin/hasil-harian', '/admin/production-stages', '/admin/stage-attendances'] as $path) {
            $this->get($path)->assertOk();
        }
    }

    $this->flushSession();
    $this->actingAs(User::query()->where('email', 'manajer@spk.test')->firstOrFail());

    $this->get('/admin/materials')->assertSee('Kulit asli sapi')->assertSee('Kurang untuk order');
    $this->get('/admin/hasil-harian')->assertSee('Stitching')->assertSee('ORD-'.today()->format('Y').'-0005');
});
