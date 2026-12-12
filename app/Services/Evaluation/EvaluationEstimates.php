<?php

namespace App\Services\Evaluation;

use App\Enums\EvaluationStatus;
use App\Models\Evaluation;
use App\Models\EvaluationItem;
use App\Services\Production\FinishEstimator;
use App\Services\Settings\SystemSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Keeps the estimated finish date of the orders of one evaluation in line with their final rank (PRD 7.12 and F22).
 * It reads only what the evaluation saved, so an estimate never depends on data that changed later.
 */
class EvaluationEstimates
{
    /**
     * Works the estimate out again for the current final ranks and saves it on the rows that changed.
     * Evaluations saved before the estimate existed are left alone.
     */
    public function recompute(Evaluation $evaluation): void
    {
        $items = EvaluationItem::query()->where('evaluation_id', $evaluation->id)->orderBy('final_rank')->orderBy('id')->get();

        if ($items->isEmpty() || $items->contains(fn (EvaluationItem $item): bool => $item->estimate === null)) {
            return;
        }

        $results = $this->estimate($evaluation, $items);

        foreach ($items as $item) {
            $estimate = $results[$item->id] + ['loads' => $item->estimate['loads'] ?? null];

            if ($estimate !== $item->estimate) {
                $item->update(['estimate' => $estimate]);
            }
        }
    }

    /**
     * @param  Collection<int, EvaluationItem>  $items  in final rank order
     * @return array<int, array<string, mixed>> estimate keyed by item id
     */
    public function estimate(Evaluation $evaluation, Collection $items): array
    {
        $settings = $evaluation->settings_snapshot ?? [];

        $queue = [];

        foreach ($items as $item) {
            $queue[$item->id] = ['loads' => $item->estimate['loads'] ?? null, 'deadline' => $item->order_snapshot['deadline_date']];
        }

        return app(FinishEstimator::class)->estimate(
            Carbon::parse($settings['evaluation_date'] ?? $evaluation->evaluated_at),
            $queue,
            (int) ($settings['work_hours_per_day'] ?? SystemSettings::workHoursPerDay()),
            (array) ($settings['work_days'] ?? SystemSettings::workDays()),
        );
    }

    /**
     * What the whole queue needs: the working days until the last order is done and the step that holds it up, taken
     * from the cumulative load of all orders. Null when the evaluation has no estimate.
     *
     * @param  Collection<int, EvaluationItem>  $items
     * @return array{work_days: int, bottleneck: ?string, late_count: int, unknown_count: int}|null
     */
    public function summary(Collection $items): ?array
    {
        $estimated = $items->filter(fn (EvaluationItem $item): bool => $item->estimate !== null);

        if ($estimated->isEmpty()) {
            return null;
        }

        $known = $estimated->filter(fn (EvaluationItem $item): bool => ($item->estimate['state'] ?? null) === FinishEstimator::OK);
        $last = $known->sortByDesc(fn (EvaluationItem $item): int => (int) $item->estimate['work_days'])->first();

        return [
            'work_days' => (int) ($last?->estimate['work_days'] ?? 0),
            'bottleneck' => $last?->estimate['bottleneck'] ?? null,
            'late_count' => $known->filter(fn (EvaluationItem $item): bool => (int) $item->estimate['late_days'] > 0)->count(),
            'unknown_count' => $estimated->count() - $known->count(),
        ];
    }

    /**
     * The estimate of every order in the given evaluation, or in the latest one that was not canceled, keyed by order id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function latestByOrder(?Evaluation $evaluation = null): array
    {
        $latest = $evaluation?->id ?? Evaluation::query()
            ->where('status', '!=', EvaluationStatus::Canceled->value)
            ->orderByDesc('evaluated_at')
            ->orderByDesc('id')
            ->value('id');

        if ($latest === null) {
            return [];
        }

        return EvaluationItem::query()
            ->where('evaluation_id', $latest)
            ->whereNotNull('estimate')
            ->get(['production_order_id', 'estimate'])
            ->mapWithKeys(fn (EvaluationItem $item): array => [$item->production_order_id => $item->estimate])
            ->all();
    }

    /**
     * Order ids of the latest evaluation that are expected to finish after their deadline, with the days late.
     *
     * @return array<int, int> days late keyed by order id, the latest first
     */
    public function lateOrders(?Evaluation $evaluation = null): array
    {
        $late = [];

        foreach ($this->latestByOrder($evaluation) as $orderId => $estimate) {
            if (($estimate['state'] ?? null) === FinishEstimator::OK && (int) $estimate['late_days'] > 0) {
                $late[$orderId] = (int) $estimate['late_days'];
            }
        }

        arsort($late);

        return $late;
    }

    /**
     * Only the date, for a narrow cell. The days late come from lateNote().
     *
     * @param  array<string, mixed>|null  $estimate
     */
    public static function dateLabel(?array $estimate): string
    {
        if ($estimate === null) {
            return '-';
        }

        if (($estimate['state'] ?? null) !== FinishEstimator::OK) {
            return 'Tidak dapat diperkirakan';
        }

        return Carbon::parse($estimate['finish_date'])->translatedFormat('d M');
    }

    /**
     * "telat 5 hari" when the estimate runs past the deadline, otherwise null.
     *
     * @param  array<string, mixed>|null  $estimate
     */
    public static function lateNote(?array $estimate): ?string
    {
        return ($estimate['state'] ?? null) === FinishEstimator::OK && (int) $estimate['late_days'] > 0 ? 'telat '.$estimate['late_days'].' hari' : null;
    }

    /**
     * One line for a cell: the date, with the days late, or the reason it cannot be estimated.
     *
     * @param  array<string, mixed>|null  $estimate
     */
    public static function label(?array $estimate): string
    {
        if ($estimate === null) {
            return '-';
        }

        if (($estimate['state'] ?? null) !== FinishEstimator::OK) {
            return 'Tidak dapat diperkirakan';
        }

        $date = Carbon::parse($estimate['finish_date'])->translatedFormat('D, d M Y');

        return (int) $estimate['late_days'] > 0 ? $date.', telat '.$estimate['late_days'].' hari' : $date;
    }
}
