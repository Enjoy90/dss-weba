<?php

require_once __DIR__.'/ProductionWorld.php';

use App\Enums\OrderStatus;
use App\Filament\Pages\AssessmentMatrix;
use App\Filament\Pages\DailyOutput;
use App\Filament\Resources\Materials\MaterialResource;
use App\Filament\Resources\Materials\Pages\ManageMaterials;
use App\Filament\Resources\Materials\Pages\ViewMaterial;
use App\Filament\Resources\Materials\RelationManagers\MovementsRelationManager;
use App\Filament\Resources\ProductionOrders\Pages\ViewProductionOrder;
use App\Filament\Resources\ProductionOrders\RelationManagers\OutputsRelationManager;
use App\Filament\Resources\Products\Pages\ManageProducts;
use App\Models\Criterion;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionOutput;
use App\Models\User;
use App\Services\OrderPauser;
use App\Services\Production\OutputRecorder;
use Database\Seeders\CriteriaSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    $this->seed(CriteriaSeeder::class);
    $this->world = buildProductionWorld();
    $this->stages = $this->world['stages'];
    $this->materials = $this->world['materials'];
    $this->product = $this->world['product'];
    $this->manager = User::factory()->manager()->create();
    $this->supervisor = User::factory()->supervisor()->create();
    $this->admin = User::factory()->admin()->create();
    $this->leader = User::factory()->leader()->create();
    $this->order = worldOrder($this->product, 1200);
});

describe('materials page', function (): void {
    it('lists the materials with stock, need, and shortage for every role', function (): void {
        foreach ([$this->admin, $this->manager, $this->supervisor, $this->leader] as $user) {
            $this->actingAs($user);

            Livewire::test(ManageMaterials::class)
                ->assertOk()
                ->assertCanSeeTableRecords(Material::all())
                ->assertSee('Kulit sintetis');
        }

        $this->actingAs($this->manager);

        Livewire::test(ManageMaterials::class)
            ->assertTableColumnStateSet('shortage', '-', $this->materials['KULIT'])
            ->assertTableColumnStateSet('condition', 'Cukup', $this->materials['KULIT']);
    });

    it('flags a material that the open orders need more of than the stock', function (): void {
        $this->materials['PU']->forceFill(['stock_quantity' => 100])->save();
        $this->actingAs($this->manager);

        Livewire::test(ManageMaterials::class)
            ->assertTableColumnStateSet('condition', 'Kurang untuk order', $this->materials['PU'])
            ->assertTableColumnStateSet('shortage', '320 kg', $this->materials['PU']);
    });

    it('lets admin and manager add a material and keeps the stock out of the form', function (): void {
        foreach ([$this->admin, $this->manager] as $user) {
            $this->actingAs($user);

            Livewire::test(ManageMaterials::class)
                ->callAction('create', ['code' => 'ZIP'.$user->id, 'name' => 'Resleting '.$user->id, 'unit' => 'buah', 'lead_time_days' => 6, 'minimum_stock' => 10, 'is_active' => true])
                ->assertHasNoFormErrors();
        }

        expect(Material::query()->where('code', 'ZIP'.$this->manager->id)->first()->stock_quantity)->toBe('0.0000');

        $this->actingAs($this->manager);

        Livewire::test(ManageMaterials::class)
            ->callAction('create', ['code' => 'KULIT', 'name' => 'Kembar', 'unit' => 'm', 'lead_time_days' => 1])
            ->assertHasFormErrors(['code']);

        Livewire::test(ManageMaterials::class)
            ->callAction('create', ['code' => 'NEG', 'name' => 'Negatif', 'unit' => 'm', 'lead_time_days' => -1])
            ->assertHasFormErrors(['lead_time_days']);

        foreach ([$this->supervisor, $this->leader] as $user) {
            $this->actingAs($user);

            Livewire::test(ManageMaterials::class)->assertActionHidden('create');
        }
    });

    it('lets only the manager receive stock and take stock', function (): void {
        $material = $this->materials['KULIT'];

        $this->actingAs($this->manager);

        Livewire::test(ManageMaterials::class)
            ->callAction(TestAction::make('receive')->table($material), ['date' => today()->toDateString(), 'quantity' => 100, 'reason' => 'Surat jalan 12'])
            ->assertHasNoFormErrors();

        expect((float) $material->fresh()->stock_quantity)->toBe(500.0);

        Livewire::test(ManageMaterials::class)
            ->callAction(TestAction::make('adjust')->table($material), ['date' => today()->toDateString(), 'quantity' => 480, 'reason' => 'Selisih hitung gudang'])
            ->assertHasNoFormErrors();

        expect((float) $material->fresh()->stock_quantity)->toBe(480.0);

        foreach ([$this->admin, $this->supervisor, $this->leader] as $user) {
            $this->actingAs($user);

            Livewire::test(ManageMaterials::class)
                ->assertActionHidden(TestAction::make('receive')->table($material))
                ->assertActionHidden(TestAction::make('adjust')->table($material));
        }
    });

    it('refuses stock taking without a reason and a receipt of zero', function (): void {
        $material = $this->materials['KULIT'];
        $this->actingAs($this->manager);

        Livewire::test(ManageMaterials::class)
            ->callAction(TestAction::make('adjust')->table($material), ['date' => today()->toDateString(), 'quantity' => 10, 'reason' => ''])
            ->assertHasFormErrors(['reason']);

        Livewire::test(ManageMaterials::class)
            ->callAction(TestAction::make('receive')->table($material), ['date' => today()->toDateString(), 'quantity' => 0])
            ->assertHasFormErrors(['quantity']);

        expect((float) $material->fresh()->stock_quantity)->toBe(400.0);
    });

    it('shows the detail page with the demand per order and the movement history', function (): void {
        $this->actingAs($this->manager);
        app(OutputRecorder::class)->record($this->order, $this->stages['STI'], today(), 100, null, $this->supervisor);

        Livewire::test(ViewMaterial::class, ['record' => $this->materials['KULIT']->getRouteKey()])
            ->assertOk()
            ->assertSee($this->order->number)
            ->assertSee('Kebutuhan order terbuka');

        Livewire::test(MovementsRelationManager::class, ['ownerRecord' => $this->materials['KULIT'], 'pageClass' => ViewMaterial::class])
            ->assertCanSeeTableRecords($this->materials['KULIT']->movements)
            ->assertSee('Pemakaian')
            ->assertSee($this->order->number);

        $this->get(MaterialResource::getUrl('index'))->assertOk();
    });
});

