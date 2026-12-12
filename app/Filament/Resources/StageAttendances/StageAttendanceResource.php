<?php

namespace App\Filament\Resources\StageAttendances;

use App\Filament\Resources\StageAttendances\Pages\ManageStageAttendances;
use App\Models\ProductionStage;
use App\Models\StageAttendance;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The history of workers present per step per day (PRD F19). It is read-only here. Counts are written by the
 * "Catat kehadiran" action, which replaces the count of a day when it is recorded again.
 */
class StageAttendanceResource extends Resource
{
    protected static ?string $model = StageAttendance::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $modelLabel = 'Kehadiran';

    protected static ?string $pluralModelLabel = 'Kehadiran tenaga kerja';

    protected static ?string $navigationLabel = 'Kehadiran Tenaga Kerja';

    protected static string|UnitEnum|null $navigationGroup = 'Produksi';

    protected static ?int $navigationSort = 14;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['stage', 'recorder']))
            ->columns([
                TextColumn::make('work_date')->label('Tanggal')->date('d M Y')->sortable(),
                TextColumn::make('stage.name')->label('Tahap')->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                    ProductionStage::query()->select('sort')->whereColumn('production_stages.id', 'stage_attendances.production_stage_id'),
                    $direction,
                )),
                TextColumn::make('workers_present')->label('Pekerja hadir')->alignEnd()->suffix(' orang'),
                TextColumn::make('recorder.name')->label('Dicatat oleh')->placeholder('-'),
            ])
            ->defaultSort('work_date', 'desc')
            ->filters([
                SelectFilter::make('production_stage_id')
                    ->label('Tahap')
                    ->options(fn (): array => ProductionStage::query()->ordered()->pluck('name', 'id')->all()),
                Filter::make('period')
                    ->label('Periode')
                    ->schema([
                        DatePicker::make('from')->label('Dari tanggal')->native(false)->displayFormat('d M Y'),
                        DatePicker::make('until')->label('Sampai tanggal')->native(false)->displayFormat('d M Y'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $from): Builder => $query->whereDate('work_date', '>=', $from))
                        ->when($data['until'] ?? null, fn (Builder $query, string $until): Builder => $query->whereDate('work_date', '<=', $until))),
            ])
            ->emptyStateHeading('Belum ada kehadiran tercatat')
            ->emptyStateDescription('Selama belum dicatat, sistem memakai jumlah pekerja tetap setiap tahap.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageStageAttendances::route('/'),
        ];
    }
}
