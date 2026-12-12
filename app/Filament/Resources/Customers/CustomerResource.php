<?php

namespace App\Filament\Resources\Customers;

use App\Filament\Resources\Customers\Pages\ManageCustomers;
use App\Models\Customer;
use App\Services\Customers\CustomerCategories;
use App\Services\Customers\CustomerCategory;
use App\Services\Customers\CustomerCategoryWriter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?string $modelLabel = 'Pelanggan';

    protected static ?string $pluralModelLabel = 'Pelanggan';

    protected static ?string $navigationLabel = 'Pelanggan';

    protected static string|UnitEnum|null $navigationGroup = 'Data Master';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('code')
                    ->label('Kode pelanggan')
                    ->required()
                    ->maxLength(30)
                    ->unique(ignoreRecord: true),
                TextInput::make('name')
                    ->label('Nama pelanggan')
                    ->required()
                    ->maxLength(150),
                TextInput::make('contact')
                    ->label('Kontak')
                    ->helperText('Nomor telepon atau email. Boleh dikosongkan.')
                    ->maxLength(100),
                Toggle::make('is_active')
                    ->label('Pelanggan aktif')
                    ->default(true)
                    ->helperText('Pelanggan nonaktif tidak muncul di pilihan order baru, tetapi order lamanya tetap tampil.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        $categories = null;
        $categoryOf = function (Customer $customer) use (&$categories): CustomerCategory {
            $categories ??= CustomerCategories::make();

            return $categories->for($customer);
        };

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount([
                'orders as active_orders_count' => fn (Builder $orders) => $orders->open(),
            ]))
            ->columns([
                TextColumn::make('code')
                    ->label('Kode')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Nama')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('contact')
                    ->label('Kontak')
                    ->placeholder('-'),
                TextColumn::make('category')
                    ->label('Kategori')
                    ->badge()
                    ->state(fn (Customer $record): string => Customer::URGENCY_LABELS[$categoryOf($record)->level()] ?? (string) $categoryOf($record)->level())
                    ->description(fn (Customer $record): ?string => $categoryOf($record)->isOverridden() ? 'Ditimpa: '.Str::limit((string) $categoryOf($record)->overrideReason, 45) : 'Dari riwayat order')
                    ->tooltip(fn (Customer $record): ?string => $categoryOf($record)->isOverridden() ? (string) $categoryOf($record)->overrideReason : null)
                    ->color(fn (Customer $record): string => match (true) {
                        $categoryOf($record)->level() >= 5 => 'danger',
                        $categoryOf($record)->level() === 4 => 'warning',
                        $categoryOf($record)->level() === 3 => 'gray',
                        default => 'success',
                    }),
                TextColumn::make('orders_12m')
                    ->label('Order 12 bulan')
                    ->state(fn (Customer $record): string => number_format($categoryOf($record)->orders, 0, ',', '.'))
                    ->description(fn (Customer $record): string => number_format($categoryOf($record)->pairs, 0, ',', '.').' pasang')
                    ->alignEnd(),
                TextColumn::make('active_orders_count')
                    ->label('Order aktif')
                    ->alignEnd()
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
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
                    EditAction::make()->label('Ubah'),
                    Action::make('overrideCategory')
                        ->label('Timpa kategori')
                        ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                        ->visible(fn (Customer $record): bool => auth()->user()->can('overrideCategory', $record))
                        ->modalHeading(fn (Customer $record): string => 'Timpa kategori '.$record->name)
                        ->modalDescription(fn (Customer $record): string => 'Kategori hitungan saat ini: '.Customer::URGENCY_LABELS[$categoryOf($record)->calculated].'. Penimpaan tercatat di log dan nilai C2 order aktif pelanggan ini ikut berubah.')
                        ->modalSubmitActionLabel('Simpan penimpaan')
                        ->fillForm(fn (Customer $record): array => ['level' => $record->urgency_level ?? $categoryOf($record)->calculated, 'reason' => $record->urgency_reason])
                        ->schema([
                            Select::make('level')->label('Kategori')->options(Customer::URGENCY_LABELS)->required()->native(false),
                            Textarea::make('reason')->label('Alasan penimpaan')->required()->rows(2)->maxLength(255)->helperText('Misalnya pelanggan baru yang bernilai strategis.'),
                        ])
                        ->action(fn (Customer $record, array $data) => static::runCategory(
                            fn () => app(CustomerCategoryWriter::class)->override($record, (int) $data['level'], $data['reason'] ?? null, auth()->user()),
                            'Kategori '.$record->name.' ditimpa',
                        )),
                    Action::make('restoreCategory')
                        ->label('Kembalikan ke hitungan')
                        ->icon(Heroicon::OutlinedArrowUturnLeft)
                        ->visible(fn (Customer $record): bool => $record->urgency_level !== null && auth()->user()->can('overrideCategory', $record))
                        ->requiresConfirmation()
                        ->modalHeading(fn (Customer $record): string => 'Kembalikan kategori '.$record->name)
                        ->modalDescription('Kategori kembali dihitung dari riwayat order 12 bulan terakhir.')
                        ->action(fn (Customer $record) => static::runCategory(
                            fn () => app(CustomerCategoryWriter::class)->restore($record, auth()->user()),
                            'Kategori '.$record->name.' kembali ke hitungan',
                        )),
                    Action::make('deactivate')
                        ->label('Nonaktifkan')
                        ->icon(Heroicon::OutlinedNoSymbol)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Nonaktifkan pelanggan')
                        ->modalDescription('Pelanggan tidak akan muncul di pilihan order baru. Order yang sudah ada tetap tampil.')
                        ->visible(fn (Customer $record): bool => $record->is_active && auth()->user()->can('update', $record))
                        ->action(function (Customer $record): void {
                            $record->update(['is_active' => false]);

                            Notification::make()->title('Pelanggan dinonaktifkan')->success()->send();
                        }),
                    Action::make('activate')
                        ->label('Aktifkan')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->color('success')
                        ->visible(fn (Customer $record): bool => ! $record->is_active && auth()->user()->can('update', $record))
                        ->action(function (Customer $record): void {
                            $record->update(['is_active' => true]);

                            Notification::make()->title('Pelanggan diaktifkan')->success()->send();
                        }),
                ]),
            ])
            ->emptyStateHeading('Belum ada pelanggan')
            ->emptyStateDescription('Tambahkan pelanggan lebih dulu supaya bisa dipilih saat membuat order.');
    }

    /**
     * @param  callable(): mixed  $work
     */
    protected static function runCategory(callable $work, string $success): void
    {
        try {
            $work();
        } catch (ValidationException $exception) {
            Notification::make()->title('Kategori tidak diubah')->body(collect($exception->errors())->flatten()->first())->danger()->send();

            return;
        }

        Notification::make()->title($success)->success()->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCustomers::route('/'),
        ];
    }
}
