<?php

namespace App\Services\Production;

use Carbon\CarbonInterface;

/**
 * What the production data says about one order on one day: the three values for criteria C3, C4, and C5 and the
 * detail behind them (PRD 7.8 and 7.9). A value is null when it cannot be worked out, for instance when the product
 * has no standard times or no list of materials yet.
 *
 * @phpstan-type StageRow array{stage_id: int, name: string, minutes: float, workers: int, worker_source: string, done: int, remaining: int, hours: float}
 * @phpstan-type MaterialRow array{material_id: int, code: string, name: string, unit: string, lead_time_days: int, need: float, allocated: float, shortage: float}
 */
final class OrderFigures
{
    /**
     * @param  array<int, array<string, mixed>>  $stageRows  one per step the product passes, in order
     * @param  array<int, array<string, mixed>>  $materialRows  one per material the order still needs
     * @param  array<int, string>  $warnings
     */
    public function __construct(
        public readonly ?float $remainingHours,
        public readonly ?float $progressPercent,
        public readonly ?float $materialDays,
        public readonly array $stageRows,
        public readonly array $materialRows,
        public readonly bool $hasStageTimes,
        public readonly bool $hasMaterialList,
        public readonly bool $outputStale,
        public readonly bool $attendanceStale,
        public readonly ?CarbonInterface $lastOutputDate,
        public readonly array $warnings,
    ) {}

    /**
     * The explanation shown behind a cell of the assessment matrix.
     *
     * @return array{kind: string, summary: string, rows: array<int, array<string, mixed>>, warnings: array<int, string>}
     */
    public function detail(string $kind): array
    {
        return match ($kind) {
            'materials' => [
                'kind' => $kind,
                'summary' => $this->materialSummary(),
                'rows' => $this->materialRows,
                'warnings' => $this->warningsFor($kind),
            ],
            'work' => [
                'kind' => $kind,
                'summary' => $this->workSummary(),
                'rows' => $this->stageRows,
                'warnings' => $this->warningsFor($kind),
            ],
            default => [
                'kind' => $kind,
                'summary' => $this->progressSummary(),
                'rows' => $this->stageRows,
                'warnings' => $this->warningsFor($kind),
            ],
        };
    }

    private function materialSummary(): string
    {
        if (! $this->hasMaterialList) {
            return 'Produk ini belum punya daftar bahan, jadi kesiapan bahan belum bisa dihitung.';
        }

        $short = array_filter($this->materialRows, fn (array $row): bool => $row['shortage'] > 0);

        if ($short === []) {
            return 'Semua bahan yang masih dibutuhkan tertutup stok yang dialokasikan, siap dikerjakan (0 hari).';
        }

        $longest = collect($short)->sortByDesc('lead_time_days')->first();

        return count($short).' bahan kurang. Yang terlama datang: '.$longest['name'].' ('.$longest['lead_time_days'].' hari), jadi bahan lengkap paling cepat '.$longest['lead_time_days'].' hari bila dipesan hari ini.';
    }

    private function workSummary(): string
    {
        if (! $this->hasStageTimes) {
            return 'Produk ini belum punya waktu baku di semua tahap, jadi sisa waktu belum bisa dihitung.';
        }

        $longest = collect($this->stageRows)->sortByDesc('hours')->first();

        if ($longest === null || $longest['hours'] <= 0) {
            return 'Semua tahap sudah selesai, tidak ada sisa pekerjaan.';
        }

        return 'Tahap paling lama: '.$longest['name'].', sisa '.$longest['remaining'].' pasang dikerjakan '.$longest['workers'].' pekerja ('.MaterialStock::format($longest['hours']).' jam).';
    }

    private function progressSummary(): string
    {
        if (! $this->hasStageTimes) {
            return 'Produk ini belum punya waktu baku di semua tahap, jadi progres belum bisa dihitung.';
        }

        return 'Pekerjaan selesai di semua tahap, dibobot waktu baku: '.MaterialStock::format((float) $this->progressPercent).' persen.';
    }

    /**
     * @return array<int, string>
     */
    private function warningsFor(string $kind): array
    {
        $isMaterial = fn (string $warning): bool => str_starts_with($warning, 'bahan:');

        return $kind === 'materials'
            ? array_values(array_map(fn (string $warning): string => trim(substr($warning, 6)), array_filter($this->warnings, $isMaterial)))
            : array_values(array_filter($this->warnings, fn (string $warning): bool => ! $isMaterial($warning)));
    }
}
