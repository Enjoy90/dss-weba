<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Queued = 'queued';
    case InProgress = 'in_progress';
    case Paused = 'paused';
    case Done = 'done';
    case Canceled = 'canceled';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Antri',
            self::InProgress => 'Dikerjakan',
            self::Paused => 'Ditunda',
            self::Done => 'Selesai',
            self::Canceled => 'Dibatalkan',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Queued => 'gray',
            self::InProgress => 'info',
            self::Paused => 'warning',
            self::Done => 'success',
            self::Canceled => 'danger',
        };
    }

    /**
     * Open orders take part in the ranking. A paused order does not, until it is resumed (PRD F05).
     */
    public function isOpen(): bool
    {
        return $this === self::Queued || $this === self::InProgress;
    }

    /**
     * Not finished yet: open or paused. These still count as late once the deadline has passed.
     */
    public function isUnfinished(): bool
    {
        return $this->isOpen() || $this === self::Paused;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    public static function openValues(): array
    {
        return [self::Queued->value, self::InProgress->value];
    }

    /**
     * @return array<int, string>
     */
    public static function unfinishedValues(): array
    {
        return [...self::openValues(), self::Paused->value];
    }
}
