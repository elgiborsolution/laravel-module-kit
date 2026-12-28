<?php

namespace Database\Factories;

use App\Models\KetentuanBkName;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<KetentuanBkName> */
class KetentuanBkNameFactory extends Factory
{
    protected $model = KetentuanBkName::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true), 'type' => 1,
        ];
    }
}
