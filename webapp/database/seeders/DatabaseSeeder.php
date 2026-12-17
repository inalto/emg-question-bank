<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

class DatabaseSeeder extends Seeder
{
    /** Seeding = importing the finalised question bank. */
    public function run(): void
    {
        Artisan::call('bank:import');
        $this->command?->getOutput()->write(Artisan::output());
    }
}
