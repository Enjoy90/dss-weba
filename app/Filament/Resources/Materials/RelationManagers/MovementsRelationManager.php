<?php

namespace App\Filament\Resources\Materials\RelationManagers;

use App\Enums\MovementType;
use App\Models\MaterialMovement;
use App\Services\Production\MaterialStock;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class MovementsRelationManager extends RelationManager
{
    protected static string $relationship = 'movements';

    protected static ?string $title = 'Riwayat pergerakan stok';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['recorder', 'output.order']))
            ->columns([
                TextColumn::make('movement_date')->label('Tanggal')->date('d M Y')->sortable(),
                TextColumn::make('type')->label('Jenis')->badge()->formatStateUsing(fn (MovementType $state): string => $state->label())->color(fn (MovementType $state): string => $state->color()),
                TextColumn::make('quantity')
                    ->label('Jumlah')
                    ->state(function (MaterialMovement $record): string {
                        $quantity = (float) $record->quantity;

                        return ($quantity > 0 ? '+' : '-').MaterialStock::format(abs($quantity)).' '.$this->getOwnerRecord()->unit;
                    })
                    ->color(fn (MaterialMovement $record): string => (float) $record->quantity > 0 ? 'success' : 'gray')
                    ->alignEnd(),
                TextColumn::make('reason')->label('Keterangan')->placeholder('-')->wrap(),
                TextColumn::make('output.order.number')->label('Order')->placeholder('-'),
                TextColumn::make('recorder.name')->label('Dicatat oleh')->placeholder('-'),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('type')->label('Jenis')->options(collect(MovementType::cases())->mapWithKeys(fn (MovementType $type): array => [$type->value => $type->label()])->all()),
            ])
            ->paginated([10, 25])
            ->emptyStateHeading('Belum ada pergerakan stok');
    }
}
