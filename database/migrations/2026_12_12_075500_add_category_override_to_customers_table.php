<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The customer category is now worked out from the order history (PRD 7.10). The old urgency_level column becomes
 * the manual override: empty means the calculated category is used, a value means a person set it and gave a reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->unsignedTinyInteger('urgency_level')->nullable()->default(null)->change();
            $table->string('urgency_reason')->nullable()->after('urgency_level');
            $table->foreignId('urgency_set_by')->nullable()->after('urgency_reason')->constrained('users')->nullOnDelete();
            $table->dateTime('urgency_set_at')->nullable()->after('urgency_set_by');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('urgency_set_by');
            $table->dropColumn(['urgency_reason', 'urgency_set_at']);
        });

        Schema::getConnection()->table('customers')->whereNull('urgency_level')->update(['urgency_level' => 3]);

        Schema::table('customers', function (Blueprint $table): void {
            $table->unsignedTinyInteger('urgency_level')->default(3)->nullable(false)->change();
        });
    }
};
