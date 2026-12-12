<?php

namespace App\Filament\Resources\WeightSurveys;

use App\Filament\Resources\WeightSurveys\Pages\ManageWeightSurveys;
use App\Filament\Resources\WeightSurveys\Pages\ViewWeightSurvey;
use App\Filament\Resources\WeightSurveys\RelationManagers\RespondentsRelationManager;
use App\Models\WeightSurvey;
use App\Services\CriterionWeights;
use App\Services\Weights\WeightSurveys;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The weight survey (PRD F07 item 6, 7.11): respondents rate every active criterion from 1 to 5, the averages become the
 * importance of the criteria, and the weights follow from it. Applying a survey is final.
 */
class WeightSurveyResource extends Resource
{
    protected static ?string $model = WeightSurvey::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $modelLabel = 'Survei bobot';

    protected static ?string $pluralModelLabel = 'Survei bobot';

    protected static ?string $navigationLabel = 'Survei Bobot';

    protected static string|UnitEnum|null $navigationGroup = 'Prioritas';

    protected static ?int $navigationSort = 15;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Nama survei')
                    ->required()
                    ->maxLength(150)
                    ->placeholder('Contoh: Survei bobot Desember 2026'),
                DatePicker::make('survey_date')
                    ->label('Tanggal survei')
                    ->required()
                    ->default(today())
                    ->native(false)
                    ->displayFormat('d M Y')
                    ->maxDate(today()),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('respondents'))
            ->columns([
                TextColumn::make('name')->label('Nama survei')->searchable()->wrap(),
                TextColumn::make('survey_date')->label('Tanggal')->date('d M Y')->sortable(),
                TextColumn::make('respondents_count')->label('Responden')->alignEnd(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === WeightSurvey::APPLIED ? 'Sudah diterapkan' : 'Terbuka')
                    ->color(fn (string $state): string => $state === WeightSurvey::APPLIED ? 'success' : 'warning'),
                TextColumn::make('applied_at')->label('Diterapkan')->dateTime('d M Y H:i')->placeholder('-'),
            ])
            ->defaultSort('survey_date', 'desc')
            ->recordActionsPosition(RecordActionsPosition::BeforeColumns)
            ->recordActions([
                ViewAction::make()->label('Buka'),
            ])
            ->recordUrl(fn (WeightSurvey $record): string => static::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('Belum ada survei bobot')
            ->emptyStateDescription('Buat survei, tambahkan responden dan jawabannya, lalu terapkan supaya bobot kriteria berasal dari jawaban perusahaan.');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Hasil survei')
                    ->columnSpanFull()
                    ->description('Rata-rata tingkat kepentingan setiap kriteria dari semua responden. Bobot = rata-rata dibagi jumlah rata-rata semua kriteria aktif.')
                    ->schema([
                        TextEntry::make('state')
                            ->hiddenLabel()
                            ->state(fn (WeightSurvey $record): string => static::stateLine($record))
                            ->badge()
                            ->color(fn (WeightSurvey $record): string => $record->isApplied() ? 'success' : (app(WeightSurveys::class)->blockedReason($record) === null ? 'info' : 'warning')),
                        View::make('filament.evaluations.table')
                            ->viewData(fn (WeightSurvey $record): array => static::resultTable($record)),
                    ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RespondentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageWeightSurveys::route('/'),
            'view' => ViewWeightSurvey::route('/{record}'),
        ];
    }

    /**
     * One line telling whether the survey is applied, ready, or still lacking something.
     */
    public static function stateLine(WeightSurvey $survey): string
    {
        if ($survey->isApplied()) {
            return 'Sudah diterapkan pada '.$survey->applied_at?->translatedFormat('d M Y H:i').' oleh '.($survey->applier?->name ?? '-').'. Survei ini tidak dapat diubah lagi.';
        }

        return app(WeightSurveys::class)->blockedReason($survey) ?? 'Siap diterapkan. Periksa hasil di bawah, lalu pilih Terapkan ke kriteria.';
    }

    /**
     * The result of the survey as a plain table: average importance and weight per criterion, next to what is in use now.
     *
     * @return array{headings: array<int, string>, rows: array<int, array<int, string>>, empty: string}
     */
    protected static function resultTable(WeightSurvey $survey): array
    {
        $service = app(WeightSurveys::class);
        $averages = $service->averages($survey);
        $weights = $service->weights($survey);

        return [
            'headings' => ['Kriteria', 'Rata-rata kepentingan', 'Bobot dari survei', 'Kepentingan saat ini', 'Bobot saat ini'],
            'rows' => $service->criteria()->map(fn ($criterion): array => [
                $criterion->code.' '.$criterion->name,
                $averages[$criterion->id] === null ? '-' : number_format($averages[$criterion->id], 2, ',', '.'),
                $averages[$criterion->id] === null ? '-' : CriterionWeights::formatPoints($weights[$criterion->id]),
                number_format((float) $criterion->importance, 2, ',', '.'),
                number_format((float) $criterion->weight, 4, ',', '.'),
            ])->values()->all(),
            'empty' => 'Belum ada kriteria aktif.',
        ];
    }
}
