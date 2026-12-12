<?php

namespace App\Services;

use App\Enums\AssessmentSource;
use App\Enums\Completeness;
use App\Enums\ValueSource;
use App\Models\Assessment;
use App\Models\Criterion;
use App\Models\ProductionOrder;
use App\Models\Setting;
use App\Services\Customers\CustomerCategories;
use App\Services\Production\OrderFigures;
use App\Services\Production\ProductionFigures;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Works out the value of every criterion for an order.
 *
 * Automatic criteria are always derived from the order itself, so they are never stored and
 * are fresh every time. Only manual values and the urgency override live in the assessments table.
 */
class AssessmentResolver
{
    public const DEFAULT_STALE_DAYS = 3;

    /**
     * Off only while counting completeness, which needs to know what is filled in but not the 1 to 5 score.
     */
    private bool $scoring = true;

    private ?ProductionFigures $figures = null;

    private ?CustomerCategories $categories = null;

    public function __construct(
        private readonly Carbon $today,
        private readonly int $staleDays,
    ) {}

    public static function make(?Carbon $today = null): self
    {
        return new self(
            ($today ?? today())->copy()->startOfDay(),
            max(0, (int) Setting::get('stale_value_days', self::DEFAULT_STALE_DAYS)),
        );
    }

    /**
     * @param  Collection<int, Assessment>  $assessments  assessments of this order only
     */
    public function resolve(ProductionOrder $order, Criterion $criterion, Collection $assessments): ResolvedValue
    {
        $assessment = $assessments->firstWhere('criterion_id', $criterion->id);

        return match ($criterion->value_source) {
            ValueSource::Deadline => $this->automatic($criterion, fn (): float => (float) $this->today->diffInDays($order->deadline_date, false)),
            ValueSource::Waiting => $this->automatic($criterion, fn (): float => (float) max(0, $order->order_date->diffInDays($this->today))),
            ValueSource::CustomerUrgency => $assessment?->is_overridden && $assessment->raw_value !== null
                ? $this->override($criterion, $assessment)
                : $this->automatic($criterion, fn (): float => (float) $this->categories()->for($order->customer)->level()),
            ValueSource::OrderValue => $order->unit_price !== null
                ? $this->automatic($criterion, fn (): float => (float) $order->unit_price * $order->quantity)
                : $this->manual($criterion, $assessment),
            ValueSource::MaterialReadiness => $this->production($criterion, $order, 'materials'),
            ValueSource::RemainingWork => $this->production($criterion, $order, 'work'),
            ValueSource::Progress => $this->production($criterion, $order, 'progress'),
            ValueSource::Manual => $this->manual($criterion, $assessment),
        };
    }

    /**
     * A value worked out from the stages, workers, output, and stock recorded in the app (PRD 7.8 and 7.9). When the
     * product lacks its standard times or list of materials the value cannot be worked out and counts as missing.
     */
    private function production(Criterion $criterion, ProductionOrder $order, string $kind): ResolvedValue
    {
        $figures = $this->figures()->forOrder($order);

        $raw = match ($kind) {
            'materials' => $figures->materialDays,
            'work' => $figures->remainingHours,
            default => $figures->progressPercent,
        };

        $detail = $figures->detail($kind);

        if ($raw === null) {
            return new ResolvedValue($criterion, null, AssessmentSource::Empty, 1, false, null, null, $detail);
        }

        return new ResolvedValue($criterion, $raw, AssessmentSource::Automatic, $this->scoreOf($criterion, $raw), $this->isProductionStale($figures, $kind), null, null, $detail);
    }

    private function isProductionStale(OrderFigures $figures, string $kind): bool
    {
        return match ($kind) {
            'materials' => false,
            'work' => $figures->outputStale || $figures->attendanceStale,
            default => $figures->outputStale,
        };
    }

    /**
     * The customer categories of the day of this resolver, read once from the order history.
     */
    public function categories(): CustomerCategories
    {
        return $this->categories ??= CustomerCategories::make($this->today);
    }

    /**
     * The production figures of the open orders on the day of this resolver, built once when first needed.
     */
    public function figures(): ProductionFigures
    {
        return $this->figures ??= ProductionFigures::build($this->today, $this->staleDays);
    }

    /**
     * @param  Collection<int, Criterion>  $criteria  active criteria with their scales loaded
     * @return Collection<int, ResolvedValue> keyed by criterion id
     */
    public function resolveAll(ProductionOrder $order, Collection $criteria): Collection
    {
        $assessments = $order->assessments;

        return $criteria->mapWithKeys(fn (Criterion $criterion): array => [
            $criterion->id => $this->resolve($order, $criterion, $assessments),
        ]);
    }

    /**
     * @param  Collection<int, ResolvedValue>  $values
     */
    public function completeness(Collection $values): Completeness
    {
        if ($values->contains(fn (ResolvedValue $value): bool => $value->source === AssessmentSource::Empty)) {
            return Completeness::Incomplete;
        }

        if ($values->contains(fn (ResolvedValue $value): bool => $value->stale)) {
            return Completeness::Stale;
        }

        return Completeness::Complete;
    }

    /**
     * Ids of the open orders whose completeness equals the given state.
     *
     * @param  Collection<int, Criterion>  $criteria
     * @return array<int, int>
     */
    public function orderIdsWith(Completeness $state, Collection $criteria): array
    {
        $counting = clone $this;
        $counting->scoring = false;

        return ProductionOrder::query()
            ->open()
            ->with(['customer', 'assessments'])
            ->get()
            ->filter(fn (ProductionOrder $order): bool => $counting->completeness($counting->resolveAll($order, $criteria)) === $state)
            ->pluck('id')
            ->all();
    }

    private function scoreOf(Criterion $criterion, float $raw): ?int
    {
        return $this->scoring ? $criterion->scoreFor($raw) : null;
    }

    /**
     * @param  Closure(): float  $raw  worked out only when the value is really needed, not while counting completeness
     */
    private function automatic(Criterion $criterion, Closure $raw): ResolvedValue
    {
        $value = $this->scoring ? $raw() : null;

        return new ResolvedValue($criterion, $value, AssessmentSource::Automatic, $value === null ? null : $criterion->scoreFor($value), false, null, null);
    }

    private function override(Criterion $criterion, Assessment $assessment): ResolvedValue
    {
        $raw = (float) $assessment->raw_value;

        return new ResolvedValue($criterion, $raw, AssessmentSource::Override, $this->scoreOf($criterion, $raw), false, $assessment->value_updated_at, $assessment->override_reason);
    }

    private function manual(Criterion $criterion, ?Assessment $assessment): ResolvedValue
    {
        if ($assessment === null || $assessment->raw_value === null) {
            return new ResolvedValue($criterion, null, AssessmentSource::Empty, 1, false, $assessment?->value_updated_at, null);
        }

        $raw = (float) $assessment->raw_value;

        return new ResolvedValue($criterion, $raw, AssessmentSource::Manual, $this->scoreOf($criterion, $raw), $this->isStale($assessment), $assessment->value_updated_at, null);
    }

    /**
     * Stale means last updated more than the allowed number of calendar days ago.
     */
    private function isStale(Assessment $assessment): bool
    {
        if ($assessment->value_updated_at === null) {
            return true;
        }

        return $assessment->value_updated_at->copy()->startOfDay()->diffInDays($this->today) > $this->staleDays;
    }
}
