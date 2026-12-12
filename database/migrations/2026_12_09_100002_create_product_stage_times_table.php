<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_stage_times', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('production_stage_id')->constrained();
            $table->decimal('minutes_per_unit', 8, 2)->default(0);
            $table->timestamps();

            $table->unique(['product_id', 'production_stage_id']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('minutes_per_unit');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('minutes_per_unit', 8, 2)->nullable()->after('unit_price');
        });

        Schema::dropIfExists('product_stage_times');
    }
};
