<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\ActivityLog;
use App\Models\ProductionOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Pauses an open order and resumes it again (PRD F05). Pausing needs a reason, releases every lock and
 * the Prioritas Utama label, and keeps the order out of the ranking until it is resumed. The waiting
 * time keeps counting from the order date, so the order does not lose its place in the queue.
 * Each action leaves exactly one row in the activity log.
 */
class OrderPauser
{
    public function pause(ProductionOrder $order, User $by, ?string $reason): void
    {
        Gate::forUser($by)->authorize('pause', $order);

        $reason = trim((string) $reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Alasan penundaan wajib diisi.']);
        }

        if (mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Alasan paling banyak 255 huruf.']);
        }

        if (! $order->status->isOpen()) {
            throw ValidationException::withMessages(['reason' => $order->status === OrderStatus::Paused
                ? 'Order ini sudah ditunda.'
                : 'Order yang sudah selesai atau dibatalkan tidak bisa ditunda.']);
        }

        DB::transaction(function () use ($order, $by, $reason): void {
            $old = $this->snapshot($order);

            $order->forceFill([
                'status' => OrderStatus::Paused,
                'pause_reason' => $reason,
                'paused_by' => $by->id,
                'paused_at' => now(),
                'updated_by' => $by->id,
            ]);

            $order->applyStatusRules();
            $order->saveQuietly();

            ActivityLog::record('order.paused', $order, $old, $this->snapshot($order) + ['reason' => $reason], $by);
        });
    }

    /**
     * Back to Antri, or to Dikerjakan when the work had already started.
     */
    public function resume(ProductionOrder $order, User $by, OrderStatus $to = OrderStatus::Queued): void
    {
        Gate::forUser($by)->authorize('pause', $order);

        if ($order->status !== OrderStatus::Paused) {
            throw ValidationException::withMessages(['status' => 'Order ini tidak sedang ditunda.']);
        }

        if (! $to->isOpen()) {
            throw ValidationException::withMessages(['status' => 'Order hanya bisa dilanjutkan ke Antri atau Dikerjakan.']);
        }

        DB::transaction(function () use ($order, $by, $to): void {
            $old = $this->snapshot($order);

            $order->forceFill([
                'status' => $to,
                'updated_by' => $by->id,
            ]);

            $order->applyStatusRules();
            $order->saveQuietly();

            ActivityLog::record('order.resumed', $order, $old, $this->snapshot($order), $by);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(ProductionOrder $order): array
    {
        return [
            'status' => $order->status->value,
            'pause_reason' => $order->pause_reason,
            'lock_type' => $order->lock_type->value,
            'priority' => $order->priority->value,
        ];
    }
}
