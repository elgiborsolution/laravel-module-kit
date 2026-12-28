<?php

namespace Database\Factories;

use App\Models\Sales;
use App\Models\SalesMeta;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SalesMeta> */
class SalesMetaFactory extends Factory
{
    protected $model = SalesMeta::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'sales_id' => Sales::factory(), 'nip' => fake()->unique()->numerify('NIP######'),
        ];
    }
}
