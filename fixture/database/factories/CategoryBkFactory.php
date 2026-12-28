<?php

namespace Database\Factories;

use App\Models\CategoryBk;
use App\Models\KetentuanBkName;
use App\Models\Sales;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CategoryBk> */
class CategoryBkFactory extends Factory
{
    protected $model = CategoryBk::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'sales_id' => Sales::factory(), 'ketentuan_name_id' => KetentuanBkName::factory(), 'kelompok_produk' => 'Semen',
            'customer_name' => fake()->company(), 'tanggal' => now()->format('Y-m-d'), 'nominal_bk' => '25000.00', 'approved' => true,
        ];
    }
}
