<?php

namespace Database\Factories;

use App\Models\Sales;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Sales> */
class SalesFactory extends Factory
{
    protected $model = Sales::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'tenant_id' => '1', 'name' => fake()->name(), 'mobile_no' => fake()->numerify('+628##########'), 'type' => 1, 'status_txt' => 'salesman_aktif',
            'bank_account_no' => fake()->numerify('##########'), 'bank_name' => 'BCA',
        ];
    }
}
