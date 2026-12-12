<?php

namespace App\Filament\Resources\WeightSurveys\Pages;

use App\Filament\Resources\WeightSurveys\WeightSurveyResource;
use App\Models\ActivityLog;
use App\Models\WeightSurvey;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageWeightSurveys extends ManageRecords
{
    protected static string $resource = WeightSurveyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Buat survei')
                ->modalHeading('Buat survei bobot')
                ->createAnother(false)
                ->mutateDataUsing(fn (array $data): array => $data + ['created_by' => auth()->id(), 'status' => WeightSurvey::OPEN])
                ->after(fn (WeightSurvey $record) => ActivityLog::record('weight_survey.created', $record, null, ['name' => $record->name], auth()->user()))
                ->successRedirectUrl(fn (WeightSurvey $record): string => WeightSurveyResource::getUrl('view', ['record' => $record])),
        ];
    }
}