describe('list of materials of a product', function (): void {
    it('saves the list from the product action and rejects a duplicate line', function (): void {
        $product = Product::factory()->create();
        $this->actingAs($this->manager);

        $line = fn (string $material, string $stage, float $quantity): array => [
            'material_id' => $this->materials[$material]->id, 'production_stage_id' => $this->stages[$stage]->id, 'quantity_per_unit' => $quantity,
        ];

        Livewire::test(ManageProducts::class)
            ->callAction(TestAction::make('materials')->table($product), ['lines' => [$line('KULIT', 'STI', 0.3), $line('PU', 'INJ', 0.4)]])
            ->assertHasNoFormErrors();

        expect($product->materialLines()->count())->toBe(2)
            ->and($product->hasMaterialList())->toBeTrue();

        Livewire::test(ManageProducts::class)
            ->callAction(TestAction::make('materials')->table($product), ['lines' => [$line('KULIT', 'STI', 0.3), $line('KULIT', 'STI', 0.5)]])
            ->assertNotified('Daftar bahan tidak disimpan');

        expect($product->materialLines()->count())->toBe(2);
    });

    it('shows whether a product has its materials and hides the action from other roles', function (): void {
        $bare = Product::factory()->create();
        $this->actingAs($this->manager);

        Livewire::test(ManageProducts::class)
            ->assertTableColumnStateSet('completeness', ['Waktu baku lengkap', 'Daftar bahan ada'], $this->product)
            ->assertTableColumnStateSet('completeness', ['Waktu baku belum lengkap', 'Daftar bahan belum ada'], $bare);

        foreach ([$this->supervisor, $this->leader] as $user) {
            $this->actingAs($user);

            Livewire::test(ManageProducts::class)->assertActionHidden(TestAction::make('materials')->table($this->product));
        }
    });
});

describe('daily output page', function (): void {
    it('shows the unfinished orders with their progress per step to every role', function (): void {
        app(OutputRecorder::class)->record($this->order, $this->stages['STI'], today(), 300, null, $this->supervisor);
        $done = worldOrder($this->product, 100, ['status' => OrderStatus::Done]);

        foreach ([$this->admin, $this->manager, $this->supervisor, $this->leader] as $user) {
            $this->actingAs($user);

            Livewire::test(DailyOutput::class)
                ->assertOk()
                ->assertCanSeeTableRecords([$this->order])
                ->assertCanNotSeeTableRecords([$done])
                ->assertTableColumnStateSet('stage_'.$this->stages['STI']->id, '300 / 1200', $this->order)
                ->assertTableColumnStateSet('stage_'.$this->stages['FIN']->id, '0 / 1200', $this->order);
        }
    });

    it('records several steps of a day at once and moves the order and the stock', function (): void {
        $this->actingAs($this->supervisor);

        Livewire::test(DailyOutput::class)
            ->callAction(TestAction::make('record')->table($this->order), [
                'date' => today()->toDateString(),
                'quantities' => [$this->stages['STI']->id => 200, $this->stages['STR']->id => 150],
                'notes' => 'Shift pagi',
            ])
            ->assertHasNoFormErrors();

        expect(ProductionOutput::count())->toBe(2)
            ->and($this->order->fresh()->status)->toBe(OrderStatus::InProgress)
            ->and((float) $this->materials['KULIT']->fresh()->stock_quantity)->toBe(350.0)
            ->and((float) $this->materials['INSOLE']->fresh()->stock_quantity)->toBe(850.0);
    });

    it('writes nothing when one step of the day breaks a rule', function (): void {
        $this->actingAs($this->supervisor);

        Livewire::test(DailyOutput::class)
            ->callAction(TestAction::make('record')->table($this->order), [
                'date' => today()->toDateString(),
                'quantities' => [$this->stages['STI']->id => 100, $this->stages['STR']->id => 150],
            ])
            ->assertNotified('Hasil tidak disimpan');

        expect(ProductionOutput::count())->toBe(0)
            ->and((float) $this->materials['KULIT']->fresh()->stock_quantity)->toBe(400.0)
            ->and($this->order->fresh()->status)->toBe(OrderStatus::Queued);
    });

    it('asks for at least one step', function (): void {
        $this->actingAs($this->manager);

        Livewire::test(DailyOutput::class)
            ->callAction(TestAction::make('record')->table($this->order), ['date' => today()->toDateString(), 'quantities' => [$this->stages['STI']->id => 0]])
            ->assertNotified('Hasil tidak disimpan');

        expect(ProductionOutput::count())->toBe(0);
    });

    it('hides the record action from admin and leader and for a paused or finished order', function (): void {
        $paused = worldOrder($this->product, 100);
        app(OrderPauser::class)->pause($paused, $this->manager, 'Menunggu bahan');

        foreach ([$this->admin, $this->leader] as $user) {
            $this->actingAs($user);

            Livewire::test(DailyOutput::class)->assertActionHidden(TestAction::make('record')->table($this->order));
        }

        $this->actingAs($this->supervisor);

        Livewire::test(DailyOutput::class)
            ->assertCanSeeTableRecords([$paused])
            ->assertActionHidden(TestAction::make('record')->table($paused))
            ->assertActionVisible(TestAction::make('record')->table($this->order));
    });
});

