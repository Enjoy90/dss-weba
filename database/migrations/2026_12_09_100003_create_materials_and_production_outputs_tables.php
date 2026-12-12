<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('materials', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 100);
            $table->string('unit', 20);
            $table->unsignedInteger('lead_time_days')->default(0);
            $table->decimal('minimum_stock', 14, 4)->default(0);
            $table->decimal('stock_quantity', 14, 4)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('production_orders', function (Blueprint $table) {
            $table->unsignedInteger('completed_quantity')->default(0)->after('quantity');
        });

        Schema::create('production_outputs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_order_id')->constrained();
            $table->foreignId('production_stage_id')->constrained();
            $table->date('output_date');
            $table->unsignedInteger('quantity');
            $table->string('notes', 255)->nullable();
            $table->foreignId('recorded_by')->constrained('users');
            $table->timestamps();

            $table->unique(['production_order_id', 'production_stage_id', 'output_date'], 'production_outputs_order_stage_date_unique');
            $table->index('output_date');
        });

        Schema::create('product_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('material_id')->constrained();
            $table->foreignId('production_stage_id')->constrained();
            $table->decimal('quantity_per_unit', 12, 4);
            $table->timestamps();

            $table->unique(['product_id', 'material_id', 'production_stage_id'], 'product_materials_unique');
        });

        Schema::create('material_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained();
            $table->string('type', 20);
            $table->decimal('quantity', 14, 4);
            $table->date('movement_date');
            $table->foreignId('production_output_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reason', 255)->nullable();
            $table->foreignId('recorded_by')->constrained('users');
            $table->timestamps();

            $table->index(['material_id', 'movement_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_movements');
        Schema::dropIfExists('product_materials');
        Schema::dropIfExists('production_outputs');
        Schema::dropIfExists('materials');

        Schema::table('production_orders', function (Blueprint $table) {
            $table->dropColumn('completed_quantity');
        });
    }
};
