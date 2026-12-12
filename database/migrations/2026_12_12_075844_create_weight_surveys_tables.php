<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The weight survey of PRD 7.11: respondents give each criterion a level of importance from 1 to 5, and applying the
 * survey turns the averages into the importance of the criteria, so every weight can be traced to its answers.
 * The importance of a criterion now holds the average, so it gets four decimals.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weight_surveys', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->date('survey_date');
            $table->string('status', 20)->default('open');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('applied_at')->nullable();
            $table->timestamps();
        });

        Schema::create('weight_survey_respondents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('weight_survey_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('position', 120);
            $table->timestamps();
        });

        Schema::create('weight_survey_answers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('weight_survey_respondent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('criterion_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('importance');
            $table->timestamps();

            $table->unique(['weight_survey_respondent_id', 'criterion_id'], 'survey_answer_unique');
        });

        Schema::table('criteria', function (Blueprint $table): void {
            $table->decimal('importance', 6, 4)->default(3)->change();
        });
    }

    public function down(): void
    {
        DB::table('criteria')->update(['importance' => DB::raw('round(importance)')]);

        Schema::table('criteria', function (Blueprint $table): void {
            $table->unsignedTinyInteger('importance')->default(3)->change();
        });

        Schema::dropIfExists('weight_survey_answers');
        Schema::dropIfExists('weight_survey_respondents');
        Schema::dropIfExists('weight_surveys');
    }
};
