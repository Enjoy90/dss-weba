<?php

namespace App\Filament\Actions;

use App\Enums\OrderStatus;
use App\Models\ProductionOrder;
use App\Services\OrderPauser;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The two buttons that pause and resume an order, shared by the order list and the order page (PRD F05).
 * The rules live in OrderPauser, so a request that skips the button is stopped there as well.
 */
class OrderPauseActions
{
    public static function pause(): Action
    {
        return Action::make('pauseOrder')
            ->label('Tunda')
            ->icon(Heroicon::OutlinedPauseCircle)
            ->visible(fn (ProductionOrder $record): bool => $record->status->isOpen() && Gate::allows('pause', $record))
            ->modalHeading(fn (ProductionOrder $record): string => 'Tunda '.$record->number)
            ->modalDescription('Order yang ditunda tidak ikut perhitungan peringkat, tidak mengambil stok bahan, dan kehilangan kunci serta label Prioritas Utama. Lama menunggunya tetap dihitung dari tanggal masuk.')
            ->modalSubmitActionLabel('Tunda order')
            ->schema([
                Textarea::make('reason')
                    ->label('Alasan penundaan')
                    ->required()
                    ->rows(2)
                    ->maxLength(255)
                    ->helperText('Misalnya menunggu bahan, mesin rusak, atau permintaan pelanggan.'),
            ])
            ->action(fn (ProductionOrder $record, array $data) => static::run(
                fn () => app(OrderPauser::class)->pause($record, auth()->user(), $data['reason'] ?? null),
                $record->number.' ditunda.',
                'Order tidak ditunda',
            ));
    }

    public static function resume(): Action
    {
        return Action::make('resumeOrder')
            ->label('Lanjutkan')
            ->icon(Heroicon::OutlinedPlayCircle)
            ->visible(fn (ProductionOrder $record): bool => $record->status === OrderStatus::Paused && Gate::allows('pause', $record))
            ->modalHeading(fn (ProductionOrder $record): string => 'Lanjutkan '.$record->number)
            ->modalDescription(fn (ProductionOrder $record): string => 'Ditunda dengan alasan: '.($record->pause_reason ?? '-').'. Order kembali ikut perhitungan peringkat dan alokasi bahan.')
            ->modalSubmitActionLabel('Lanjutkan order')
            ->fillForm(fn (ProductionOrder $record): array => ['to' => $record->outputs()->exists() ? OrderStatus::InProgress->value : OrderStatus::Queued->value])
            ->schema([
                Radio::make('to')
                    ->label('Kembali ke status')
                    ->options([
                        OrderStatus::Queued->value => OrderStatus::Queued->label(),
                        OrderStatus::InProgress->value => OrderStatus::InProgress->label(),
                    ])
                    ->required()
                    ->helperText('Pilih Dikerjakan bila pengerjaan sudah dimulai. Order Dikerjakan terkunci otomatis.'),
            ])
            ->action(fn (ProductionOrder $record, array $data) => static::run(
                fn () => app(OrderPauser::class)->resume($record, auth()->user(), OrderStatus::from($data['to'])),
                $record->number.' dilanjutkan.',
                'Order tidak dilanjutkan',
            ));
    }

    protected static function run(callable $change, string $success, string $failure): void
    {
        try {
            $change();
        } catch (ValidationException $exception) {
            Notification::make()->title($failure)->body(collect($exception->errors())->flatten()->first())->danger()->send();

            return;
        } catch (AuthorizationException) {
            Notification::make()->title('Anda tidak berhak mengubah status order')->danger()->send();

            return;
        }

        Notification::make()->title($success)->success()->send();
    }
}
