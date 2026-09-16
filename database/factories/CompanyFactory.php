<?php

namespace Database\Factories;

use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->company().' ЕООД',
            'eik' => (string) fake()->unique()->numberBetween(100000000, 999999999),
            'vat_number' => null,
            'city' => 'София',
            'is_active' => true,
            'data_version' => 1,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
