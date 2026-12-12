<?php

namespace Database\Seeders;

use App\Models\Criterion;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Services\AssessmentWriter;
use Illuminate\Database\Seeder;

/**
 * The only values a person still enters by hand in the demo: two urgency overrides with their reasons. Criteria C3,
 * C4, and C5 come from the production data (DemoProductionSeeder), so nothing is typed for them here.
 */
class DemoAssessmentSeeder extends Seeder
{
    public function run(): void
    {
        $manager = User::query()->where('email', 'manajer@spk.test')->firstOrFail();
        $urgency = Criterion::query()->where('code', 'C2')->firstOrFail();
        $writer = app(AssessmentWriter::class);
        $year = today()->format('Y');

        $this->overrideUrgency("ORD-{$year}-0017", $urgency, 5, 'Pelanggan strategis, diminta langsung oleh pimpinan', $writer, $manager);
        $this->overrideUrgency("ORD-{$year}-0024", $urgency, 1, 'Pesanan contoh, tidak ada tenggat dari pelanggan', $writer, $manager);
    }

    private function overrideUrgency(string $number, Criterion $criterion, int $value, string $reason, AssessmentWriter $writer, User $by): void
    {
        $order = ProductionOrder::query()->where('number', $number)->first();

        if ($order !== null) {
            $writer->override($order, $criterion, $value, $reason, $by);
        }
    }
}
