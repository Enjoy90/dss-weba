<?php

namespace App\Services\Customers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Overrides a customer category with a reason, or goes back to the calculated one (PRD F03). Only the production
 * manager and the leader may do this. Each change leaves one row in the activity log.
 */
class CustomerCategoryWriter
{
    public function override(Customer $customer, int $level, ?string $reason, User $by): void
    {
        Gate::forUser($by)->authorize('overrideCategory', $customer);

        if ($level < 1 || $level > 5) {
            throw ValidationException::withMessages(['level' => 'Kategori harus antara 1 dan 5.']);
        }

        $reason = trim((string) $reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Alasan penimpaan wajib diisi.']);
        }

        if (mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Alasan paling banyak 255 huruf.']);
        }

        DB::transaction(function () use ($customer, $level, $reason, $by): void {
            $old = ['category' => $this->describe($customer)];

            $customer->forceFill(['urgency_level' => $level, 'urgency_reason' => $reason, 'urgency_set_by' => $by->id, 'urgency_set_at' => now()])->save();

            ActivityLog::record('customer.category_overridden', $customer, $old, ['category' => $this->describe($customer), 'reason' => $reason], $by);
        });
    }

    public function restore(Customer $customer, User $by): void
    {
        Gate::forUser($by)->authorize('overrideCategory', $customer);

        if ($customer->urgency_level === null) {
            throw ValidationException::withMessages(['level' => 'Kategori pelanggan ini tidak sedang ditimpa.']);
        }

        DB::transaction(function () use ($customer, $by): void {
            $old = ['category' => $this->describe($customer), 'reason' => $customer->urgency_reason];

            $customer->forceFill(['urgency_level' => null, 'urgency_reason' => null, 'urgency_set_by' => null, 'urgency_set_at' => null])->save();

            ActivityLog::record('customer.category_restored', $customer, $old, ['category' => $this->describe($customer)], $by);
        });
    }

    private function describe(Customer $customer): string
    {
        $category = CustomerCategories::make()->for($customer);

        return CustomerCategories::label($category->level()).($category->isOverridden() ? ' (ditimpa)' : ' (hitungan)');
    }
}
