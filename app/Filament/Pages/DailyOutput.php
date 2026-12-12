<?php

namespace App\Filament\Pages;

use App\Enums\OrderStatus;
use App\Filament\Resources\ProductionOrders\ProductionOrderResource;
use App\Models\ProductionOrder;
use App\Models\ProductionOutput;
use App\Models\ProductionStage;
use App\Services\Production\OutputRecorder;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Where the supervisor writes down the pairs finished at each step (PRD F21). Every unfinished order shows how far
 * each step has come. The record action takes one day of several steps at once and refuses the whole entry if one
 * step breaks a rule, so a day is never half written.
 */
class DailyOutput extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'hasil-harian';

    protected static ?string $title = 'Catat Hasil Harian';

    protected static ?string $navigationLabel = 'Hasil Harian';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'Produksi';

    protected static ?int $navigationSort = 12;

    /**
     * @var array<int, array<int, int>>|null pairs done per order id per stage id
     */
    protected ?array $totals = null;

    /**
     * @var array<int, string>
     */
    protected array $lastDates = [];

    /**
     * @var array<int, Collection<int, ProductionStage>> the steps of a product, by product id
     */
    protected array $routes = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', ProductionOutput::class) ?? false;
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Catat pasang yang selesai di tiap tahap. Angka di tabel adalah jumlah kumulatif dibanding jumlah order. Hasil tahap berikutnya tidak boleh melebihi tahap sebelumnya. Stok bahan berkurang otomatis sesuai daftar bahan produk.';
    }

    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    #[Unexposed]
    public function table(Table $table): Table
    {
        $columns = [
            TextColumn::make('number')->label('Nomor')->searchable()->sortable(),
            TextColumn::make('product.name')->label('Produk')->description(fn (ProductionOrder $record): string => $record->customer->name),
            TextColumn::make('quantity')->label('Jumlah')->suffix(' pasang')->alignEnd()->sortable(),
            TextColumn::make('status')
                ->label('Status')
                ->badge()
                ->formatStateUsing(fn (OrderStatus $state): string => $state->label())
                ->color(fn (OrderStatus $state): string => $state->color()),
        ];

        foreach (ProductionStage::query()->active()->ordered()->get() as $stage) {
            $columns[] = TextColumn::make('stage_'.$stage->id)
                ->label($stage->name)
                ->alignEnd()
                ->state(fn (ProductionOrder $record): string => $this->route($record)->has($stage->id) ? $this->doneAt($record, $stage->id).' / '.$record->quantity : '-')
                ->color(fn (ProductionOrder $record): ?string => $this->route($record)->has($stage->id) && $this->doneAt($record, $stage->id) >= $record->quantity ? 'success' : null);
        }

        $columns[] = TextColumn::make('last_output')
            ->label('Terakhir dicatat')
            ->state(fn (ProductionOrder $record): ?string => $this->lastOutputDate($record)?->format('d M Y'))
            ->placeholder('Belum ada');

        return $table
            ->query(ProductionOrder::query()->unfinished()->with(['customer', 'product']))
            ->columns($columns)
            ->defaultSort('deadline_date')
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(collect(OrderStatus::cases())->filter(fn (OrderStatus $status): bool => $status->isUnfinished())->mapWithKeys(fn (OrderStatus $status): array => [$status->value => $status->label()])->all()),
            ])
            ->recordActionsPosition(RecordActionsPosition::BeforeColumns)
            ->recordActions([
                $this->recordAction(),
                Action::make('openOrder')
                    ->label('Buka order')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->iconButton()
                    ->tooltip('Buka order')
                    ->url(fn (ProductionOrder $record): string => ProductionOrderResource::getUrl('view', ['record' => $record])),
            ])
            ->emptyStateHeading('Tidak ada order yang belum selesai')
            ->emptyStateDescription('Order berstatus Antri, Dikerjakan, atau Ditunda tampil di sini.');
    }

    protected function recordAction(): Action
    {
        return Action::make('record')
            ->label('Catat hasil')
            ->icon(Heroicon::OutlinedPlus)
            ->modalHeading(fn (ProductionOrder $record): string => 'Catat hasil '.$record->number)
            ->modalDescription('Isi pasang yang selesai pada tanggal ini di tiap tahap. Tahap yang tidak ada hasilnya dikosongkan.')
            ->modalSubmitActionLabel('Simpan')
            ->modalWidth('lg')
            ->visible(fn (ProductionOrder $record): bool => $record->status->isOpen() && Gate::allows('create', ProductionOutput::class))
            ->fillForm(['date' => today()->toDateString()])
            ->schema(fn (ProductionOrder $record): array => [
                DatePicker::make('date')
                    ->label('Tanggal hasil')
                    ->required()
                    ->native(false)
                    ->displayFormat('d M Y')
                    ->minDate($record->order_date)
                    ->maxDate(today()),
                ...$this->route($record)->map(fn (ProductionStage $stage): TextInput => TextInput::make('quantities.'.$stage->id)
                    ->label($stage->name)
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->suffix('pasang')
                    ->helperText('Sudah '.$this->doneAt($record, $stage->id).' dari '.$record->quantity.' pasang'))->values()->all(),
                Textarea::make('notes')->label('Keterangan')->rows(2)->maxLength(255)->helperText('Boleh dikosongkan.'),
            ])
            ->action(fn (ProductionOrder $record, array $data) => $this->saveOutput($record, $data));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function saveOutput(ProductionOrder $order, array $data): void
    {
        $quantities = collect($data['quantities'] ?? [])->filter(fn (mixed $quantity): bool => filled($quantity) && (int) $quantity > 0);

        if ($quantities->isEmpty()) {
            Notification::make()->title('Hasil tidak disimpan')->body('Isi jumlah pasang untuk minimal satu tahap.')->danger()->send();

            return;
        }

        $recorder = app(OutputRecorder::class);
        $user = auth()->user();
        $date = Carbon::parse($data['date']);

        try {
            DB::transaction(function () use ($recorder, $order, $quantities, $date, $data, $user): void {
                foreach ($this->route($order) as $stage) {
                    if ($quantities->has($stage->id)) {
                        $recorder->record($order, $stage, $date, (int) $quantities[$stage->id], $data['notes'] ?? null, $user);
                    }
                }
            });
        } catch (ValidationException $exception) {
            Notification::make()->title('Hasil tidak disimpan')->body(collect($exception->errors())->flatten()->first())->danger()->send();

            return;
        }

        $this->totals = null;

        Notification::make()->title('Hasil '.$order->number.' tersimpan')->success()->send();
    }

    /**
     * @return Collection<int, ProductionStage>
     */
    protected function route(ProductionOrder $order): Collection
    {
        return $this->routes[$order->product_id] ??= app(OutputRecorder::class)->route($order);
    }

    protected function doneAt(ProductionOrder $order, int $stageId): int
    {
        return $this->totals()[$order->id][$stageId] ?? 0;
    }

    /**
     * @return array<int, array<int, int>>
     */
    protected function totals(): array
    {
        if ($this->totals !== null) {
            return $this->totals;
        }

        $this->totals = [];

        ProductionOutput::query()
            ->whereIn('production_order_id', ProductionOrder::query()->unfinished()->select('id'))
            ->selectRaw('production_order_id, production_stage_id, sum(quantity) as total, max(output_date) as last_date')
            ->groupBy('production_order_id', 'production_stage_id')
            ->get()
            ->each(function (ProductionOutput $row): void {
                $this->totals[$row->production_order_id][$row->production_stage_id] = (int) $row->total;
                $this->lastDates[$row->production_order_id] = max($this->lastDates[$row->production_order_id] ?? '', (string) $row->last_date);
            });

        return $this->totals;
    }

    protected function lastOutputDate(ProductionOrder $order): ?Carbon
    {
        $this->totals();

        return isset($this->lastDates[$order->id]) ? Carbon::parse($this->lastDates[$order->id]) : null;
    }
}
