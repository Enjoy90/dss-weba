<?php

use App\Enums\OrderStatus;
use App\Filament\Pages\SystemSettingsPage;
use App\Filament\Resources\Customers\Pages\ManageCustomers;
use App\Models\ActivityLog;
use App\Models\Criterion;
use App\Models\Customer;
use App\Models\ProductionOrder;
use App\Models\Setting;
use App\Models\User;
use App\Services\AssessmentResolver;
use App\Services\Customers\CustomerCategories;
use App\Services\Customers\CustomerCategoryWriter;
use App\Services\Settings\SystemSettings;
use Database\Seeders\CriteriaSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    $this->manager = User::factory()->manager()->create();
    $this->leader = User::factory()->leader()->create();
});

/**
 * Gives a customer a number of orders that add up to the given pairs, entered a few days ago.
 */
function customerHistory(Customer $customer, int $orders, int $pairs, OrderStatus $status = OrderStatus::Done, int $daysAgo = 30): void
{
    foreach (range(1, $orders) as $index) {
        ProductionOrder::factory()->for($customer)->create([
            'quantity' => intdiv($pairs, $orders) + ($index === 1 ? $pairs % $orders : 0),
            'status' => $status,
            'order_date' => today()->subDays($daysAgo),
            'deadline_date' => today()->subDays($daysAgo)->addDays(20),
        ]);
    }
}

describe('scores and category', function (): void {
    it('scores each measure against the limits of the PRD', function (): void {
        $orders = CustomerCategories::DEFAULT_LIMITS['orders'];
        $pairs = CustomerCategories::DEFAULT_LIMITS['pairs'];

        expect(CustomerCategories::scoreOf(0, $orders))->toBe(1)
            ->and(CustomerCategories::scoreOf(1, $orders))->toBe(1)
            ->and(CustomerCategories::scoreOf(2, $orders))->toBe(2)
            ->and(CustomerCategories::scoreOf(3, $orders))->toBe(2)
            ->and(CustomerCategories::scoreOf(4, $orders))->toBe(3)
            ->and(CustomerCategories::scoreOf(7, $orders))->toBe(3)
            ->and(CustomerCategories::scoreOf(8, $orders))->toBe(4)
            ->and(CustomerCategories::scoreOf(11, $orders))->toBe(4)
            ->and(CustomerCategories::scoreOf(12, $orders))->toBe(5)
            ->and(CustomerCategories::scoreOf(999, $pairs))->toBe(1)
            ->and(CustomerCategories::scoreOf(1000, $pairs))->toBe(2)
            ->and(CustomerCategories::scoreOf(4999, $pairs))->toBe(2)
            ->and(CustomerCategories::scoreOf(5000, $pairs))->toBe(3)
            ->and(CustomerCategories::scoreOf(10000, $pairs))->toBe(4)
            ->and(CustomerCategories::scoreOf(19999, $pairs))->toBe(4)
            ->and(CustomerCategories::scoreOf(20000, $pairs))->toBe(5);
    });

    it('averages the two scores and rounds half up', function (): void {
        expect(CustomerCategories::averageOf(4, 4))->toBe(4)
            ->and(CustomerCategories::averageOf(2, 3))->toBe(3)
            ->and(CustomerCategories::averageOf(1, 2))->toBe(2)
            ->and(CustomerCategories::averageOf(5, 4))->toBe(5)
            ->and(CustomerCategories::averageOf(1, 1))->toBe(1);
    });

    it('gives the PRD examples: 9 orders and 14.500 pairs is category 4, 3 orders and 6.200 pairs is category 3', function (): void {
        $p = Customer::factory()->calculated()->create();
        $q = Customer::factory()->calculated()->create();
        customerHistory($p, 9, 14500);
        customerHistory($q, 3, 6200);

        $categories = CustomerCategories::make();

        expect($categories->for($p)->calculated)->toBe(4)
            ->and($categories->for($p)->orderScore)->toBe(4)
            ->and($categories->for($p)->pairScore)->toBe(4)
            ->and($categories->for($q)->orderScore)->toBe(2)
            ->and($categories->for($q)->pairScore)->toBe(3)
            ->and($categories->for($q)->calculated)->toBe(3);
    });

    it('leaves out canceled orders and orders older than twelve months', function (): void {
        $customer = Customer::factory()->calculated()->create();
        customerHistory($customer, 2, 1000);
        customerHistory($customer, 5, 5000, OrderStatus::Canceled);
        customerHistory($customer, 5, 5000, OrderStatus::Done, 400);

        $category = CustomerCategories::make()->for($customer);

        expect($category->orders)->toBe(2)
            ->and($category->pairs)->toBe(1000)
            ->and($category->calculated)->toBe(2);
    });

    it('counts the open orders too and reads a customer with no history as category 1', function (): void {
        $busy = Customer::factory()->calculated()->create();
        $new = Customer::factory()->calculated()->create();
        customerHistory($busy, 4, 6000, OrderStatus::Queued, 2);

        $categories = CustomerCategories::make();

        expect($categories->for($busy)->orders)->toBe(4)
            ->and($categories->for($busy)->calculated)->toBe(3)
            ->and($categories->for($new)->calculated)->toBe(1);
    });

    it('follows the limits in the settings', function (): void {
        $customer = Customer::factory()->calculated()->create();
        customerHistory($customer, 3, 3000);

        expect(CustomerCategories::make()->for($customer)->calculated)->toBe(2);

        Setting::put('category_orders_4', 3);
        Setting::put('category_orders_5', 6);
        Setting::put('category_pairs_4', 3000);
        Setting::put('category_pairs_5', 9000);

        expect(CustomerCategories::make()->for($customer)->calculated)->toBe(4);
    });
});

