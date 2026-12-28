<?php

namespace Database\Factories;

use App\Models\DivisiPenjualan;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DivisiPenjualan> */
class DivisiPenjualanFactory extends Factory
{
    protected $model = DivisiPenjualan::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->bothify('DV-###'), 'name' => fake()->unique()->company(),
        ];
    }
}
