<?php

namespace Database\Factories;

use App\Models\Sales;
use App\Models\VisitSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<VisitSchedule> */
class VisitScheduleFactory extends Factory
{
    protected $model = VisitSchedule::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'sales_id' => Sales::factory(), 'period_start' => now()->startOfMonth()->format('Y-m-d'), 'period_end' => now()->startOfMonth()->addDays(6)->format('Y-m-d'),
        ];
    }
}
