<?php

namespace Database\Factories;

use App\Enums\HolidayType;
use App\Models\Holiday;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Holiday>
 */
class HolidayFactory extends Factory
{
    protected $model = Holiday::class;

    public function definition(): array
    {
        return [
            'date' => fake()->unique()->dateTimeBetween('-1 month', '+1 year')->format('Y-m-d'),
            'name' => 'Libur '.fake()->word(),
            'type' => HolidayType::Nasional,
            'created_by' => null,
        ];
    }

    public function cutiBersama(): static
    {
        return $this->state(fn (array $attributes): array => [
            'type' => HolidayType::CutiBersama,
        ]);
    }
}
