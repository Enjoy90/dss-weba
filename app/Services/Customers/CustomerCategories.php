<?php

namespace App\Services\Customers;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\ProductionOrder;
use App\Models\Setting;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Works out the category of customers from the orders of the last 12 months that were not canceled (PRD 7.10).
 * Two measures, the number of orders and the total pairs, each give a score from 1 to 5 against the limits in the
 * settings. The category is the average of the two scores, rounded half up. The figures of every customer are read
 * in one query, so a page or a calculation with many orders does not ask the database once per order.
 */
final class CustomerCategories
{
    public const MONTHS = 12;

    /**
     * Lowest value for scores 5, 4, 3, and 2. Anything below the last limit scores 1. These are sample limits (K-20).
     *
     * @var array<string, array<int, int>>
     */
    public const DEFAULT_LIMITS = [
        'orders' => [5 => 12, 4 => 8, 3 => 4, 2 => 2],
        'pairs' => [5 => 20000, 4 => 10000, 3 => 5000, 2 => 1000],
    ];

    public const NAMES = [
        5 => 'Utama',
        4 => 'Tetap',
        3 => 'Reguler',
        2 => 'Sesekali',
        1 => 'Baru',
    ];

    /**
     * @var array<int, array{orders: int, pairs: int}>
     */
    private array $history;

    /**
     * @param  array<string, array<int, int>>  $limits
     */
    private function __construct(private readonly array $limits, private readonly Carbon $today)
    {
        $this->history = ProductionOrder::query()
            ->where('status', '!=', OrderStatus::Canceled->value)
            ->whereDate('order_date', '>=', $this->since()->toDateString())
            ->whereDate('order_date', '<=', $this->today->toDateString())
            ->selectRaw('customer_id, count(*) as order_count, sum(quantity) as pair_count')
            ->groupBy('customer_id')
            ->get()
            ->mapWithKeys(fn (ProductionOrder $row): array => [(int) $row->customer_id => ['orders' => (int) $row->order_count, 'pairs' => (int) $row->pair_count]])
            ->all();
    }

    public static function make(?CarbonInterface $today = null): self
    {
        return new self(self::limits(), Carbon::instance($today ?? today())->startOfDay());
    }

    /**
     * The limits from the settings, with the default for any that is missing.
     *
     * @return array<string, array<int, int>>
     */
    public static function limits(): array
    {
        $limits = [];

        foreach (self::DEFAULT_LIMITS as $measure => $scores) {
            foreach ($scores as $score => $default) {
                $limits[$measure][$score] = (int) Setting::get("category_{$measure}_{$score}", $default);
            }
        }

        return $limits;
    }

    /**
     * @param  array<int, int>  $limits  lowest value for scores 5, 4, 3, and 2
     */
    public static function scoreOf(int $value, array $limits): int
    {
        foreach ([5, 4, 3, 2] as $score) {
            if ($value >= $limits[$score]) {
                return $score;
            }
        }

        return 1;
    }

    /**
     * The average of the two scores, rounded half up: 2.5 becomes 3.
     */
    public static function averageOf(int $orderScore, int $pairScore): int
    {
        return (int) floor(($orderScore + $pairScore) / 2 + 0.5);
    }

    public function for(Customer $customer): CustomerCategory
    {
        $history = $this->history[$customer->id] ?? ['orders' => 0, 'pairs' => 0];
        $orderScore = self::scoreOf($history['orders'], $this->limits['orders']);
        $pairScore = self::scoreOf($history['pairs'], $this->limits['pairs']);

        return new CustomerCategory(
            $history['orders'],
            $history['pairs'],
            $orderScore,
            $pairScore,
            self::averageOf($orderScore, $pairScore),
            $customer->urgency_level,
            $customer->urgency_reason,
        );
    }

    /**
     * The first day of the 12 months that count, today included.
     */
    public function since(): Carbon
    {
        return $this->today->copy()->subMonthsNoOverflow(self::MONTHS)->addDay();
    }

    public static function label(int $level): string
    {
        return $level.' - '.(self::NAMES[$level] ?? '?');
    }
}
