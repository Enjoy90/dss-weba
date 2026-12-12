<?php

namespace App\Filament\Resources\WeightSurveys\RelationManagers;

use App\Models\ActivityLog;
use App\Models\WeightSurvey;
use App\Models\WeightSurveyRespondent;
use App\Services\Weights\WeightSurveys;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class RespondentsRelationManager extends RelationManager
{
    protected static string $relationship = 'respondents';

    protected static ?string $title = 'Responden dan jawabannya';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $criteria = app(WeightSurveys::class)->criteria();

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('answers'))
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable(),
                TextColumn::make('position')->label('Jabatan'),
                ...$criteria->map(fn ($criterion): TextColumn => TextColumn::make('answer_'.$criterion->id)
                    ->label($criterion->code)
                    ->tooltip($criterion->name)
                    ->state(fn (WeightSurveyRespondent $record): string => (string) ($record->answers->firstWhere('criterion_id', $criterion->id)?->importance ?? '-'))
                    ->alignCenter())->all(),
            ])
            ->headerActions([
                $this->respondentAction('add')
                    ->label('Tambah responden')
                    ->icon(Heroicon::OutlinedPlus)
                    ->button()
                    ->modalHeading('Tambah responden'),
            ])
            ->recordActions([
                ActionGroup::make([
                    $this->respondentAction('edit')
                        ->label('Ubah jawaban')
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->modalHeading(fn (WeightSurveyRespondent $record): string => 'Ubah jawaban '.$record->name),
                    Action::make('remove')
                        ->label('Hapus responden')
                        ->icon(Heroicon::OutlinedTrash)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription('Responden dan semua jawabannya dihapus dari survei ini.')
                        ->visible(fn (): bool => $this->canChange())
                        ->action(function (WeightSurveyRespondent $record): void {
                            ActivityLog::record('weight_survey.respondent_deleted', $this->survey(), null, ['name' => $record->name, 'position' => $record->position], auth()->user());
                            $record->delete();
                            Notification::make()->title('Responden dihapus')->success()->send();
                        }),
                ])->visible(fn (): bool => $this->canChange()),
            ])
            ->paginated(false)
            ->emptyStateHeading('Belum ada responden')
            ->emptyStateDescription('Tambahkan perwakilan perusahaan, misalnya Pimpinan, Manajer Produksi, PPIC, dan Supervisor. Setiap responden menilai semua kriteria aktif dari 1 sampai 5.');
    }

    protected function survey(): WeightSurvey
    {
        /** @var WeightSurvey $survey */
        $survey = $this->getOwnerRecord();

        return $survey;
    }

    protected function canChange(): bool
    {
        return auth()->user()->can('update', $this->survey());
    }

    protected function respondentAction(string $name): Action
    {
        $criteria = app(WeightSurveys::class)->criteria();

        return Action::make($name)
            ->visible(fn (): bool => $this->canChange())
            ->modalSubmitActionLabel('Simpan')
            ->modalWidth('3xl')
            ->fillForm(fn (?WeightSurveyRespondent $record): array => $record === null ? [] : [
                'name' => $record->name,
                'position' => $record->position,
                'answers' => $record->answers->pluck('importance', 'criterion_id')->all(),
            ])
            ->schema([
                TextInput::make('name')->label('Nama responden')->required()->maxLength(120),
                TextInput::make('position')->label('Jabatan')->required()->maxLength(120)->placeholder('Contoh: Manajer Produksi'),
                Section::make('Tingkat kepentingan kriteria')
                    ->description('1 sangat tidak penting, 5 sangat penting.')
                    ->schema($criteria->map(fn ($criterion): Radio => Radio::make('answers.'.$criterion->id)
                        ->label($criterion->code.' '.$criterion->name)
                        ->options([1 => '1', 2 => '2', 3 => '3', 4 => '4', 5 => '5'])
                        ->inline()
                        ->inlineLabel(false)
                        ->required())->all()),
            ])
            ->action(function (array $data, ?WeightSurveyRespondent $record): void {
                try {
                    app(WeightSurveys::class)->saveRespondent($this->survey(), $record, $data['name'], $data['position'], $data['answers'] ?? [], auth()->user());
                } catch (ValidationException $exception) {
                    Notification::make()->title('Jawaban belum disimpan')->body(collect($exception->errors())->flatten()->first())->danger()->send();

                    return;
                }

                Notification::make()->title('Jawaban responden disimpan')->success()->send();
                $this->dispatch('refreshWeightSurvey');
            });
    }
}
