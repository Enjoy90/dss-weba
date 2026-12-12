<?php

use App\Services\Production\FinishEstimator;
use Illuminate\Support\Carbon;

/**
 * The example of PRD 11.8: three orders A, B, C in rank order, evaluated on Monday 7 December 2026.
 *
 * @param  array<string, int>  $workers  workers present per step name
 * @return array<string, array<string, mixed>>
 */
function estimateExample(array $workers, array $queueOverrides = [], array $rankOrder = ['A', 'B', 'C']): array
{
    $stages = ['Stitching' => 1, 'Strobel' => 2, 'Assembling' => 3, 'Inject' => 4, 'Finishing' => 5];
    $hours = [
        'A' => ['Stitching' => 0, 'Strobel' => 26.67, 'Assembling' => 96, 'Inject' => 40, 'Finishing' => 80],
        'B' => ['Stitching' => 300, 'Strobel' => 120, 'Assembling' => 180, 'Inject' => 75, 'Finishing' => 120],
        'C' => ['Stitching' => 500, 'Strobel' => 200, 'Assembling' => 300, 'Inject' => 125, 'Finishing' => 200],
    ];
    $deadlines = ['A' => '2026-12-09', 'B' => '2026-12-11', 'C' => '2026-12-09'];

    $queue = [];

    foreach ($hours as $order => $perStage) {
        $loads = [];

        foreach ($stages as $name => $id) {
            $loads[] = ['stage_id' => $id, 'name' => $name, 'hours' => (float) $perStage[$name], 'workers' => $workers[$name]];
        }

        $queue[$order] = ['loads' => $loads, 'deadline' => $deadlines[$order]];
    }

    $queue = $queueOverrides + $queue;
    $ordered = [];

    foreach ($rankOrder as $key) {
        $ordered[$key] = $queue[$key];
    }

    return (new FinishEstimator)->estimate(Carbon::parse('2026-12-07'), $ordered, 8, [1, 2, 3, 4, 5, 6]);
}

it('gives the dates of the example in the specification', function (): void {
    $result = estimateExample(['Stitching' => 30, 'Strobel' => 8, 'Assembling' => 12, 'Inject' => 6, 'Finishing' => 8]);

    expect($result['A']['work_days'])->toBe(2)
        ->and($result['A']['finish_date'])->toBe('2026-12-08')
        ->and($result['A']['late_days'])->toBe(0)
        ->and($result['B']['work_days'])->toBe(4)
        ->and($result['B']['finish_date'])->toBe('2026-12-10')
        ->and($result['B']['late_days'])->toBe(0)
        ->and($result['C']['work_days'])->toBe(7)
        ->and($result['C']['finish_date'])->toBe('2026-12-14')
        ->and($result['C']['late_days'])->toBe(5)
        ->and($result['C']['bottleneck'])->toBe('Finishing');
});

it('moves the dates when only ten stitchers are present', function (): void {
    $result = estimateExample(['Stitching' => 10, 'Strobel' => 8, 'Assembling' => 12, 'Inject' => 6, 'Finishing' => 8]);

    expect($result['B']['work_days'])->toBe(4)
        ->and($result['B']['finish_date'])->toBe('2026-12-10')
        ->and($result['C']['work_days'])->toBe(10)
        ->and($result['C']['finish_date'])->toBe('2026-12-17')
        ->and($result['C']['late_days'])->toBe(8)
        ->and($result['C']['bottleneck'])->toBe('Stitching');
});

it('skips the days that are not working days', function (): void {
    $estimator = new FinishEstimator;

    expect($estimator->workingDay(Carbon::parse('2026-12-11'), 3, [1, 2, 3, 4, 5, 6])->toDateString())->toBe('2026-12-14')
        ->and($estimator->workingDay(Carbon::parse('2026-12-11'), 3, [1, 2, 3, 4, 5])->toDateString())->toBe('2026-12-15')
        ->and($estimator->workingDay(Carbon::parse('2026-12-13'), 1, [1, 2, 3, 4, 5, 6])->toDateString())->toBe('2026-12-14')
        ->and($estimator->workingDay(Carbon::parse('2026-12-07'), 0, [1, 2, 3, 4, 5, 6])->toDateString())->toBe('2026-12-07');
});

it('cannot estimate an order without standard times and does not let it hold the others up', function (): void {
    $result = estimateExample(
        ['Stitching' => 30, 'Strobel' => 8, 'Assembling' => 12, 'Inject' => 6, 'Finishing' => 8],
        ['A' => ['loads' => null, 'deadline' => '2026-12-09']],
    );

    expect($result['A']['state'])->toBe(FinishEstimator::UNKNOWN)
        ->and($result['A']['reason'])->toContain('waktu baku')
        ->and($result['B']['state'])->toBe(FinishEstimator::OK);
});

it('cannot estimate when a step with work left has nobody present', function (): void {
    $result = estimateExample(['Stitching' => 0, 'Strobel' => 8, 'Assembling' => 12, 'Inject' => 6, 'Finishing' => 8]);

    expect($result['A']['state'])->toBe(FinishEstimator::OK)
        ->and($result['B']['state'])->toBe(FinishEstimator::UNKNOWN)
        ->and($result['B']['reason'])->toContain('Stitching')
        ->and($result['C']['state'])->toBe(FinishEstimator::UNKNOWN);
});

it('changes the dates when the order changes', function (): void {
    $workers = ['Stitching' => 30, 'Strobel' => 8, 'Assembling' => 12, 'Inject' => 6, 'Finishing' => 8];
    $normal = estimateExample($workers);
    $reordered = estimateExample($workers, [], ['C', 'A', 'B']);

    expect($normal['C']['finish_date'])->toBe('2026-12-14')
        ->and($reordered['C']['work_days'])->toBe(4)
        ->and($reordered['C']['finish_date'])->toBe('2026-12-10')
        ->and($reordered['C']['late_days'])->toBe(1)
        ->and($reordered['B']['work_days'])->toBe(7);
});
