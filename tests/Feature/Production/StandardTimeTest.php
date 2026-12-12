<?php

use App\Filament\Resources\Products\Pages\ManageProducts;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\ProductionStage;
use App\Models\ProductStageTime;
use App\Models\User;
use App\Services\Production\StandardTimeWriter;
use Database\Seeders\ProductionStageSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    $this->seed(ProductionStageSeeder::class);
    $this->stages = ProductionStage::query()->ordered()->get()->keyBy('code');
    $this->manager = User::factory()->manager()->create();
    $this->product = Product::factory()->create(['code' => 'KTS-01']);
    $this->writer = app(StandardTimeWriter::class);
});

/**
 * Standard minutes keyed by stage id, from the company ranges: Stitching 20, Strobel 8, Assembling 12, Inject 5, Finishing 8.
 *
 * @param  array<string, float|int|string>  $override  by stage code
 * @return array<int, float|int|string>
 */
function standardMinutes(array $override = []): array
{
    $values = array_merge(['STI' => 20, 'STR' => 8, 'ASM' => 12, 'INJ' => 5, 'FIN' => 8], $override);

    return ProductionStage::query()->ordered()->get()->mapWithKeys(fn (ProductionStage $stage): array => [$stage->id => $values[$stage->code]])->all();
}

function timeInvalid(callable $call, string $key): void
{
    try {
        $call();
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($key);

        return;
    }

    throw new RuntimeException('Diharapkan ValidationException pada '.$key);
}

it('saves the standard time of every step and writes one log row', function (): void {
    $before = ActivityLog::query()->count();

    expect($this->writer->save($this->product, standardMinutes(), $this->manager))->toBe(5)
        ->and($this->product->stageTimes()->count())->toBe(5)
        ->and($this->product->totalStandardMinutes())->toBe(53.0)
        ->and($this->product->hasCompleteStageTimes())->toBeTrue()
        ->and(ActivityLog::query()->count())->toBe($before + 1);

    $log = ActivityLog::query()->where('action', 'product.stage_times_updated')->sole();

    expect($log->subject_id)->toBe($this->product->id)
        ->and($log->subjectLabel())->toBe('Produk KTS-01')
        ->and($log->old_values)->toBe(['STI' => null, 'STR' => null, 'ASM' => null, 'INJ' => null, 'FIN' => null])
        ->and($log->new_values)->toMatchArray(['STI' => 20, 'FIN' => 8])
        ->and($log->actionLabel())->toBe('Waktu baku produk diubah');
});

it('changes only the steps that differ and skips an unchanged save', function (): void {
    $this->writer->save($this->product, standardMinutes(), $this->manager);
    $before = ActivityLog::query()->count();

    expect($this->writer->save($this->product, standardMinutes(), $this->manager))->toBe(0)
        ->and(ActivityLog::query()->count())->toBe($before);

    expect($this->writer->save($this->product, standardMinutes(['STI' => '22.5', 'INJ' => 4]), $this->manager))->toBe(2)
        ->and($this->product->stageTimes()->count())->toBe(5)
        ->and(ProductStageTime::query()->where('production_stage_id', $this->stages['STI']->id)->value('minutes_per_unit'))->toEqual('22.50');

    $log = ActivityLog::query()->where('action', 'product.stage_times_updated')->latest('id')->first();

    expect($log->old_values)->toEqual(['STI' => 20, 'INJ' => 5])->and($log->new_values)->toEqual(['STI' => 22.5, 'INJ' => 4]);
});

it('requires every active step and accepts zero for a step the product skips', function (): void {
    $partial = standardMinutes();
    unset($partial[$this->stages['FIN']->id]);

    timeInvalid(fn () => $this->writer->save($this->product, $partial, $this->manager), 'minutes.'.$this->stages['FIN']->id);

    expect($this->product->stageTimes()->count())->toBe(0);

    $this->writer->save($this->product, standardMinutes(['STR' => 0]), $this->manager);

    expect($this->product->hasCompleteStageTimes())->toBeTrue()
        ->and($this->product->totalStandardMinutes())->toBe(45.0);
});

it('refuses a negative, huge, or non numeric time and an unknown step', function (): void {
    $id = $this->stages['STI']->id;

    timeInvalid(fn () => $this->writer->save($this->product, standardMinutes(['STI' => -1]), $this->manager), "minutes.{$id}");
    timeInvalid(fn () => $this->writer->save($this->product, standardMinutes(['STI' => 10000]), $this->manager), "minutes.{$id}");
    timeInvalid(fn () => $this->writer->save($this->product, standardMinutes(['STI' => 'abc']), $this->manager), "minutes.{$id}");
    timeInvalid(fn () => $this->writer->save($this->product, standardMinutes() + [999999 => 5], $this->manager), 'minutes.999999');

    expect($this->product->stageTimes()->count())->toBe(0)
        ->and(ActivityLog::query()->where('action', 'product.stage_times_updated')->count())->toBe(0);
});

