<?php

namespace Database\Factories;

use App\Enums\DutyStatus;
use App\Models\DutySchedule;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DutySchedule>
 */
class DutyScheduleFactory extends Factory
{
    protected $model = DutySchedule::class;

    public function definition(): array
    {
        return [
            'date' => fake()->unique()->dateTimeBetween('-1 month', '+2 months')->format('Y-m-d'),
            'user_id' => User::factory()->operator(),
            'assigned_by' => null,
            'note' => null,
            'status' => DutyStatus::Active,
        ];
    }

    public function forOperator(User $operator): static
    {
        return $this->state(fn (array $attributes): array => [
            'user_id' => $operator->id,
        ]);
    }

    public function onDate(string $date): static
    {
        return $this->state(fn (array $attributes): array => [
            'date' => $date,
        ]);
    }

    public function conflict(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => DutyStatus::Conflict,
        ]);
    }
}
