<?php

namespace Database\Factories;

use App\Models\AbsenceBk;
use App\Models\Sales;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AbsenceBk> */
class AbsenceBkFactory extends Factory
{
    protected $model = AbsenceBk::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'sales_id' => Sales::factory(), 'tanggal' => now()->format('Y-m-d'), 'nominal_bk' => '50000.00',
            'paid_at' => now()->format('Y-m-d H:i:s'),
        ];
    }
}
