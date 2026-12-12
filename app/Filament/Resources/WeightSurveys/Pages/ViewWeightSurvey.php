<?php

namespace App\Filament\Resources\WeightSurveys\Pages;

use App\Filament\Resources\WeightSurveys\WeightSurveyResource;
use App\Models\WeightSurvey;
use App\Services\Weights\WeightSurveys;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

class ViewWeightSurvey extends ViewRecord
{
    protected $listeners = ['refreshWeightSurvey' => '$refresh'];

    protected static string $resource = WeightSurveyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('apply')
                ->label('Terapkan ke kriteria')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (): bool => auth()->user()->can('apply', $this->getRecord()))
                ->disabled(fn (): bool => app(WeightSurveys::class)->blockedReason($this->getRecord()) !== null)
                ->tooltip(fn (): ?string => app(WeightSurveys::class)->blockedReason($this->getRecord()))
                ->requiresConfirmation()
                ->modalHeading('Terapkan survei ke kriteria')
                ->modalDescription('Tingkat kepentingan semua kriteria aktif diisi dengan rata-rata survei, dan bobot dihitung ulang dari situ (bobot mengikuti tingkat kepentingan). Setelah diterapkan, survei ini tidak dapat diubah. Evaluasi yang sudah ada tidak berubah karena menyimpan salinan bobotnya sendiri.')
                ->modalSubmitActionLabel('Terapkan')
                ->action(function (): void {
                    /** @var WeightSurvey $survey */
                    $survey = $this->getRecord();

                    try {
                        app(WeightSurveys::class)->apply($survey, auth()->user());
                    } catch (ValidationException $exception) {
                        Notification::make()->title('Survei belum diterapkan')->body(collect($exception->errors())->flatten()->first())->danger()->send();

                        return;
                    }

                    $this->refreshFormData(['status']);
                    Notification::make()->title('Survei diterapkan, bobot kriteria diperbarui')->success()->send();
                }),
        ];
    }
}
