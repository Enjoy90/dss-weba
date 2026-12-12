<?php

namespace App\Services\Production;

use App\Models\ActivityLog;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionStage;
use App\Models\ProductMaterial;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Saves the list of materials a product uses (PRD F04 and 7.9): which material, at which step, how much per pair.
 * The list is replaced as a whole. A material can appear once per step. One log row is written when it changed.
 */
class BillOfMaterialsWriter
{
    /**
     * @param  array<int, array{material_id: int|string|null, production_stage_id: int|string|null, quantity_per_unit: int|float|string|null}>  $lines
     * @return bool whether the list changed
     */
    public function save(Product $product, array $lines, User $by): bool
    {
        Gate::forUser($by)->authorize('update', $product);

        $lines = array_values($lines);
        $materials = Material::query()->active()->get()->keyBy('id');
        $stages = ProductionStage::query()->active()->get()->keyBy('id');
        $errors = [];
        $clean = [];
        $seen = [];

        foreach ($lines as $index => $line) {
            $materialId = (int) ($line['material_id'] ?? 0);
            $stageId = (int) ($line['production_stage_id'] ?? 0);
            $quantity = $line['quantity_per_unit'] ?? null;

            if (! $materials->has($materialId)) {
                $errors["lines.{$index}.material_id"] = 'Pilih bahan yang aktif.';
            } elseif (! $stages->has($stageId)) {
                $errors["lines.{$index}.production_stage_id"] = 'Pilih tahap yang aktif.';
            } elseif (! is_numeric($quantity) || (float) $quantity <= 0 || (float) $quantity > 99999999.9999) {
                $errors["lines.{$index}.quantity_per_unit"] = 'Jumlah per pasang harus lebih dari 0.';
            } elseif (isset($seen["{$materialId}-{$stageId}"])) {
                $errors["lines.{$index}.material_id"] = $materials[$materialId]->name.' sudah ada pada tahap '.$stages[$stageId]->name.'.';
            } else {
                $seen["{$materialId}-{$stageId}"] = true;
                $clean[] = ['material_id' => $materialId, 'production_stage_id' => $stageId, 'quantity_per_unit' => round((float) $quantity, 4)];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($product, $clean, $materials, $stages, $by): bool {
            $old = $this->describe($product->materialLines()->get()->map(fn (ProductMaterial $line): array => [
                'material_id' => $line->material_id,
                'production_stage_id' => $line->production_stage_id,
                'quantity_per_unit' => (float) $line->quantity_per_unit,
            ])->all(), null, null);
            $new = $this->describe($clean, $materials, $stages);

            if ($this->sorted($old) === $this->sorted($new)) {
                return false;
            }

            $product->materialLines()->delete();

            foreach ($clean as $line) {
                $product->materialLines()->create($line);
            }

            ActivityLog::record('product.materials_updated', $product, $old, $new, $by);

            return true;
        });
    }

    /**
     * @param  array<int, array{material_id: int, production_stage_id: int, quantity_per_unit: float}>  $lines
     * @return array<int, string>
     */
    private function describe(array $lines, mixed $materials, mixed $stages): array
    {
        $materials ??= Material::query()->get()->keyBy('id');
        $stages ??= ProductionStage::query()->get()->keyBy('id');

        return array_map(fn (array $line): string => ($materials[$line['material_id']]->code ?? '?').'@'.($stages[$line['production_stage_id']]->code ?? '?').'='.MaterialStock::format((float) $line['quantity_per_unit']), $lines);
    }

    /**
     * @param  array<int, string>  $items
     * @return array<int, string>
     */
    private function sorted(array $items): array
    {
        sort($items);

        return $items;
    }
}