describe('output on the order detail page', function (): void {
    it('lets the supervisor correct and remove a record and puts the stock back', function (): void {
        $output = app(OutputRecorder::class)->record($this->order, $this->stages['STI'], today(), 200, null, $this->supervisor);
        $this->actingAs($this->supervisor);

        $page = fn () => Livewire::test(OutputsRelationManager::class, ['ownerRecord' => $this->order->fresh(), 'pageClass' => ViewProductionOrder::class]);

        $page()->assertCanSeeTableRecords([$output])
            ->callAction(TestAction::make('correct')->table($output), ['quantity' => 100, 'notes' => 'Salah hitung'])
            ->assertHasNoFormErrors();

        expect($output->fresh()->quantity)->toBe(100)
            ->and((float) $this->materials['KULIT']->fresh()->stock_quantity)->toBe(375.0);

        $page()->callAction(TestAction::make('remove')->table($output));

        expect(ProductionOutput::count())->toBe(0)
            ->and((float) $this->materials['KULIT']->fresh()->stock_quantity)->toBe(400.0);
    });

    it('hides the change actions for the leader and once the order is finished', function (): void {
        $output = app(OutputRecorder::class)->record($this->order, $this->stages['STI'], today(), 200, null, $this->supervisor);

        $this->actingAs($this->leader);

        Livewire::test(OutputsRelationManager::class, ['ownerRecord' => $this->order->fresh(), 'pageClass' => ViewProductionOrder::class])
            ->assertActionHidden(TestAction::make('correct')->table($output))
            ->assertActionHidden(TestAction::make('remove')->table($output));

        $this->order->forceFill(['status' => OrderStatus::Done])->saveQuietly();
        $this->actingAs($this->supervisor);

        Livewire::test(OutputsRelationManager::class, ['ownerRecord' => $this->order->fresh(), 'pageClass' => ViewProductionOrder::class])
            ->assertActionHidden(TestAction::make('correct')->table($output));
    });
});

describe('assessment matrix', function (): void {
    it('explains C3, C4, and C5 in a read-only window and never offers to type them', function (): void {
        app(OutputRecorder::class)->record($this->order, $this->stages['STI'], today(), 300, null, $this->supervisor);
        $this->actingAs($this->manager);
        $criteria = Criterion::query()->get()->keyBy('code');

        $test = Livewire::test(AssessmentMatrix::class);

        foreach (['C3' => 'Kulit sintetis', 'C4' => 'Stitching', 'C5' => 'Stitching'] as $code => $expected) {
            $test->mountAction(TestAction::make('detail_'.$criteria[$code]->id)->table($this->order))
                ->assertMountedActionModalSee($expected)
                ->unmountAction();
        }

        $test->assertTableColumnStateSet('c_'.$criteria['C5']->id, '9,43%', $this->order);
    });

    it('says a value cannot be worked out when the product has no list of materials', function (): void {
        $bare = Product::factory()->create();
        $order = worldOrder($bare, 100);
        $criteria = Criterion::query()->get()->keyBy('code');
        $this->actingAs($this->manager);

        Livewire::test(AssessmentMatrix::class)
            ->assertTableColumnStateSet('c_'.$criteria['C3']->id, 'Belum bisa dihitung', $order)
            ->assertTableColumnHasDescription('c_'.$criteria['C3']->id, 'Skala 1, belum bisa dihitung', $order);
    });
});
