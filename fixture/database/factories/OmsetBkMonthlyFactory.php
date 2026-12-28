<?php

namespace Database\Factories;

use App\Models\OmsetBkMonthly;
use App\Models\Sales;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OmsetBkMonthly> */
class OmsetBkMonthlyFactory extends Factory
{
    protected $model = OmsetBkMonthly::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'sales_id' => Sales::factory(), 'sales_visit_schedule_id' => 0, 'period_start' => now()->startOfMonth()->format('Y-m-d'),
            'total_target_nominal' => '1000000.00', 'total_achievement_nominal' => '800000.00', 'total_target_qty' => 100, 'total_achievement_qty' => 90,
        ];
    }
}
