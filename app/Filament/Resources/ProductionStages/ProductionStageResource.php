<?php

namespace App\Filament\Resources\ProductionStages;

use App\Filament\Resources\ProductionStages\Pages\ManageProductionStages;
use App\Models\ProductionStage;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The steps of making a shoe (PRD F19). A step is deactivated, never deleted, so the history of output stays whole.
 */
class ProductionStageResource extends Resource
{
    protected static ?string $model = ProductionStage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?string $modelLabel = 'Tahap produksi';

    protected static ?string $pluralModelLabel = 'Tahap produksi';

    protected static ?string $navigationLabel = 'Tahap Produksi';

    protected static string|UnitEnum|null $navigationGroup = 'Data Master';

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('sort')
                    ->label('Urutan')
                    ->required()
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->unique(ignoreRecord: true)
                    ->helperText('Urutan pengerjaan. Hasil produksi dicatat berurutan, tahap berikutnya tidak boleh melebihi tahap sebelumnya.'),
                TextInput::make('code')
                    ->label('Kode tahap')
                    ->required()
                    ->maxLength(20)
                    ->unique(ignoreRecord: true),
                TextInput::make('name')
                    ->label('Nama tahap')
                    ->required()
                    ->maxLength(60),
                TextInput::make('description')
                    ->label('Kegiatan')
                    ->maxLength(255),
                TextInput::make('default_workers')
                    ->label('Pekerja tetap')
                    ->required()
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->maxValue(999)
                    ->default(0)
                    ->helperText('Dipakai bila kehadiran tahap ini belum pernah dicatat.'),
                Toggle::make('is_active')
                    ->label('Tahap aktif')
                    ->default(true)
                    ->helperText('Tahap nonaktif tidak dipakai di perhitungan baru. Riwayat hasilnya tetap tersimpan.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('sort')->label('Urutan')->sortable(),
                TextColumn::make('code')->label('Kode')->searchable(),
                TextColumn::make('name')->label('Tahap')->searchable(),
                TextColumn::make('description')->label('Kegiatan')->placeholder('-')->wrap(),
                TextColumn::make('default_workers')->label('Pekerja tetap')->alignEnd(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->defaultSort('sort')
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Status')
                    ->placeholder('Semua')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),
            ])
            ->recordActionsPosition(RecordActionsPosition::BeforeColumns)
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()->label('Ubah'),
                    Action::make('deactivate')
                        ->label('Nonaktifkan')
                        ->icon(Heroicon::OutlinedNoSymbol)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Nonaktifkan tahap')
                        ->modalDescription('Tahap tidak dipakai lagi di perhitungan baru. Riwayat hasil dan kehadirannya tetap tersimpan.')
                        ->visible(fn (ProductionStage $record): bool => $record->is_active && auth()->user()->can('update', $record))
                        ->action(function (ProductionStage $record): void {
                            $record->update(['is_active' => false]);

                            Notification::make()->title('Tahap dinonaktifkan')->success()->send();
                        }),
                    Action::make('activate')
                        ->label('Aktifkan')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->color('success')
                        ->visible(fn (ProductionStage $record): bool => ! $record->is_active && auth()->user()->can('update', $record))
                        ->action(function (ProductionStage $record): void {
                            $record->update(['is_active' => true]);

                            Notification::make()->title('Tahap diaktifkan')->success()->send();
                        }),
                ]),
            ])
            ->emptyStateHeading('Belum ada tahap produksi')
            ->emptyStateDescription('Tambahkan tahap lebih dulu supaya waktu baku, kehadiran, dan hasil produksi bisa dicatat.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageProductionStages::route('/'),
        ];
    }
}
