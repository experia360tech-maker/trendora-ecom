<?php

namespace Database\Seeders;

use App\Models\Banner;
use Illuminate\Database\Seeder;

class BannerSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Banner::firstOrCreate(['type' => 'announcement', 'title' => 'Explore our latest arrivals'], [
            'target_type' => 'latest_arrivals', 'cta' => 'Shop now', 'is_active' => false,
        ]);
    }
}
