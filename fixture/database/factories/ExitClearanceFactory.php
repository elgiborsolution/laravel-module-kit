<?php

namespace Database\Factories;

use App\Models\ExitClearance;
use App\Models\Sales;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExitClearance> */
class ExitClearanceFactory extends Factory
{
    protected $model = ExitClearance::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'sales_id' => Sales::factory(), 'resigned_at' => now()->format('Y-m-d'),
        ];
    }
}
