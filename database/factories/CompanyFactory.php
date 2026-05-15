<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    protected $model = Company::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'pan_vat' => fake()->numerify('#########'),
            'fiscal_year_start' => '01-01',
            'currency' => 'NPR',
            'opening_balance' => 0,
            'is_archived' => false,
            'created_by_id' => User::factory(),
        ];
    }
}
