<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoMasterSeeder extends Seeder
{
    public function run(): void
    {
        $customers = [
            ['PLG-001', 'PT Langkah Mandiri', '021-5551001'],
            ['PLG-002', 'CV Sinar Kulit Nusantara', '0812-3456-7001'],
            ['PLG-003', 'Toko Sepatu Berkah Jaya', '0813-2222-8002'],
            ['PLG-004', 'PT Garuda Safety Indonesia', '021-5551004'],
            ['PLG-005', 'Koperasi Seragam Sekolah Mekar', '0857-1111-9005'],
        ];

        foreach ($customers as [$code, $name, $contact]) {
            Customer::query()->updateOrCreate(
                ['code' => $code],
                ['name' => $name, 'contact' => $contact, 'is_active' => true],
            );
        }

        $manager = User::query()->where('email', 'manajer@spk.test')->first();

        Customer::query()->where('code', 'PLG-004')->update([
            'urgency_level' => 4,
            'urgency_reason' => 'Pelanggan baru dengan kontrak tahunan sepatu safety, diperlakukan sebagai pelanggan tetap',
            'urgency_set_by' => $manager?->id,
            'urgency_set_at' => now(),
        ]);

        $products = [
            ['PRD-001', 'Sepatu Pantofel Pria', 'Sepatu', 185000],
            ['PRD-002', 'Sepatu Safety Steel Toe', 'Safety', 320000],
            ['PRD-003', 'Sandal Kulit Wanita', 'Sandal', 120000],
            ['PRD-004', 'Sepatu Sekolah Hitam', 'Sepatu', 95000],
        ];

        foreach ($products as [$code, $name, $category, $price]) {
            Product::query()->updateOrCreate(
                ['code' => $code],
                ['name' => $name, 'category' => $category, 'unit_price' => $price, 'is_active' => true],
            );
        }
    }
}
