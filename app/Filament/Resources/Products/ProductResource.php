<?php

namespace App\Filament\Resources\Products;

use App\Filament\Resources\Products\Pages\ManageProducts;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionStage;
use App\Services\Production\BillOfMaterialsWriter;
use App\Services\Production\StandardTimeWriter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?string $modelLabel = 'Produk';

    protected static ?string $pluralModelLabel = 'Produk';

    protected static ?string $navigationLabel = 'Produk';

    protected static string|UnitEnum|null $navigationGroup = 'Data Master';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('code')
                    ->label('Kode produk')
                    ->required()
                    ->maxLength(30)
                    ->unique(ignoreRecord: true),
                TextInput::make('name')
                    ->label('Nama produk')
                    ->required()
                    ->maxLength(150),
                TextInput::make('category')
                    ->label('Kategori')
                    ->maxLength(80),
                TextInput::make('unit_price')
                    ->label('Harga satuan')
                    ->numeric()
                    ->minValue(0)
                    ->prefix('Rp')
                    ->helperText('Per pasang. Dipakai untuk menghitung nilai order secara otomatis. Boleh dikosongkan.'),
                Toggle::make('is_active')
                    ->label('Produk aktif')
                    ->default(true)
                    ->helperText('Produk nonaktif tidak muncul di pilihan order baru, tetapi order lamanya tetap tampil.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withSum('stageTimes as standard_minutes', 'minutes_per_unit')
                ->withCount(['stageTimes as stage_times_count', 'materialLines as material_lines_count']))
            ->columns([
                TextColumn::make('code')
                    ->label('Kode')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Nama')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('category')
                    ->label('Kategori')
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('unit_price')
                    ->label('Harga satuan')
                    ->money('IDR', locale: 'id')
                    ->placeholder('-')
                    ->alignEnd()
                    ->sortable()
                    ->visible(fn (): bool => auth()->user()->canSeeOrderValue()),
                TextColumn::make('standard_minutes')
                    ->label('Waktu baku (menit per pasang)')
                    ->state(fn (Product $record): ?string => $record->stage_times_count > 0 ? number_format((float) $record->standard_minutes, 2, ',', '.') : null)
                    ->placeholder('-')
                    ->alignEnd(),
                TextColumn::make('completeness')
                    ->label('Kelengkapan')
                    ->badge()
                    ->state(fn (Product $record): array => [
                        static::isStageTimesComplete($record) ? 'Waktu baku lengkap' : 'Waktu baku belum lengkap',
                        $record->material_lines_count > 0 ? 'Daftar bahan ada' : 'Daftar bahan belum ada',
                    ])
                    ->color(fn (string $state): string => str_contains($state, 'belum') ? 'warning' : 'success'),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('category')
                    ->label('Kategori')
                    ->options(fn (): array => Product::query()
                        ->whereNotNull('category')
                        ->distinct()
                        ->orderBy('category')
                        ->pluck('category', 'category')
                        ->all()),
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
                    Action::make('standardTimes')
                        ->label('Waktu baku')
                        ->icon(Heroicon::OutlinedClock)
                        ->modalHeading(fn (Product $record): string => 'Waktu baku '.$record->name)
                        ->modalDescription('Menit kerja satu orang untuk menyelesaikan satu pasang di tiap tahap. Isi 0 bila produk tidak melalui tahap itu.')
                        ->modalSubmitActionLabel('Simpan')
                        ->visible(fn (Product $record): bool => auth()->user()->can('update', $record))
                        ->fillForm(fn (Product $record): array => ['minutes' => static::minutesFor($record)])
                        ->schema(fn (): array => ProductionStage::query()->active()->ordered()->get()->map(fn (ProductionStage $stage): TextInput => TextInput::make('minutes.'.$stage->id)
                            ->label($stage->name)
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(StandardTimeWriter::MAX_MINUTES)
                            ->required()
                            ->suffix('menit per pasang'))->all())
                        ->action(function (Product $record, array $data): void {
                            try {
                                $changed = app(StandardTimeWriter::class)->save($record, $data['minutes'], auth()->user());
                            } catch (ValidationException $exception) {
                                Notification::make()->title('Waktu baku tidak disimpan')->body(collect($exception->errors())->flatten()->first())->danger()->send();

                                return;
                            }

                            Notification::make()->title($changed === 0 ? 'Tidak ada perubahan untuk disimpan' : 'Waktu baku tersimpan')->success()->send();
                        }),
                    Action::make('materials')
                        ->label('Daftar bahan')
                        ->icon(Heroicon::OutlinedBeaker)
                        ->modalHeading(fn (Product $record): string => 'Daftar bahan '.$record->name)
                        ->modalDescription('Bahan yang dipakai untuk satu pasang, di tahap mana bahan itu dipakai. Daftar ini menentukan kesiapan bahan order dan stok yang berkurang saat hasil dicatat.')
                        ->modalSubmitActionLabel('Simpan')
                        ->modalWidth('4xl')
                        ->visible(fn (Product $record): bool => auth()->user()->can('update', $record))
                        ->fillForm(fn (Product $record): array => ['lines' => static::linesFor($record)])
                        ->schema([
                            Repeater::make('lines')
                                ->hiddenLabel()
                                ->addActionLabel('Tambah bahan')
                                ->defaultItems(0)
                                ->columns(3)
                                ->schema([
                                    Select::make('material_id')
                                        ->label('Bahan')
                                        ->required()
                                        ->searchable()
                                        ->options(fn (): array => Material::query()->active()->orderBy('name')->get()->mapWithKeys(fn (Material $material): array => [$material->id => $material->name.' ('.$material->unit.')'])->all()),
                                    Select::make('production_stage_id')
                                        ->label('Dipakai di tahap')
                                        ->required()
                                        ->options(fn (): array => ProductionStage::query()->active()->ordered()->pluck('name', 'id')->all()),
                                    TextInput::make('quantity_per_unit')
                                        ->label('Jumlah per pasang')
                                        ->required()
                                        ->numeric()
                                        ->minValue(0.0001),
                                ]),
                        ])
                        ->action(function (Product $record, array $data): void {
                            try {
                                $changed = app(BillOfMaterialsWriter::class)->save($record, $data['lines'] ?? [], auth()->user());
                            } catch (ValidationException $exception) {
                                Notification::make()->title('Daftar bahan tidak disimpan')->body(collect($exception->errors())->flatten()->first())->danger()->send();

                                return;
                            }

                            Notification::make()->title($changed ? 'Daftar bahan tersimpan' : 'Tidak ada perubahan untuk disimpan')->success()->send();
                        }),
                    Action::make('deactivate')
                        ->label('Nonaktifkan')
                        ->icon(Heroicon::OutlinedNoSymbol)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Nonaktifkan produk')
                        ->modalDescription('Produk tidak akan muncul di pilihan order baru. Order yang sudah ada tetap tampil.')
                        ->visible(fn (Product $record): bool => $record->is_active && auth()->user()->can('update', $record))
                        ->action(function (Product $record): void {
                            $record->update(['is_active' => false]);

                            Notification::make()->title('Produk dinonaktifkan')->success()->send();
                        }),
                    Action::make('activate')
                        ->label('Aktifkan')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->color('success')
                        ->visible(fn (Product $record): bool => ! $record->is_active && auth()->user()->can('update', $record))
                        ->action(function (Product $record): void {
                            $record->update(['is_active' => true]);

                            Notification::make()->title('Produk diaktifkan')->success()->send();
                        }),
                ]),
            ])
            ->emptyStateHeading('Belum ada produk')
            ->emptyStateDescription('Tambahkan produk lebih dulu supaya bisa dipilih saat membuat order.');
    }

    /**
     * Whether every active step has a standard time and the total is above zero (PRD F04).
     */
    protected static function isStageTimesComplete(Product $product): bool
    {
        return $product->hasCompleteStageTimes();
    }

    /**
     * The saved minutes per active step, empty for a step that has none yet.
     *
     * @return array<int, float|null>
     */
    protected static function minutesFor(Product $product): array
    {
        $saved = $product->stageTimes()->pluck('minutes_per_unit', 'production_stage_id');

        return ProductionStage::query()->active()->ordered()->pluck('id')
            ->mapWithKeys(fn (int $stageId): array => [$stageId => $saved->has($stageId) ? (float) $saved[$stageId] : null])
            ->all();
    }

    /**
     * The saved list of materials of a product as the rows of the form.
     *
     * @return array<int, array{material_id: int, production_stage_id: int, quantity_per_unit: float}>
     */
    protected static function linesFor(Product $product): array
    {
        return $product->materialLines()->get()
            ->map(fn ($line): array => [
                'material_id' => $line->material_id,
                'production_stage_id' => $line->production_stage_id,
                'quantity_per_unit' => (float) $line->quantity_per_unit,
            ])
            ->values()
            ->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageProducts::route('/'),
        ];
    }
}
