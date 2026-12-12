<?php

use App\Filament\Resources\ProductionStages\Pages\ManageProductionStages;
use App\Filament\Resources\StageAttendances\Pages\ManageStageAttendances;
use App\Models\ActivityLog;
use App\Models\ProductionStage;
use App\Models\Setting;
use App\Models\StageAttendance;
use App\Models\User;
use App\Services\Production\AttendanceRecorder;
use App\Services\Production\Workforce;
use App\Services\Settings\SystemSettings;
use Database\Seeders\ProductionStageSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    $this->manager = User::factory()->manager()->create();
    $this->supervisor = User::factory()->supervisor()->create();
});

function stageInvalid(callable $call, string $key): void
{
    try {
        $call();
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors())[0])->toBe($key);

        return;
    }

    throw new RuntimeException('Diharapkan ValidationException pada '.$key);
}

it('seeds the five steps given by the company in order', function (): void {
    $this->seed(ProductionStageSeeder::class);
    $this->seed(ProductionStageSeeder::class);

    $stages = ProductionStage::query()->ordered()->get();

    expect($stages->pluck('name')->all())->toBe(['Stitching', 'Strobel', 'Assembling', 'Inject', 'Finishing'])
        ->and($stages->pluck('sort')->all())->toBe([1, 2, 3, 4, 5])
        ->and($stages->pluck('default_workers')->all())->toBe([30, 8, 12, 6, 8])
        ->and($stages->every(fn (ProductionStage $stage): bool => $stage->is_active))->toBeTrue();
});

describe('stage master data', function (): void {
    it('lets admin and manager add a step and refuses a duplicate code or order', function (): void {
        ProductionStage::factory()->create(['code' => 'STI', 'sort' => 1]);

        foreach ([User::factory()->admin()->create(), $this->manager] as $user) {
            $this->actingAs($user);

            Livewire::test(ManageProductionStages::class)
                ->callAction('create', ['code' => 'QC'.$user->id, 'name' => 'Pemeriksaan', 'sort' => 10 + $user->id, 'default_workers' => 4, 'is_active' => true])
                ->assertHasNoFormErrors();
        }

        $this->actingAs($this->manager);

        Livewire::test(ManageProductionStages::class)
            ->callAction('create', ['code' => 'STI', 'name' => 'Kembar', 'sort' => 50, 'default_workers' => 1])
            ->assertHasFormErrors(['code']);

        Livewire::test(ManageProductionStages::class)
            ->callAction('create', ['code' => 'ZZZ', 'name' => 'Urutan sama', 'sort' => 1, 'default_workers' => 1])
            ->assertHasFormErrors(['sort']);

        Livewire::test(ManageProductionStages::class)
            ->callAction('create', ['code' => 'YYY', 'name' => 'Pekerja minus', 'sort' => 60, 'default_workers' => -1])
            ->assertHasFormErrors(['default_workers']);
    });

    it('shows the steps to every role but only admin and manager can change them', function (): void {
        $stage = ProductionStage::factory()->create();

        foreach ([$this->supervisor, User::factory()->leader()->create()] as $user) {
            $this->actingAs($user);

            Livewire::test(ManageProductionStages::class)
                ->assertCanSeeTableRecords([$stage])
                ->assertActionHidden('create')
                ->assertActionHidden(TestAction::make('edit')->table($stage));
        }
    });

    it('deactivates and reactivates a step instead of deleting it', function (): void {
        $this->actingAs($this->manager);
        $stage = ProductionStage::factory()->create();

        Livewire::test(ManageProductionStages::class)->callAction(TestAction::make('deactivate')->table($stage));

        expect($stage->fresh()->is_active)->toBeFalse();

        Livewire::test(ManageProductionStages::class)->callAction(TestAction::make('activate')->table($stage));

        expect($stage->fresh()->is_active)->toBeTrue()
            ->and($this->manager->can('delete', $stage))->toBeFalse();
    });
});

