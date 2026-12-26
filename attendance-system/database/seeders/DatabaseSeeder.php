<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     * In this production design, default seeding does NOTHING.
     * Real data is loaded via setup and imports.
     * Demo data is run explicitly via: php artisan db:seed --class=DemoSeeder
     */
    public function run(): void
    {
        // No fake data in production.
    }
}
