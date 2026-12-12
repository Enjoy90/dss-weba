<?php

namespace Database\Seeders;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Finished orders of the past months, so the category of each demo customer comes out of a real order history
 * (PRD 7.10) instead of a typed number. Each customer gets as many past orders as it takes to reach its target of
 * orders and pairs over the last 12 months, counting the open demo orders already there.
 */
class DemoHistorySeeder extends Seeder
{
    /**
     * Customer code => [orders, pairs] in the last 12 months. A customer left out keeps only its current orders.
     * PLG-001 reaches category 5, PLG-002 category 4 (9 orders, 14.500 pairs as in PRD F03), PLG-003 category 3.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    private const TARGETS = [
        'PLG-001' => [13, 21000],
        'PLG-002' => [9, 14500],
        'PLG-003' => [5, 6500],
    ];

    public function run(): void
    {
        $manager = User::query()->where('email', 'manajer@spk.test')->firstOrFail();
        $products = Product::query()->orderBy('code')->get()->values();
        $since = today()->subMonthsNoOverflow(12)->addDay();

        foreach (self::TARGETS as $code => [$targetOrders, $targetPairs]) {
            $customer = Customer::query()->where('code', $code)->firstOrFail();

            $existing = ProductionOrder::query()
                ->where('customer_id', $customer->id)
                ->where('status', '!=', OrderStatus::Canceled->value)
                ->whereDate('order_date', '>=', $since->toDateString())
                ->selectRaw('count(*) as orders, coalesce(sum(quantity), 0) as pairs')
                ->first();

            $missingOrders = $targetOrders - (int) $existing->orders;
            $missingPairs = $targetPairs - (int) $existing->pairs;

            if ($missingOrders < 1 || $missingPairs < $missingOrders) {
                continue;
            }

            $each = intdiv($missingPairs, $missingOrders);
            $spacing = intdiv(300, $missingOrders);

            for ($index = 0; $index < $missingOrders; $index++) {
                $quantity = $each + ($index === 0 ? $missingPairs - $each * $missingOrders : 0);
                $orderDate = today()->subDays(45 + $index * $spacing);

                $order = ProductionOrder::query()->make([
                    'number' => sprintf('RIW-%s-%02d', substr($code, -3), $index + 1),
                    'customer_id' => $customer->id,
                    'product_id' => $products[$index % $products->count()]->id,
                    'quantity' => $quantity,
                    'order_date' => $orderDate,
                    'deadline_date' => $orderDate->copy()->addDays(21),
                    'unit_price' => $products[$index % $products->count()]->unit_price,
                    'status' => OrderStatus::Done,
                    'created_by' => $manager->id,
                ]);

                $order->completed_quantity = $quantity;
                $order->save();
            }
        }
    }
}