describe('criterion C2', function (): void {
    it('takes the category from the history and changes it when an order is canceled', function (): void {
        $this->seed(CriteriaSeeder::class);
        $c2 = Criterion::query()->where('code', 'C2')->firstOrFail();
        $customer = Customer::factory()->calculated()->create();
        customerHistory($customer, 8, 12000);
        $open = ProductionOrder::factory()->for($customer)->create(['status' => OrderStatus::Queued, 'quantity' => 100]);

        $value = fn (): float => (float) AssessmentResolver::make()->resolve($open->fresh(['customer', 'assessments']), $c2, collect())->raw;

        expect($value())->toBe(4.0);

        ProductionOrder::query()->where('customer_id', $customer->id)->where('status', OrderStatus::Done->value)->limit(5)->get()
            ->each(fn (ProductionOrder $order) => $order->update(['status' => OrderStatus::Canceled]));

        expect($value())->toBe(3.0);
    });

    it('uses the override of the customer instead of the calculated category', function (): void {
        $this->seed(CriteriaSeeder::class);
        $c2 = Criterion::query()->where('code', 'C2')->firstOrFail();
        $customer = Customer::factory()->calculated()->create();
        $order = ProductionOrder::factory()->for($customer)->create();

        app(CustomerCategoryWriter::class)->override($customer, 5, 'Pelanggan strategis', $this->manager);

        expect((float) AssessmentResolver::make()->resolve($order->fresh(['customer', 'assessments']), $c2, collect())->raw)->toBe(5.0);
    });
});

describe('override', function (): void {
    it('lets the manager and the leader override with a reason and restore, and logs both', function (): void {
        foreach ([$this->manager, $this->leader] as $user) {
            $customer = Customer::factory()->calculated()->create();

            app(CustomerCategoryWriter::class)->override($customer, 5, 'Kontrak tahunan baru', $user);

            expect($customer->fresh()->urgency_level)->toBe(5)
                ->and($customer->fresh()->urgency_reason)->toBe('Kontrak tahunan baru')
                ->and($customer->fresh()->urgency_set_by)->toBe($user->id);

            app(CustomerCategoryWriter::class)->restore($customer, $user);

            expect($customer->fresh()->urgency_level)->toBeNull()
                ->and($customer->fresh()->urgency_reason)->toBeNull();
        }

        expect(ActivityLog::query()->where('action', 'customer.category_overridden')->count())->toBe(2)
            ->and(ActivityLog::query()->where('action', 'customer.category_restored')->count())->toBe(2);
    });

    it('refuses an override without a reason, outside 1 to 5, or from another role', function (): void {
        $customer = Customer::factory()->calculated()->create();
        $writer = app(CustomerCategoryWriter::class);

        expect(fn () => $writer->override($customer, 5, '  ', $this->manager))->toThrow(ValidationException::class)
            ->and(fn () => $writer->override($customer, 6, 'Alasan', $this->manager))->toThrow(ValidationException::class)
            ->and(fn () => $writer->override($customer, 0, 'Alasan', $this->manager))->toThrow(ValidationException::class)
            ->and(fn () => $writer->restore($customer, $this->manager))->toThrow(ValidationException::class);

        foreach ([User::factory()->admin()->create(), User::factory()->supervisor()->create()] as $user) {
            expect(fn () => $writer->override($customer, 5, 'Alasan', $user))->toThrow(AuthorizationException::class);
        }

        expect($customer->fresh()->urgency_level)->toBeNull();
    });
});

