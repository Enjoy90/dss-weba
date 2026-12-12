<?php

use App\Enums\OrderStatus;
use App\Filament\Resources\ProductionOrders\Pages\EditProductionOrder;
use App\Filament\Resources\ProductionOrders\Pages\ListProductionOrders;
use App\Filament\Resources\ProductionOrders\Pages\ViewProductionOrder;
use App\Models\ActivityLog;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Services\OrderPauser;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    $this->order = ProductionOrder::factory()->create(['quantity' => 100]);
});

it('lets the manager and the supervisor pause an order from the list with a reason', function (): void {
    foreach ([User::factory()->manager()->create(), User::factory()->supervisor()->create()] as $user) {
        $order = ProductionOrder::factory()->create();
        $this->actingAs($user);

        Livewire::test(ListProductionOrders::class)
            ->callAction(TestAction::make('pauseOrder')->table($order), ['reason' => 'Menunggu kulit dari pemasok'])
            ->assertHasNoFormErrors();

        expect($order->fresh()->status)->toBe(OrderStatus::Paused)
            ->and($order->fresh()->pause_reason)->toBe('Menunggu kulit dari pemasok')
            ->and($order->fresh()->paused_by)->toBe($user->id);
    }

    expect(ActivityLog::query()->where('action', 'order.paused')->count())->toBe(2);
});

it('refuses to pause without a reason', function (): void {
    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ListProductionOrders::class)
        ->callAction(TestAction::make('pauseOrder')->table($this->order), ['reason' => ''])
        ->assertHasFormErrors(['reason' => 'required']);

    expect($this->order->fresh()->status)->toBe(OrderStatus::Queued);
});

it('hides pause and resume from admin and leader and shows them to manager and supervisor', function (): void {
    foreach ([User::factory()->admin()->create(), User::factory()->leader()->create()] as $user) {
        $this->actingAs($user);

        Livewire::test(ListProductionOrders::class)->assertActionHidden(TestAction::make('pauseOrder')->table($this->order));
        Livewire::test(ViewProductionOrder::class, ['record' => $this->order->getRouteKey()])->assertActionHidden('pauseOrder');
    }

    foreach ([User::factory()->manager()->create(), User::factory()->supervisor()->create()] as $user) {
        $this->actingAs($user);

        Livewire::test(ListProductionOrders::class)->assertActionVisible(TestAction::make('pauseOrder')->table($this->order))
            ->assertActionHidden(TestAction::make('resumeOrder')->table($this->order));
    }
});

it('pauses and resumes from the order page and shows the reason while paused', function (): void {
    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewProductionOrder::class, ['record' => $this->order->getRouteKey()])
        ->callAction('pauseOrder', ['reason' => 'Mesin inject rusak'])
        ->assertHasNoFormErrors()
        ->assertSee('Mesin inject rusak')
        ->assertSee('Penundaan')
        ->assertActionHidden('pauseOrder')
        ->assertActionVisible('resumeOrder');

    Livewire::test(ViewProductionOrder::class, ['record' => $this->order->getRouteKey()])
        ->callAction('resumeOrder', ['to' => OrderStatus::Queued->value]);

    expect($this->order->fresh()->status)->toBe(OrderStatus::Queued)
        ->and($this->order->fresh()->pause_reason)->toBeNull();
});

it('offers Dikerjakan as the default when an order that had output is resumed', function (): void {
    $worked = ProductionOrder::factory()->inProgress()->create();
    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewProductionOrder::class, ['record' => $worked->getRouteKey()])
        ->callAction('pauseOrder', ['reason' => 'Libur pabrik']);

    Livewire::test(ViewProductionOrder::class, ['record' => $worked->getRouteKey()])
        ->callAction('resumeOrder', ['to' => OrderStatus::InProgress->value]);

    expect($worked->fresh()->status)->toBe(OrderStatus::InProgress);
});

it('keeps Ditunda out of the status choices and out of reach of the status form', function (): void {
    $this->actingAs(User::factory()->manager()->create());
    $paused = ProductionOrder::factory()->create();
    app(OrderPauser::class)->pause($paused, auth()->user(), 'Menunggu bahan');

    Livewire::test(ListProductionOrders::class)
        ->assertActionVisible(TestAction::make('changeStatus')->table($this->order))
        ->assertActionHidden(TestAction::make('changeStatus')->table($paused));

    Livewire::test(EditProductionOrder::class, ['record' => $paused->getRouteKey()])
        ->assertFormFieldIsDisabled('status');

    Livewire::test(EditProductionOrder::class, ['record' => $this->order->getRouteKey()])
        ->assertFormFieldIsEnabled('status')
        ->fillForm(['status' => OrderStatus::Paused->value])
        ->call('save')
        ->assertHasFormErrors(['status']);

    expect($this->order->fresh()->status)->toBe(OrderStatus::Queued);
});
