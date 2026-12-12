<?php

namespace App\Filament\Resources\StageAttendances\Pages;

use App\Filament\Resources\StageAttendances\StageAttendanceResource;
use App\Models\ProductionStage;
use App\Models\StageAttendance;
use App\Services\Production\AttendanceRecorder;
use App\Services\Production\Workforce;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ManageStageAttendances extends ManageRecords
{
    protected static string $resource = StageAttendanceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('record')
                ->label('Catat kehadiran')
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading('Catat kehadiran tenaga kerja')
                ->modalSubmitActionLabel('Simpan')
                ->modalWidth('lg')
                ->visible(fn (): bool => Gate::allows('create', StageAttendance::class))
                ->fillForm(fn (): array => ['date' => today()->toDateString(), 'counts' => static::countsFor(today())])
                ->schema([
                    DatePicker::make('date')
                        ->label('Tanggal')
                        ->required()
                        ->native(false)
                        ->displayFormat('d M Y')
                        ->maxDate(today())
                        ->live()
                        ->afterStateUpdated(function (?string $state, Set $set): void {
                            if (filled($state)) {
                                $set('counts', static::countsFor(Carbon::parse($state)));
                            }
                        })
                        ->helperText('Terisi awal dengan kehadiran terakhir yang tercatat. Mengisi tanggal yang sama lagi menggantikan catatan lama.'),
                    ...ProductionStage::query()->active()->ordered()->get()->map(fn (ProductionStage $stage): TextInput => TextInput::make('counts.'.$stage->id)
                        ->label($stage->name)
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->maxValue(AttendanceRecorder::MAX_WORKERS)
                        ->required()
                        ->suffix('orang'))->all(),
                ])
                ->action(function (array $data): void {
                    try {
                        $changed = app(AttendanceRecorder::class)->record(Carbon::parse($data['date']), $data['counts'], auth()->user());
                    } catch (ValidationException $exception) {
                        Notification::make()->title('Kehadiran tidak disimpan')->body(collect($exception->errors())->flatten()->first())->danger()->send();

                        return;
                    }

                    Notification::make()
                        ->title($changed === 0 ? 'Tidak ada perubahan untuk disimpan' : 'Kehadiran tersimpan')
                        ->success()
                        ->send();
                }),
        ];
    }

    /**
     * Workers present on the day for every active step, as the starting values of the form.
     *
     * @return array<int, int>
     */
    protected static function countsFor(Carbon $date): array
    {
        $workforce = Workforce::on($date);

        return ProductionStage::query()->active()->ordered()->get()
            ->mapWithKeys(fn (ProductionStage $stage): array => [$stage->id => $workforce->present($stage->id)])
            ->all();
    }
}
