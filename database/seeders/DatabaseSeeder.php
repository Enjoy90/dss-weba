<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            DemoUserSeeder::class,
            DemoMasterSeeder::class,
            DemoOrderSeeder::class,
            DemoHistorySeeder::class,
            CriteriaSeeder::class,
            DemoSurveySeeder::class,
            DemoProductionSeeder::class,
            DemoAssessmentSeeder::class,
        ]);
    }
}