describe('recording attendance', function (): void {
    beforeEach(function (): void {
        $this->seed(ProductionStageSeeder::class);
        $this->stages = ProductionStage::query()->ordered()->get()->keyBy('code');
        $this->recorder = app(AttendanceRecorder::class);
    });

    it('records the workers present per step and writes one log row', function (): void {
        $before = ActivityLog::query()->count();

        $changed = $this->recorder->record(today(), [
            $this->stages['STI']->id => 10,
            $this->stages['STR']->id => '8',
        ], $this->supervisor);

        expect($changed)->toBe(2)
            ->and(StageAttendance::query()->count())->toBe(2)
            ->and(StageAttendance::query()->where('production_stage_id', $this->stages['STI']->id)->sole()->workers_present)->toBe(10)
            ->and(StageAttendance::query()->first()->recorded_by)->toBe($this->supervisor->id)
            ->and(ActivityLog::query()->count())->toBe($before + 1);

        $log = ActivityLog::query()->where('action', 'attendance.recorded')->sole();

        expect($log->new_values)->toMatchArray(['STI' => 10, 'STR' => 8, 'date' => today()->toDateString()])
            ->and($log->actionLabel())->toBe('Kehadiran dicatat');
    });

    it('replaces the count of a day when it is recorded again and skips an unchanged one', function (): void {
        $id = $this->stages['STI']->id;

        $this->recorder->record(today(), [$id => 10], $this->manager);
        $before = ActivityLog::query()->count();

        expect($this->recorder->record(today(), [$id => 10], $this->manager))->toBe(0)
            ->and(ActivityLog::query()->count())->toBe($before);

        expect($this->recorder->record(today(), [$id => 12], $this->manager))->toBe(1)
            ->and(StageAttendance::query()->where('production_stage_id', $id)->count())->toBe(1)
            ->and(StageAttendance::query()->where('production_stage_id', $id)->sole()->workers_present)->toBe(12);

        $log = ActivityLog::query()->where('action', 'attendance.recorded')->latest('id')->first();

        expect($log->old_values['STI'])->toBe(10)->and($log->new_values['STI'])->toBe(12);
    });

    it('leaves a step alone when its value is empty', function (): void {
        $this->recorder->record(today(), [$this->stages['STI']->id => 10, $this->stages['STR']->id => ''], $this->manager);

        expect(StageAttendance::query()->count())->toBe(1);
    });

    it('accepts zero workers present', function (): void {
        $this->recorder->record(today(), [$this->stages['STI']->id => 0], $this->manager);

        expect(StageAttendance::query()->sole()->workers_present)->toBe(0);
    });

    it('refuses bad values and writes nothing', function (): void {
        $id = $this->stages['STI']->id;
        $before = ActivityLog::query()->count();

        stageInvalid(fn () => $this->recorder->record(today()->addDay(), [$id => 5], $this->manager), 'date');
        stageInvalid(fn () => $this->recorder->record(today(), [], $this->manager), 'counts');
        stageInvalid(fn () => $this->recorder->record(today(), [$id => -1], $this->manager), "counts.{$id}");
        stageInvalid(fn () => $this->recorder->record(today(), [$id => 1000], $this->manager), "counts.{$id}");
        stageInvalid(fn () => $this->recorder->record(today(), [$id => 2.5], $this->manager), "counts.{$id}");
        stageInvalid(fn () => $this->recorder->record(today(), [$id => 'abc'], $this->manager), "counts.{$id}");
        stageInvalid(fn () => $this->recorder->record(today(), [999999 => 5], $this->manager), 'counts.999999');

        $this->stages['STI']->update(['is_active' => false]);
        stageInvalid(fn () => $this->recorder->record(today(), [$id => 5], $this->manager), "counts.{$id}");

        expect(StageAttendance::query()->count())->toBe(0)
            ->and(ActivityLog::query()->where('action', 'attendance.recorded')->count())->toBe(0)
            ->and(ActivityLog::query()->count())->toBe($before + 1);
    });

    it('lets only the manager and the supervisor record', function (): void {
        $id = $this->stages['STI']->id;

        foreach ([User::factory()->admin()->create(), User::factory()->leader()->create()] as $user) {
            expect(fn () => $this->recorder->record(today(), [$id => 5], $user))->toThrow(AuthorizationException::class);
        }

        expect(StageAttendance::query()->count())->toBe(0);

        $this->recorder->record(today(), [$id => 5], $this->manager);
        $this->recorder->record(today()->subDay(), [$id => 5], $this->supervisor);

        expect(StageAttendance::query()->count())->toBe(2);
    });
});

describe('workers per step on a day', function (): void {
    beforeEach(function (): void {
        $this->seed(ProductionStageSeeder::class);
        $this->stitching = ProductionStage::query()->where('code', 'STI')->firstOrFail();
        $this->strobel = ProductionStage::query()->where('code', 'STR')->firstOrFail();
    });

    it('uses the fixed number of workers when nothing was ever recorded', function (): void {
        $workforce = Workforce::on(today());

        expect($workforce->present($this->stitching->id))->toBe(30)
            ->and($workforce->source($this->stitching->id))->toBe(Workforce::FIXED)
            ->and($workforce->recordedOn($this->stitching->id))->toBeNull();
    });

    it('uses the count of the day, then carries the latest earlier count forward', function (): void {
        StageAttendance::factory()->create(['production_stage_id' => $this->stitching->id, 'work_date' => today()->subDays(3), 'workers_present' => 22]);
        StageAttendance::factory()->create(['production_stage_id' => $this->stitching->id, 'work_date' => today()->subDay(), 'workers_present' => 10]);

        $yesterday = Workforce::on(today()->subDay());
        $today = Workforce::on(today());
        $fourDaysAgo = Workforce::on(today()->subDays(4));

        expect($yesterday->present($this->stitching->id))->toBe(10)
            ->and($yesterday->source($this->stitching->id))->toBe(Workforce::RECORDED)
            ->and($today->present($this->stitching->id))->toBe(10)
            ->and($today->source($this->stitching->id))->toBe(Workforce::CARRIED)
            ->and($today->recordedOn($this->stitching->id)->toDateString())->toBe(today()->subDay()->toDateString())
            ->and($fourDaysAgo->present($this->stitching->id))->toBe(30)
            ->and($fourDaysAgo->source($this->stitching->id))->toBe(Workforce::FIXED);
    });

    it('does not mix up the steps and counts zero as recorded', function (): void {
        StageAttendance::factory()->create(['production_stage_id' => $this->stitching->id, 'work_date' => today(), 'workers_present' => 0]);

        $workforce = Workforce::on(today());

        expect($workforce->present($this->stitching->id))->toBe(0)
            ->and($workforce->source($this->stitching->id))->toBe(Workforce::RECORDED)
            ->and($workforce->present($this->strobel->id))->toBe(8)
            ->and($workforce->source($this->strobel->id))->toBe(Workforce::FIXED);
    });
});

