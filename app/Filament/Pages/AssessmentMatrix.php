<?php

namespace App\Filament\Pages;

use App\Enums\AssessmentSource;
use App\Enums\Completeness;
use App\Enums\ValueSource;
use App\Filament\Resources\ProductionOrders\ProductionOrderResource;
use App\Models\Assessment;
use App\Models\Criterion;
use App\Models\Customer;
use App\Models\ProductionOrder;
use App\Services\AssessmentFormatter;
use App\Services\AssessmentResolver;
use App\Services\AssessmentWriter;
use App\Services\Production\MaterialStock;
use App\Services\ResolvedValue;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Matrix of the open orders (rows) against the active criteria (columns). Every cell shows the raw value,
 * the 1 to 5 score it converts to and where the value comes from.
 */
class AssessmentMatrix extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'penilaian-order';

    protected static ?string $title = 'Penilaian Order';

    protected static ?string $navigationLabel = 'Penilaian Order';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = 'Produksi';

    protected static ?int $navigationSort = 20;

    /**
     * Lets a link, such as a dashboard card, open the page with a filter already on.
     *
     * @var array<string, mixed>|null
     */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    /**
     * @var array<int, Collection<int, ResolvedValue>>
     */
    protected array $resolvedMemo = [];

    protected ?Collection $activeCriteria = null;

    protected ?AssessmentResolver $resolverInstance = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', Assessment::class) ?? false;
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Semua nilai dihitung otomatis dari data order dan data produksi, dan selalu terbaru. Klik nilai C3, C4, atau C5 untuk melihat cara menghitungnya. Klik urgensi untuk menimpanya. Tanda segitiga berarti hasil produksi atau kehadiran sudah lama tidak dicatat.';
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
            TextColumn::make('number')
                ->label('Nomor')
                ->searchable()
                ->sortable(),
            TextColumn::make('customer.name')
                ->label('Pelanggan')
                ->searchable(),
            TextColumn::make('completeness')
                ->label('Kelengkapan')
                ->badge()
                ->state(fn (ProductionOrder $record): string => $this->completenessOf($record)->label())
                ->color(fn (ProductionOrder $record): string => $this->completenessOf($record)->color()),
        ];

        foreach ($this->visibleCriteria() as $criterion) {
            $columns[] = $this->criterionColumn($criterion);
        }

        return $table
            ->query(ProductionOrder::query()->open()->with(['customer', 'assessments.updater']))
            ->columns($columns)
            ->defaultSort('deadline_date')
            ->filters([
                Filter::make('incomplete')
                    ->label('Belum lengkap')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereKey(
                        $this->resolver()->orderIdsWith(Completeness::Incomplete, $this->allActiveCriteria()),
                    )),
                Filter::make('stale')
                    ->label('Perlu diperbarui')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereKey(
                        $this->resolver()->orderIdsWith(Completeness::Stale, $this->allActiveCriteria()),
                    )),
            ])
            ->recordActionsPosition(RecordActionsPosition::BeforeColumns)
            ->recordActions([
                Action::make('openOrder')
                    ->label('Buka order')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->iconButton()
                    ->tooltip('Buka order')
                    ->url(fn (ProductionOrder $record): string => ProductionOrderResource::getUrl('view', ['record' => $record])),
            ])
            ->emptyStateHeading('Belum ada order yang dinilai')
            ->emptyStateDescription('Order berstatus Antri atau Dikerjakan tampil di sini. Tambahkan order lebih dulu di menu Order Produksi.');
    }

    protected function criterionColumn(Criterion $criterion): TextColumn
    {
        return TextColumn::make('c_'.$criterion->id)
            ->label($criterion->code)
            ->extraHeaderAttributes(['title' => $criterion->name])
            ->state(fn (ProductionOrder $record): string => $this->rawText($record, $criterion))
            ->description(fn (ProductionOrder $record): string => $this->describe($this->valueOf($record, $criterion)))
            ->color(fn (ProductionOrder $record): ?string => $this->cellColor($this->valueOf($record, $criterion)))
            ->icon(fn (ProductionOrder $record): ?Heroicon => $this->cellIcon($this->valueOf($record, $criterion)))
            ->action($this->cellAction($criterion));
    }

    protected function rawText(ProductionOrder $order, Criterion $criterion): string
    {
        $value = $this->valueOf($order, $criterion);

        return $value->raw === null && $value->detail !== null ? 'Belum bisa dihitung' : AssessmentFormatter::raw($criterion, $value->raw);
    }

    protected function cellAction(Criterion $criterion): Action
    {
        if (in_array($criterion->value_source, [ValueSource::MaterialReadiness, ValueSource::RemainingWork, ValueSource::Progress], true)) {
            return $this->detailAction($criterion);
        }

        return Action::make('edit_'.$criterion->id)
            ->label('Ubah nilai '.$criterion->code)
            ->modalHeading(fn (ProductionOrder $record): string => 'Nilai '.$criterion->code.' untuk '.$record->number)
            ->modalDescription($criterion->name.($criterion->unit ? ' ('.$criterion->unit.')' : ''))
            ->modalSubmitActionLabel('Simpan nilai')
            ->hidden(fn (ProductionOrder $record): bool => ! $this->canEditCell($record, $criterion))
            ->fillForm(fn (ProductionOrder $record): array => $this->formState($record, $criterion))
            ->schema(fn (ProductionOrder $record): array => $this->formSchema($record, $criterion))
            ->action(fn (ProductionOrder $record, array $data) => $this->saveCell($record, $criterion, $data));
    }

    /**
     * A read-only window that shows how a value worked out from the production data was reached.
     */
    protected function detailAction(Criterion $criterion): Action
    {
        return Action::make('detail_'.$criterion->id)
            ->label('Rincian '.$criterion->code)
            ->modalHeading(fn (ProductionOrder $record): string => $criterion->name.' untuk '.$record->number)
            ->modalDescription(fn (ProductionOrder $record): ?string => $this->valueOf($record, $criterion)->detail['summary'] ?? null)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup')
            ->modalWidth('4xl')
            ->schema(fn (ProductionOrder $record): array => [
                View::make('filament.evaluations.table')->viewData($this->detailTable($this->valueOf($record, $criterion))),
            ]);
    }

    /**
     * @return array{headings: array<int, string>, rows: array<int, array<int, string>>, note: ?string, empty: string}
     */
    protected function detailTable(ResolvedValue $value): array
    {
        $detail = $value->detail ?? ['kind' => '', 'rows' => [], 'warnings' => []];
        $format = fn (float|int $number): string => MaterialStock::format((float) $number);
        $source = fn (string $source): string => match ($source) {
            'recorded' => 'dicatat hari ini',
            'carried' => 'kehadiran terakhir',
            default => 'jumlah tetap',
        };

        [$headings, $rows] = match ($detail['kind']) {
            'materials' => [
                ['Bahan', 'Lead time', 'Dibutuhkan', 'Tertutup stok', 'Kurang'],
                array_map(fn (array $row): array => [
                    $row['name'], $row['lead_time_days'].' hari', $format($row['need']).' '.$row['unit'], $format($row['allocated']).' '.$row['unit'], $row['shortage'] > 0 ? $format($row['shortage']).' '.$row['unit'] : '-',
                ], $detail['rows']),
            ],
            'work' => [
                ['Tahap', 'Waktu baku (menit)', 'Pekerja hadir', 'Selesai', 'Sisa', 'Sisa jam'],
                array_map(fn (array $row): array => [
                    $row['name'], $format($row['minutes']), $row['workers'].' ('.$source($row['worker_source']).')', $row['done'].' pasang', $row['remaining'].' pasang', $format($row['hours']),
                ], $detail['rows']),
            ],
            default => [
                ['Tahap', 'Waktu baku (menit)', 'Selesai', 'Sisa'],
                array_map(fn (array $row): array => [
                    $row['name'], $format($row['minutes']), $row['done'].' pasang', $row['remaining'].' pasang',
                ], $detail['rows']),
            ],
        };

        return [
            'headings' => $headings,
            'rows' => $rows,
            'note' => $detail['warnings'] === [] ? null : implode(' ', $detail['warnings']),
            'empty' => $detail['summary'] ?? 'Tidak ada rincian.',
        ];
    }

    /**
     * @return array<int, mixed>
     */
    protected function formSchema(ProductionOrder $order, Criterion $criterion): array
    {
        if ($criterion->value_source === ValueSource::CustomerUrgency) {
            return [
                TextEntry::make('customer_urgency')
                    ->label('Urgensi pelanggan saat ini')
                    ->state(Customer::URGENCY_LABELS[$this->resolver()->categories()->for($order->customer)->level()] ?? '-'),
                Toggle::make('override')
                    ->label('Timpa urgensi pelanggan untuk order ini')
                    ->helperText('Matikan untuk kembali memakai urgensi pelanggan.')
                    ->live(),
                Select::make('value')
                    ->label('Urgensi untuk order ini')
                    ->options(Customer::URGENCY_LABELS)
                    ->native(false)
                    ->visible(fn (Get $get): bool => (bool) $get('override'))
                    ->required(fn (Get $get): bool => (bool) $get('override')),
                TextInput::make('reason')
                    ->label('Alasan menimpa')
                    ->maxLength(255)
                    ->visible(fn (Get $get): bool => (bool) $get('override'))
                    ->required(fn (Get $get): bool => (bool) $get('override')),
            ];
        }

        $field = TextInput::make('value')
            ->label('Nilai')
            ->numeric()
            ->suffix($this->unitSuffix($criterion))
            ->helperText($this->lastUpdatedNote($order, $criterion));

        [$min, $max] = $this->bounds($criterion);

        if ($min !== null) {
            $field->minValue($min);
        }

        if ($max !== null) {
            $field->maxValue($max);
        }

        return [$field];
    }

    /**
     * @return array<string, mixed>
     */
    protected function formState(ProductionOrder $order, Criterion $criterion): array
    {
        $resolved = $this->valueOf($order, $criterion);

        if ($criterion->value_source === ValueSource::CustomerUrgency) {
            return [
                'override' => $resolved->source === AssessmentSource::Override,
                'value' => $resolved->source === AssessmentSource::Override ? (int) $resolved->raw : null,
                'reason' => $resolved->overrideReason,
            ];
        }

        return ['value' => $resolved->raw];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function saveCell(ProductionOrder $order, Criterion $criterion, array $data): void
    {
        abort_unless($this->canEditCell($order, $criterion), 403);

        $user = auth()->user();
        $writer = app(AssessmentWriter::class);

        try {
            if ($criterion->value_source === ValueSource::CustomerUrgency) {
                if ($data['override'] ?? false) {
                    $writer->override($order, $criterion, (float) $data['value'], $data['reason'] ?? null, $user);
                } else {
                    $writer->clearOverride($order, $criterion, $user);
                }
            } else {
                $value = $data['value'] ?? null;

                $writer->setManual($order, $criterion, $value === null || $value === '' ? null : (float) $value, $user);
            }
        } catch (ValidationException $exception) {
            Notification::make()
                ->title('Nilai tidak disimpan')
                ->body(collect($exception->errors())->flatten()->first())
                ->danger()
                ->send();

            return;
        }

        $this->resolvedMemo = [];

        Notification::make()->title('Nilai '.$criterion->code.' disimpan')->success()->send();
    }

    protected function canEditCell(ProductionOrder $order, Criterion $criterion): bool
    {
        if (! Gate::allows('updateValue', [Assessment::class, $criterion])) {
            return false;
        }

        return $criterion->value_source === ValueSource::CustomerUrgency
            || app(AssessmentWriter::class)->isManualFor($order, $criterion);
    }

    protected function describe(ResolvedValue $value): string
    {
        $score = $value->score === null ? 'Skala -' : 'Skala '.$value->score;
        $isProduction = $value->detail !== null;

        $source = match (true) {
            $value->source === AssessmentSource::Empty => $isProduction ? 'belum bisa dihitung' : 'belum diisi',
            $value->stale => $isProduction ? 'otomatis, data perlu diperbarui' : 'manual, perlu diperbarui',
            default => strtolower($value->source->label()),
        };

        return $score.', '.$source;
    }

    protected function cellColor(ResolvedValue $value): ?string
    {
        return match (true) {
            $value->source === AssessmentSource::Empty => 'danger',
            $value->stale => 'warning',
            default => null,
        };
    }

    protected function cellIcon(ResolvedValue $value): ?Heroicon
    {
        return match (true) {
            $value->source === AssessmentSource::Empty => Heroicon::OutlinedExclamationCircle,
            $value->stale => Heroicon::OutlinedExclamationTriangle,
            default => null,
        };
    }

    protected function valueOf(ProductionOrder $order, Criterion $criterion): ResolvedValue
    {
        return $this->resolvedFor($order)->get($criterion->id);
    }

    protected function completenessOf(ProductionOrder $order): Completeness
    {
        return $this->resolver()->completeness($this->resolvedFor($order));
    }

    /**
     * @return Collection<int, ResolvedValue>
     */
    protected function resolvedFor(ProductionOrder $order): Collection
    {
        return $this->resolvedMemo[$order->id] ??= $this->resolver()->resolveAll($order, $this->allActiveCriteria());
    }

    /**
     * Every active criterion, used to judge completeness whatever the viewer is allowed to see.
     *
     * @return Collection<int, Criterion>
     */
    protected function allActiveCriteria(): Collection
    {
        return $this->activeCriteria ??= Criterion::query()->active()->ordered()->with('scales')->get();
    }

    /**
     * @return Collection<int, Criterion>
     */
    protected function visibleCriteria(): Collection
    {
        return $this->allActiveCriteria()
            ->filter(fn (Criterion $criterion): bool => Gate::allows('viewCriterion', [Assessment::class, $criterion]))
            ->values();
    }

    protected function resolver(): AssessmentResolver
    {
        return $this->resolverInstance ??= AssessmentResolver::make();
    }

    /**
     * @return array{0: ?int, 1: ?int}
     */
    protected function bounds(Criterion $criterion): array
    {
        return match ($criterion->unit) {
            'persen' => [0, 100],
            'jam', 'rupiah', 'hari' => [0, null],
            'tingkat' => [1, 5],
            default => [null, null],
        };
    }

    protected function unitSuffix(Criterion $criterion): ?string
    {
        return match ($criterion->unit) {
            'persen' => '%',
            'rupiah' => 'Rp',
            null, '' => null,
            default => $criterion->unit,
        };
    }

    protected function lastUpdatedNote(ProductionOrder $order, Criterion $criterion): ?string
    {
        $assessment = $order->assessments->firstWhere('criterion_id', $criterion->id);

        if ($assessment === null || $assessment->value_updated_at === null) {
            return 'Belum pernah diisi. Kosongkan lalu simpan untuk membiarkannya kosong.';
        }

        $who = $assessment->updater?->name;

        return 'Terakhir diperbarui '.$assessment->value_updated_at->translatedFormat('d M Y').($who ? ' oleh '.$who : '').'. Kosongkan lalu simpan untuk menghapus nilai.';
    }
}
