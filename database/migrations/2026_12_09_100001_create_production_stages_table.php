<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_stages', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 60);
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('sort')->unique();
            $table->unsignedInteger('default_workers')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('stage_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_stage_id')->constrained();
            $table->date('work_date');
            $table->unsignedSmallInteger('workers_present');
            $table->foreignId('recorded_by')->constrained('users');
            $table->timestamps();

            $table->unique(['production_stage_id', 'work_date']);
            $table->index('work_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stage_attendances');
        Schema::dropIfExists('production_stages');
    }
};