describe('attendance page', function (): void {
    beforeEach(function (): void {
        $this->seed(ProductionStageSeeder::class);
        $this->stitching = ProductionStage::query()->where('code', 'STI')->firstOrFail();
    });

    it('records attendance from the action and lists it', function (): void {
        $this->actingAs($this->supervisor);

        $counts = ProductionStage::query()->ordered()->pluck('default_workers', 'id')->all();
        $counts[$this->stitching->id] = 10;

        Livewire::test(ManageStageAttendances::class)
            ->callAction('record', ['date' => today()->toDateString(), 'counts' => $counts])
            ->assertHasNoFormErrors();

        $record = StageAttendance::query()->where('production_stage_id', $this->stitching->id)->sole();

        expect($record->workers_present)->toBe(10)
            ->and(StageAttendance::query()->count())->toBe(5);

        Livewire::test(ManageStageAttendances::class)->assertCanSeeTableRecords([$record]);
    });

    it('starts the form with the latest known count and hides the action from other roles', function (): void {
        StageAttendance::factory()->create(['production_stage_id' => $this->stitching->id, 'work_date' => today()->subDay(), 'workers_present' => 10]);
        $this->actingAs($this->manager);

        Livewire::test(ManageStageAttendances::class)
            ->mountAction('record')
            ->assertSchemaStateSet(fn (array $state): bool => $state['date'] === today()->toDateString()
                && $state['counts'][$this->stitching->id] === 10
                && count($state['counts']) === 5);

        foreach ([User::factory()->admin()->create(), User::factory()->leader()->create()] as $user) {
            $this->actingAs($user);

            Livewire::test(ManageStageAttendances::class)->assertActionHidden('record');
        }
    });
});

describe('working hours and days', function (): void {
    beforeEach(function (): void {
        $this->admin = User::factory()->admin()->create();
        $this->leader = User::factory()->leader()->create();
    });

    it('defaults to eight hours and Monday to Saturday', function (): void {
        expect(SystemSettings::workHoursPerDay())->toBe(8)
            ->and(SystemSettings::workDays())->toBe([1, 2, 3, 4, 5, 6])
            ->and(SystemSettings::values())->toMatchArray(['work_hours_per_day' => 8, 'work_days' => [1, 2, 3, 4, 5, 6]]);
    });

    it('saves hours and days for the admin and the leader and logs the change', function (): void {
        $changes = SystemSettings::save(['work_hours_per_day' => 7, 'work_days' => ['5', '1', '3', '1']], $this->leader);

        expect($changes)->toHaveKeys(['work_hours_per_day', 'work_days'])
            ->and(SystemSettings::workHoursPerDay())->toBe(7)
            ->and(SystemSettings::workDays())->toBe([1, 3, 5])
            ->and(ActivityLog::query()->where('action', 'setting.updated')->count())->toBe(1);

        expect(SystemSettings::save(['work_hours_per_day' => 7, 'work_days' => [1, 3, 5]], $this->admin))->toBe([]);
    });

    it('refuses hours out of range and an empty or invalid list of days', function (array $input, string $field): void {
        try {
            SystemSettings::save($input, $this->admin);
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey($field);

            return;
        }

        throw new RuntimeException('Diharapkan ValidationException pada '.$field);
    })->with([
        'zero hours' => [['work_hours_per_day' => 0], 'work_hours_per_day'],
        'too many hours' => [['work_hours_per_day' => 25], 'work_hours_per_day'],
        'no days' => [['work_days' => []], 'work_days'],
        'day out of range' => [['work_days' => [1, 8]], 'work_days.1'],
    ]);

    it('falls back to the defaults when the saved value is broken', function (): void {
        Setting::put('work_hours_per_day', 99);
        Setting::put('work_days', ['x']);

        expect(SystemSettings::workHoursPerDay())->toBe(8)
            ->and(SystemSettings::workDays())->toBe([1, 2, 3, 4, 5, 6]);
    });
});
