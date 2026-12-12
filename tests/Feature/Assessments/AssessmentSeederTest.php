<?php

use App\Enums\AssessmentSource;
use App\Enums\Completeness;
use App\Filament\Pages\AssessmentMatrix;
use App\Models\Assessment;
use App\Models\Criterion;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Services\AssessmentResolver;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    $this->seed(DatabaseSeeder::class);
});

it('stores nothing by hand except the urgency overrides, because C3 to C5 come from production data', function (): void {
    $codes = Assessment::query()->with('criterion')->get()->pluck('criterion.code')->unique()->values()->all();

    expect($codes)->toBe(['C2'])
        ->and(Assessment::count())->toBe(2);
});

it('leaves automatic criteria out of the stored data', function (): void {
    $automatic = Criterion::query()->whereIn('code', ['C1', 'C3', 'C4', 'C5', 'C6', 'C7'])->pluck('id');

    expect(Assessment::query()->whereIn('criterion_id', $automatic)->count())->toBe(0);
});

it('covers complete, incomplete and stale orders so every marker shows in the demo', function (): void {
    $resolver = AssessmentResolver::make();
    $criteria = Criterion::query()->active()->ordered()->with('scales')->get();

    $states = ProductionOrder::query()->open()->with(['customer', 'assessments'])->get()
        ->map(fn (ProductionOrder $order): Completeness => $resolver->completeness($resolver->resolveAll($order, $criteria)))
        ->countBy(fn (Completeness $state): string => $state->value);

    expect($states['incomplete'])->toBe(4)
        ->and($states['stale'])->toBeGreaterThanOrEqual(3)
        ->and($states['complete'])->toBeGreaterThanOrEqual(10)
        ->and($states->sum())->toBe(21);
});

it('includes urgency overrides with their reasons', function (): void {
    $overrides = Assessment::query()->where('is_overridden', true)->get();

    expect($overrides)->toHaveCount(2)
        ->and($overrides->every(fn (Assessment $assessment): bool => filled($assessment->override_reason)))->toBeTrue();
});

it('has orders of a product without a list of materials whose readiness cannot be worked out', function (): void {
    $year = today()->format('Y');
    $resolver = AssessmentResolver::make();
    $criteria = Criterion::query()->active()->ordered()->with('scales')->get()->keyBy('code');

    $order = ProductionOrder::query()->with(['customer', 'assessments'])->where('number', "ORD-{$year}-0014")->firstOrFail();
    $values = $resolver->resolveAll($order, $criteria->values())->keyBy(fn ($value): string => $value->criterion->code);

    expect($values['C3']->source)->toBe(AssessmentSource::Empty)
        ->and($values['C4']->source)->toBe(AssessmentSource::Automatic)
        ->and($values['C5']->source)->toBe(AssessmentSource::Automatic);
});

it('shows the matrix with data for the manager and the supervisor', function (): void {
    foreach (['manajer@spk.test', 'supervisor@spk.test'] as $email) {
        $this->actingAs(User::query()->where('email', $email)->firstOrFail());

        Livewire::test(AssessmentMatrix::class)
            ->assertOk()
            ->assertCountTableRecords(21)
            ->assertSee('perlu diperbarui');
    }
});

it('filters the demo data down to the incomplete and the stale orders', function (): void {
    $this->actingAs(User::query()->where('email', 'manajer@spk.test')->firstOrFail());

    Livewire::test(AssessmentMatrix::class)
        ->filterTable('incomplete', true)
        ->assertCountTableRecords(4)
        ->removeTableFilter('incomplete')
        ->filterTable('stale', true)
        ->assertCountTableRecords(3);
});
