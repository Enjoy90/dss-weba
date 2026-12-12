<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The estimated finish date of an order in a saved evaluation (PRD 7.12): the load per step it needs and the result.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evaluation_items', function (Blueprint $table): void {
            $table->json('estimate')->nullable()->after('warnings');
        });
    }

    public function down(): void
    {
        Schema::table('evaluation_items', function (Blueprint $table): void {
            $table->dropColumn('estimate');
        });
    }
};