it('lets only admin and manager save and refuses the rest', function (): void {
    foreach ([User::factory()->supervisor()->create(), User::factory()->leader()->create()] as $user) {
        expect(fn () => $this->writer->save($this->product, standardMinutes(), $user))->toThrow(AuthorizationException::class);
    }

    $this->writer->save($this->product, standardMinutes(), User::factory()->admin()->create());

    expect($this->product->stageTimes()->count())->toBe(5);
});

describe('completeness', function (): void {
    it('is false without any time, with a missing step, or with all zeros', function (): void {
        expect($this->product->hasCompleteStageTimes())->toBeFalse();

        ProductStageTime::factory()->create(['product_id' => $this->product->id, 'production_stage_id' => $this->stages['STI']->id, 'minutes_per_unit' => 20]);

        expect($this->product->hasCompleteStageTimes())->toBeFalse();

        $zeros = Product::factory()->create();
        $this->writer->save($zeros, standardMinutes(['STI' => 0, 'STR' => 0, 'ASM' => 0, 'INJ' => 0, 'FIN' => 0]), $this->manager);

        expect($zeros->hasCompleteStageTimes())->toBeFalse();
    });

    it('ignores a step that is no longer active and needs a time for a new one', function (): void {
        $this->writer->save($this->product, standardMinutes(), $this->manager);

        $this->stages['FIN']->update(['is_active' => false]);

        expect($this->product->hasCompleteStageTimes())->toBeTrue();

        $this->stages['FIN']->update(['is_active' => true]);
        ProductionStage::factory()->create(['sort' => 99]);

        expect($this->product->hasCompleteStageTimes())->toBeFalse();
    });

    it('is false when there is no active step at all', function (): void {
        $this->writer->save($this->product, standardMinutes(), $this->manager);
        ProductionStage::query()->update(['is_active' => false]);

        expect($this->product->hasCompleteStageTimes())->toBeFalse();
    });
});

describe('product list', function (): void {
    it('shows the total standard time and whether it is complete', function (): void {
        $complete = Product::factory()->create();
        $this->writer->save($complete, standardMinutes(), $this->manager);
        $this->actingAs($this->manager);

        Livewire::test(ManageProducts::class)
            ->assertCanSeeTableRecords([$complete, $this->product])
            ->assertTableColumnStateSet('standard_minutes', '53,00', $complete)
            ->assertTableColumnStateSet('standard_minutes', null, $this->product)
            ->assertTableColumnStateSet('completeness', ['Waktu baku lengkap', 'Daftar bahan belum ada'], $complete)
            ->assertTableColumnStateSet('completeness', ['Waktu baku belum lengkap', 'Daftar bahan belum ada'], $this->product);
    });

    it('saves the standard time from the table action', function (): void {
        $this->actingAs($this->manager);

        Livewire::test(ManageProducts::class)
            ->mountAction(TestAction::make('standardTimes')->table($this->product))
            ->assertSchemaStateSet(['minutes' => array_fill_keys($this->stages->pluck('id')->all(), null)]);

        Livewire::test(ManageProducts::class)
            ->callAction(TestAction::make('standardTimes')->table($this->product), ['minutes' => standardMinutes()])
            ->assertHasNoFormErrors();

        expect($this->product->hasCompleteStageTimes())->toBeTrue()
            ->and($this->product->totalStandardMinutes())->toBe(53.0);

        Livewire::test(ManageProducts::class)
            ->mountAction(TestAction::make('standardTimes')->table($this->product))
            ->assertSchemaStateSet(fn (array $state): bool => (float) $state['minutes'][$this->stages['STI']->id] === 20.0);
    });

    it('rejects a missing step in the form and hides the action from other roles', function (): void {
        $this->actingAs($this->manager);

        $partial = standardMinutes();
        $partial[$this->stages['FIN']->id] = null;

        Livewire::test(ManageProducts::class)
            ->callAction(TestAction::make('standardTimes')->table($this->product), ['minutes' => $partial])
            ->assertHasFormErrors();

        expect($this->product->stageTimes()->count())->toBe(0);

        foreach ([User::factory()->supervisor()->create(), User::factory()->leader()->create()] as $user) {
            $this->actingAs($user);

            Livewire::test(ManageProducts::class)->assertActionHidden(TestAction::make('standardTimes')->table($this->product));
        }
    });
});
