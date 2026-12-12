<?php

namespace App\Filament\Resources\Materials;

use App\Filament\Resources\Materials\Pages\ManageMaterials;
use App\Filament\Resources\Materials\Pages\ViewMaterial;
use App\Filament\Resources\Materials\RelationManagers\MovementsRelationManager;
use App\Models\Material;
use App\Models\ProductionOrder;
use App\Services\AssessmentResolver;
use App\Services\Production\MaterialStock;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The raw materials with their stock, lead time, and what the open orders still need (PRD F20). The stock is never
 * typed into the form. It changes through "Terima stok", "Stok opname", and the output of the orders.
 */
class MaterialResource extends Resource
{
    protected static ?string $model = Material::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $modelLabel = 'Bahan baku';

    protected static ?string $pluralModelLabel = 'Bahan baku dan stok';

    protected static ?string $navigationLabel = 'Bahan Baku dan Stok';

    protected static string|UnitEnum|null $navigationGroup = 'Data Master';

    protected static ?int $navigationSort = 40;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('code')
                    ->label('Kode bahan')
                    ->required()
                    ->maxLength(30)
                    ->unique(ignoreRecord: true),
                TextInput::make('name')
                    ->label('Nama bahan')
                    ->required()
                    ->maxLength(150),
                TextInput::make('unit')
                    ->label('Satuan')
                    ->required()
                    ->maxLength(20)
                    ->helperText('Misalnya meter, kg, gulung, pasang.'),
                TextInput::make('lead_time_days')
                    ->label('Lead time (hari)')
                    ->required()
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->maxValue(365)
                    ->helperText('Hari dari pemesanan sampai bahan tiba. Dipakai untuk menilai kesiapan bahan bila stok kurang.'),
                TextInput::make('minimum_stock')
                    ->label('Stok minimum')
                    ->numeric()
                    ->minValue(0)
                    ->default(0)
                    ->helperText('Stok di bawah angka ini diberi tanda. Isi 0 bila tidak dipakai.'),
                Toggle::make('is_active')
                    ->label('Bahan aktif')
                    ->default(true)
                    ->helperText('Bahan nonaktif tidak bisa dipilih untuk daftar bahan produk dan tidak menerima stok baru.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        $figures = null;
        $demand = function (Material $material) use (&$figures): array {
            $figures ??= AssessmentResolver::make()->figures();

            return $figures->demandFor($material);
        };

        return $table
            ->columns([
                TextColumn::make('code')->label('Kode')->searchable()->sortable(),
                TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                TextColumn::make('lead_time_days')->label('Lead time')->suffix(' hari')->alignEnd()->sortable(),
                TextColumn::make('stock_quantity')
                    ->label('Stok')
                    ->state(fn (Material $record): string => MaterialStock::format((float) $record->stock_quantity).' '.$record->unit)
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('need')
                    ->label('Kebutuhan order terbuka')
                    ->state(fn (Material $record): string => MaterialStock::format($demand($record)['need']).' '.$record->unit)
                    ->alignEnd(),
                TextColumn::make('shortage')
                    ->label('Kekurangan')
                    ->state(fn (Material $record): string => $demand($record)['shortage'] > 0 ? MaterialStock::format($demand($record)['shortage']).' '.$record->unit : '-')
                    ->color(fn (Material $record): ?string => $demand($record)['shortage'] > 0 ? 'danger' : null)
                    ->alignEnd(),
                TextColumn::make('condition')
                    ->label('Kondisi')
                    ->badge()
                    ->state(fn (Material $record): string => static::conditionOf($record, $demand($record)['shortage']))
                    ->color(fn (string $state): string => match ($state) {
                        'Kurang untuk order' => 'danger',
                        'Di bawah minimum' => 'warning',
                        default => 'success',
                    }),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->defaultSort('name')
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
                    ViewAction::make()->label('Lihat rincian'),
                    Action::make('receive')
                        ->label('Terima stok')
                        ->icon(Heroicon::OutlinedArrowDownTray)
                        ->modalHeading(fn (Material $record): string => 'Terima stok '.$record->name)
                        ->modalDescription('Catat bahan yang datang dari pemasok. Jumlah ini ditambahkan ke stok.')
                        ->modalSubmitActionLabel('Simpan')
                        ->visible(fn (Material $record): bool => $record->is_active && auth()->user()->can('adjustStock', $record))
                        ->fillForm(['date' => today()->toDateString()])
                        ->schema(fn (Material $record): array => [
                            DatePicker::make('date')->label('Tanggal terima')->required()->native(false)->displayFormat('d M Y')->maxDate(today()),
                            TextInput::make('quantity')->label('Jumlah diterima')->required()->numeric()->minValue(0.0001)->suffix($record->unit),
                            Textarea::make('reason')->label('Keterangan')->rows(2)->maxLength(255)->helperText('Misalnya nomor surat jalan. Boleh dikosongkan.'),
                        ])
                        ->action(fn (Material $record, array $data) => static::runStockAction(
                            fn () => app(MaterialStock::class)->receive($record, (float) $data['quantity'], Carbon::parse($data['date']), $data['reason'] ?? null, auth()->user()),
                            'Stok bertambah',
                        )),
                    Action::make('adjust')
                        ->label('Stok opname')
                        ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                        ->modalHeading(fn (Material $record): string => 'Stok opname '.$record->name)
                        ->modalDescription(fn (Material $record): string => 'Isi jumlah hasil hitung di gudang. Stok di sistem saat ini '.MaterialStock::format((float) $record->stock_quantity).' '.$record->unit.', selisihnya dicatat sebagai penyesuaian.')
                        ->modalSubmitActionLabel('Simpan')
                        ->visible(fn (Material $record): bool => auth()->user()->can('adjustStock', $record))
                        ->fillForm(fn (Material $record): array => ['date' => today()->toDateString(), 'quantity' => (float) $record->stock_quantity])
                        ->schema(fn (Material $record): array => [
                            DatePicker::make('date')->label('Tanggal hitung')->required()->native(false)->displayFormat('d M Y')->maxDate(today()),
                            TextInput::make('quantity')->label('Stok hasil hitung')->required()->numeric()->minValue(0)->suffix($record->unit),
                            Textarea::make('reason')->label('Alasan penyesuaian')->required()->rows(2)->maxLength(255),
                        ])
                        ->action(fn (Material $record, array $data) => static::runStockAction(
                            fn () => app(MaterialStock::class)->adjustTo($record, (float) $data['quantity'], Carbon::parse($data['date']), $data['reason'] ?? null, auth()->user()),
                            'Stok disesuaikan',
                        )),
                    EditAction::make()->label('Ubah'),
                ]),
            ])
            ->recordUrl(fn (Material $record): string => static::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('Belum ada bahan baku')
            ->emptyStateDescription('Tambahkan bahan baku, lalu isi daftar bahan di tiap produk supaya kesiapan bahan order bisa dihitung.');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Stok')
                    ->columns(4)
                    ->schema([
                        TextEntry::make('stock_quantity')
                            ->label('Stok saat ini')
                            ->state(fn (Material $record): string => MaterialStock::format((float) $record->stock_quantity).' '.$record->unit),
                        TextEntry::make('minimum_stock')
                            ->label('Stok minimum')
                            ->state(fn (Material $record): string => MaterialStock::format((float) $record->minimum_stock).' '.$record->unit),
                        TextEntry::make('lead_time_days')->label('Lead time')->suffix(' hari'),
                        TextEntry::make('is_active')->label('Status')->badge()->state(fn (Material $record): string => $record->is_active ? 'Aktif' : 'Nonaktif')->color(fn (string $state): string => $state === 'Aktif' ? 'success' : 'gray'),
                    ]),
                Section::make('Kebutuhan order terbuka')
                    ->description('Stok dibagi ke order yang terbuka berurutan: yang sedang dikerjakan lebih dulu, lalu tenggat terdekat, lalu yang paling lama masuk.')
                    ->schema([
                        RepeatableEntry::make('demand')
                            ->hiddenLabel()
                            ->state(fn (Material $record): array => static::demandRows($record))
                            ->placeholder('Tidak ada order terbuka yang memakai bahan ini.')
                            ->columns(4)
                            ->schema([
                                TextEntry::make('order')->label('Order'),
                                TextEntry::make('need')->label('Dibutuhkan'),
                                TextEntry::make('allocated')->label('Tertutup stok'),
                                TextEntry::make('shortage')->label('Kurang')->color(fn (string $state): ?string => $state === '-' ? null : 'danger'),
                            ]),
                    ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            MovementsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageMaterials::route('/'),
            'view' => ViewMaterial::route('/{record}'),
        ];
    }

    /**
     * @return array<int, array{order: string, need: string, allocated: string, shortage: string}>
     */
    protected static function demandRows(Material $material): array
    {
        $demand = AssessmentResolver::make()->figures()->demandFor($material);
        $orders = ProductionOrder::query()->whereIn('id', collect($demand['orders'])->pluck('order_id'))->get()->keyBy('id');

        return collect($demand['orders'])->map(fn (array $row): array => [
            'order' => ($orders[$row['order_id']]->number ?? '-'),
            'need' => MaterialStock::format($row['need']).' '.$material->unit,
            'allocated' => MaterialStock::format($row['allocated']).' '.$material->unit,
            'shortage' => $row['shortage'] > 0 ? MaterialStock::format($row['shortage']).' '.$material->unit : '-',
        ])->values()->all();
    }

    protected static function conditionOf(Material $material, float $shortage): string
    {
        return match (true) {
            $shortage > 0 => 'Kurang untuk order',
            $material->isBelowMinimum() => 'Di bawah minimum',
            default => 'Cukup',
        };
    }

    /**
     * @param  callable(): mixed  $work
     */
    protected static function runStockAction(callable $work, string $success): void
    {
        try {
            $work();
        } catch (ValidationException $exception) {
            Notification::make()->title('Stok tidak diubah')->body(collect($exception->errors())->flatten()->first())->danger()->send();

            return;
        }

        Notification::make()->title($success)->success()->send();
    }
}