describe('customer page', function (): void {
    it('shows the category, the history of twelve months and the override marker', function (): void {
        $customer = Customer::factory()->calculated()->create();
        $overridden = Customer::factory()->urgency(5)->create();
        customerHistory($customer, 9, 14500);
        $this->actingAs($this->manager);

        Livewire::test(ManageCustomers::class)
            ->assertTableColumnStateSet('category', '4 - Tetap', $customer)
            ->assertTableColumnStateSet('orders_12m', '9', $customer)
            ->assertTableColumnHasDescription('orders_12m', '14.500 pasang', $customer)
            ->assertTableColumnHasDescription('category', 'Dari riwayat order', $customer)
            ->assertTableColumnStateSet('category', '5 - Utama', $overridden)
            ->assertTableColumnHasDescription('category', 'Ditimpa: Dipasang untuk uji', $overridden);
    });

    it('has no field to type the category and overrides it from the action', function (): void {
        $customer = Customer::factory()->calculated()->create();
        $this->actingAs($this->manager);

        Livewire::test(ManageCustomers::class)
            ->callAction(TestAction::make('overrideCategory')->table($customer), ['level' => 5, 'reason' => ''])
            ->assertHasFormErrors(['reason']);

        Livewire::test(ManageCustomers::class)
            ->callAction(TestAction::make('overrideCategory')->table($customer), ['level' => 5, 'reason' => 'Pelanggan strategis'])
            ->assertHasNoFormErrors();

        expect($customer->fresh()->urgency_level)->toBe(5);

        Livewire::test(ManageCustomers::class)->callAction(TestAction::make('restoreCategory')->table($customer));

        expect($customer->fresh()->urgency_level)->toBeNull();
    });

    it('creates a customer without a category', function (): void {
        $this->actingAs($this->manager);

        Livewire::test(ManageCustomers::class)
            ->callAction('create', ['code' => 'PLG-NEW', 'name' => 'Pelanggan Baru', 'is_active' => true])
            ->assertHasNoFormErrors();

        expect(Customer::query()->where('code', 'PLG-NEW')->first()->urgency_level)->toBeNull();
    });

    it('hides the override actions from admin and supervisor', function (): void {
        $customer = Customer::factory()->urgency(3)->create();

        foreach ([User::factory()->admin()->create(), User::factory()->supervisor()->create()] as $user) {
            $this->actingAs($user);

            Livewire::test(ManageCustomers::class)
                ->assertActionHidden(TestAction::make('overrideCategory')->table($customer))
                ->assertActionHidden(TestAction::make('restoreCategory')->table($customer));
        }

        $this->actingAs($this->leader);

        Livewire::test(ManageCustomers::class)
            ->assertActionVisible(TestAction::make('overrideCategory')->table($customer))
            ->assertActionVisible(TestAction::make('restoreCategory')->table($customer));
    });
});

describe('limits in the settings', function (): void {
    it('saves the limits for the leader and refuses limits that do not rise', function (): void {
        SystemSettings::save(['category_orders_5' => 15, 'category_orders_4' => 10, 'category_orders_3' => 5, 'category_orders_2' => 2], $this->leader);

        expect(CustomerCategories::limits()['orders'])->toBe([5 => 15, 4 => 10, 3 => 5, 2 => 2]);

        expect(fn () => SystemSettings::save(['category_pairs_5' => 100, 'category_pairs_4' => 100], $this->leader))->toThrow(ValidationException::class)
            ->and(fn () => SystemSettings::save(['category_orders_2' => 0], $this->leader))->toThrow(ValidationException::class)
            ->and(fn () => SystemSettings::save(['category_orders_2' => 3], $this->manager))->toThrow(AuthorizationException::class);
    });

    it('shows the limits on the settings page', function (): void {
        $this->actingAs($this->leader);

        Livewire::test(SystemSettingsPage::class)
            ->assertSee('Kategori pelanggan')
            ->assertFormSet(['category_orders_5' => 12, 'category_pairs_5' => 20000]);
    });
});
