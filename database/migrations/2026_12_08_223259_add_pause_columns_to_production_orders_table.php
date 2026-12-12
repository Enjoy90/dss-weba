<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            $table->string('pause_reason', 255)->nullable()->after('lock_until');
            $table->foreignId('paused_by')->nullable()->after('pause_reason')->constrained('users');
            $table->timestamp('paused_at')->nullable()->after('paused_by');
        });
    }

    public function down(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paused_by');
            $table->dropColumn(['pause_reason', 'paused_at']);
        });
    }
};
