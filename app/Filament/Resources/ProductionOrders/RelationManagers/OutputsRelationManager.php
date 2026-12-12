<?php

namespace App\Filament\Resources\ProductionOrders\RelationManagers;

use App\Models\ProductionOrder;
use App\Models\ProductionOutput;
use App\Services\Production\OutputRecorder;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The output records of one order. A record is corrected or removed through OutputRecorder, which keeps the stock
 * and the order status in line. New records are written from the daily output page.
 */
class OutputsRelationManager extends RelationManager
{
    protected static string $relationship = 'outputs';

    protected static ?string $title = 'Hasil produksi';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['stage', 'recorder']))
            ->columns([
                TextColumn::make('output_date')->label('Tanggal')->date('d M Y')->sortable(),
                TextColumn::make('stage.name')->label('Tahap'),
                TextColumn::make('quantity')->label('Hasil')->suffix(' pasang')->alignEnd()->sortable(),
                TextColumn::make('notes')->label('Keterangan')->placeholder('-')->wrap(),
                TextColumn::make('recorder.name')->label('Dicatat oleh')->placeholder('-'),
            ])
            ->defaultSort('output_date', 'desc')
            ->paginated([10, 25])
            ->recordActions([
                Action::make('correct')
                    ->label('Ubah')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->modalHeading('Ubah hasil produksi')
                    ->modalSubmitActionLabel('Simpan')
                    ->visible(fn (ProductionOutput $record): bool => $this->canChange($record, 'update'))
                    ->fillForm(fn (ProductionOutput $record): array => ['quantity' => $record->quantity, 'notes' => $record->notes])
                    ->schema([
                        TextInput::make('quantity')->label('Hasil (pasang)')->required()->numeric()->integer()->minValue(1),
                        Textarea::make('notes')->label('Keterangan')->rows(2)->maxLength(255),
                    ])
                    ->action(fn (ProductionOutput $record, array $data) => $this->run(
                        fn () => app(OutputRecorder::class)->update($record, (int) $data['quantity'], $data['notes'] ?? null, auth()->user()),
                        'Hasil produksi diubah',
                    )),
                Action::make('remove')
                    ->label('Hapus')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Hapus catatan hasil')
                    ->modalDescription('Bahan yang tadinya dipakai oleh catatan ini dikembalikan ke stok.')
                    ->visible(fn (ProductionOutput $record): bool => $this->canChange($record, 'delete'))
                    ->action(fn (ProductionOutput $record) => $this->run(
                        fn () => app(OutputRecorder::class)->delete($record, auth()->user()),
                        'Catatan hasil dihapus',
                    )),
            ])
            ->emptyStateHeading('Belum ada hasil produksi')
            ->emptyStateDescription('Hasil dicatat dari menu Hasil Harian.');
    }

    protected function canChange(ProductionOutput $output, string $ability): bool
    {
        /** @var ProductionOrder $order */
        $order = $this->getOwnerRecord();

        return $order->status->isOpen() && auth()->user()->can($ability, $output);
    }

    /**
     * @param  callable(): mixed  $work
     */
    protected function run(callable $work, string $success): void
    {
        try {
            $work();
        } catch (ValidationException $exception) {
            Notification::make()->title('Perubahan ditolak')->body(collect($exception->errors())->flatten()->first())->danger()->send();

            return;
        }

        Notification::make()->title($success)->success()->send();
    }
}
