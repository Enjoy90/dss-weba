<?php

use App\Filament\Resources\WeightSurveys\Pages\ManageWeightSurveys;
use App\Filament\Resources\WeightSurveys\Pages\ViewWeightSurvey;
use App\Filament\Resources\WeightSurveys\RelationManagers\RespondentsRelationManager;
use App\Models\ActivityLog;
use App\Models\Criterion;
use App\Models\User;
use App\Models\WeightSurvey;
use App\Models\WeightSurveyRespondent;
use App\Services\CriterionWeights;
use App\Services\Weights\WeightSurveys;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * @return array<int, Criterion>
 */
function surveyCriteria(): array
{
    return collect(range(1, 7))->map(fn (int $number): Criterion => Criterion::factory()->create(['code' => 'C'.$number, 'importance' => 3]))->all();
}

/**
 * The four respondents of PRD 11.8.
 */
function exampleSurvey(array $criteria, ?User $by = null): WeightSurvey
{
    $by ??= User::factory()->manager()->create();
    $survey = WeightSurvey::factory()->create(['created_by' => $by->id]);
    $rows = [
        ['Pimpinan', [5, 4, 4, 3, 3, 3, 3]],
        ['Manajer', [5, 4, 3, 4, 3, 2, 3]],
        ['PPIC', [5, 3, 4, 3, 2, 3, 3]],
        ['Supervisor', [4, 4, 4, 3, 3, 2, 2]],
    ];

    foreach ($rows as [$position, $values]) {
        $answers = [];

        foreach ($values as $index => $value) {
            $answers[$criteria[$index]->id] = $value;
        }

        app(WeightSurveys::class)->saveRespondent($survey, null, 'Responden '.$position, $position, $answers, $by);
    }

    return $survey;
}

it('gives the averages and weights of the example in the specification', function (): void {
    $criteria = surveyCriteria();
    $survey = exampleSurvey($criteria);
    $service = app(WeightSurveys::class);

    $averages = collect($criteria)->map(fn (Criterion $criterion): float => $service->averages($survey)[$criterion->id])->all();
    $weights = collect($criteria)->map(fn (Criterion $criterion): int => $service->weights($survey)[$criterion->id])->all();

    expect($averages)->toBe([4.75, 3.75, 3.75, 3.25, 2.75, 2.5, 2.75])
        ->and($weights)->toBe([2021, 1596, 1596, 1383, 1170, 1064, 1170])
        ->and(array_sum($weights))->toBe(10000);
});

it('applies the averages as importance and the weights follow', function (): void {
    $criteria = surveyCriteria();
    $manager = User::factory()->manager()->create();
    $survey = exampleSurvey($criteria, $manager);

    app(WeightSurveys::class)->apply($survey, $manager);

    expect((float) $criteria[0]->fresh()->importance)->toBe(4.75)
        ->and((float) $criteria[0]->fresh()->weight)->toBe(0.2021)
        ->and((float) $criteria[5]->fresh()->weight)->toBe(0.1064)
        ->and(CriterionWeights::summary()['total'])->toBe(10000)
        ->and($survey->fresh()->isApplied())->toBeTrue()
        ->and($survey->fresh()->applied_by)->toBe($manager->id);

    $log = ActivityLog::query()->where('action', 'weight_survey.applied')->first();

    expect($log)->not->toBeNull()
        ->and($log->new_values['C1'])->toContain('4,75')
        ->and($log->new_values['C1'])->toContain('0,2021');
});

it('keeps the weights of 5, 4, 3, 3, 2, 2 as the acceptance example', function (): void {
    $criteria = collect([5, 4, 3, 3, 2, 2])->map(fn (int $value, int $index): Criterion => Criterion::factory()->create(['code' => 'C'.($index + 1), 'importance' => $value]))->all();
    $manager = User::factory()->manager()->create();
    $survey = WeightSurvey::factory()->create();

    $answers = collect($criteria)->mapWithKeys(fn (Criterion $criterion): array => [$criterion->id => (int) $criterion->importance])->all();
    app(WeightSurveys::class)->saveRespondent($survey, null, 'Satu', 'Pimpinan', $answers, $manager);

    expect(collect(app(WeightSurveys::class)->weights($survey))->values()->all())->toBe([2631, 2105, 1579, 1579, 1053, 1053]);
});

