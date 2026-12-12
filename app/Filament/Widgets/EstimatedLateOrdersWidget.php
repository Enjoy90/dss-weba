<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\ProductionOrders\ProductionOrderResource;
use App\Models\ProductionOrder;
use App\Services\Evaluation\EvaluationEstimates;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * The orders the latest evaluation expects to finish after their deadline (PRD F22), the most days late first. It is an
 * early warning, unlike "Order terlambat terlama", which lists orders that are already past their deadline.
 */
class EstimatedLateOrdersWidget extends TableWidget
{
    public const LIMIT = 5;

    protected static bool $isLazy = false;

    protected static ?int $sort = 8;

    protected int|string|array $columnSpan = 1;

    /**
     * @var array<int, int>|null
     */
    protected ?array $late = null;

    /**
     * @return array<int, int> days late keyed by order id
     */
    protected function late(): array
    {
        return $this->late ??= array_slice(app(EvaluationEstimates::class)->lateOrders(), 0, self::LIMIT, true);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Diperkirakan telat')
            ->description('Order yang menurut evaluasi terbaru selesai setelah tenggat.')
            ->query(fn () => ProductionOrder::query()
                ->with('customer')
                ->whereKey(array_keys($this->late()))
                ->orderBy('deadline_date')
                ->orderBy('id'))
            ->columns([
                TextColumn::make('number')
                    ->label('Order')
                    ->description(fn (ProductionOrder $record): string => $record->customer->name)
                    ->url(fn (ProductionOrder $record): string => ProductionOrderResource::getUrl('view', ['record' => $record])),
                TextColumn::make('deadline_date')
                    ->label('Tenggat')
                    ->date('d/m/Y'),
                TextColumn::make('late_days')
                    ->label('Telat')
                    ->state(fn (ProductionOrder $record): string => ($this->late()[$record->id] ?? 0).' hari')
                    ->badge()
                    ->color('danger'),
            ])
            ->paginated(false)
            ->emptyStateHeading('Tidak ada order yang diperkirakan telat')
            ->emptyStateDescription('Semua order selesai sebelum tenggat menurut evaluasi terbaru, atau belum ada evaluasi.');
    }
}