it('refuses to apply a survey without respondents or with missing answers', function (): void {
    $criteria = surveyCriteria();
    $manager = User::factory()->manager()->create();
    $survey = WeightSurvey::factory()->create();
    $service = app(WeightSurveys::class);

    expect($service->blockedReason($survey))->toContain('Belum ada responden');

    $respondent = WeightSurveyRespondent::factory()->create(['weight_survey_id' => $survey->id, 'name' => 'Rina']);
    $respondent->answers()->create(['criterion_id' => $criteria[0]->id, 'importance' => 4]);

    expect($service->blockedReason($survey))->toContain('Rina');
    expect(fn () => $service->apply($survey, $manager))->toThrow(ValidationException::class);
    expect($survey->fresh()->isApplied())->toBeFalse();
});

it('requires every active criterion to be answered from 1 to 5 when saving a respondent', function (): void {
    $criteria = surveyCriteria();
    $manager = User::factory()->manager()->create();
    $survey = WeightSurvey::factory()->create();
    $answers = collect($criteria)->mapWithKeys(fn (Criterion $criterion): array => [$criterion->id => 3])->all();

    $missing = $answers;
    unset($missing[$criteria[2]->id]);
    $outOfRange = [$criteria[1]->id => 6] + $answers;

    expect(fn () => app(WeightSurveys::class)->saveRespondent($survey, null, 'A', 'B', $missing, $manager))->toThrow(ValidationException::class)
        ->and(fn () => app(WeightSurveys::class)->saveRespondent($survey, null, 'A', 'B', $outOfRange, $manager))->toThrow(ValidationException::class)
        ->and(fn () => app(WeightSurveys::class)->saveRespondent($survey, null, '', 'B', $answers, $manager))->toThrow(ValidationException::class)
        ->and(WeightSurveyRespondent::query()->count())->toBe(0);
});

it('does not allow changing an applied survey', function (): void {
    $criteria = surveyCriteria();
    $manager = User::factory()->manager()->create();
    $survey = exampleSurvey($criteria, $manager);
    $service = app(WeightSurveys::class);
    $service->apply($survey, $manager);

    $answers = collect($criteria)->mapWithKeys(fn (Criterion $criterion): array => [$criterion->id => 3])->all();

    expect(fn () => $service->saveRespondent($survey->fresh(), null, 'Baru', 'Staf', $answers, $manager))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->apply($survey->fresh(), $manager))->toThrow(AuthorizationException::class);
});

it('is only for the manager and the leader', function (): void {
    $survey = WeightSurvey::factory()->create();

    expect(User::factory()->manager()->create()->can('viewAny', WeightSurvey::class))->toBeTrue()
        ->and(User::factory()->leader()->create()->can('apply', $survey))->toBeTrue()
        ->and(User::factory()->admin()->create()->can('viewAny', WeightSurvey::class))->toBeFalse()
        ->and(User::factory()->supervisor()->create()->can('viewAny', WeightSurvey::class))->toBeFalse();
});

it('creates a survey from the list page and opens it', function (): void {
    actingAs(User::factory()->manager()->create());

    Livewire::test(ManageWeightSurveys::class)
        ->callAction('create', ['name' => 'Survei Desember', 'survey_date' => today()->toDateString()])
        ->assertHasNoFormErrors();

    expect(WeightSurvey::query()->where('name', 'Survei Desember')->exists())->toBeTrue()
        ->and(ActivityLog::query()->where('action', 'weight_survey.created')->exists())->toBeTrue();
});

it('shows the result and applies the survey from the detail page', function (): void {
    $criteria = surveyCriteria();
    $manager = User::factory()->manager()->create();
    $survey = exampleSurvey($criteria, $manager);
    actingAs($manager);

    Livewire::test(ViewWeightSurvey::class, ['record' => $survey->getKey()])
        ->assertSee('0,2021')
        ->assertSee('Siap diterapkan')
        ->callAction('apply')
        ->assertNotified();

    expect($survey->fresh()->isApplied())->toBeTrue();
});

it('adds a respondent from the detail page', function (): void {
    $criteria = surveyCriteria();
    $manager = User::factory()->manager()->create();
    $survey = WeightSurvey::factory()->create();
    actingAs($manager);

    $answers = collect($criteria)->mapWithKeys(fn (Criterion $criterion): array => [$criterion->id => 4])->all();

    Livewire::test(RespondentsRelationManager::class, ['ownerRecord' => $survey, 'pageClass' => ViewWeightSurvey::class])
        ->callAction(TestAction::make('add')->table(), ['name' => 'Bu Ani', 'position' => 'PPIC', 'answers' => $answers])
        ->assertHasNoFormErrors();

    expect($survey->respondents()->count())->toBe(1)
        ->and($survey->respondents()->first()->answers()->count())->toBe(7);
});
