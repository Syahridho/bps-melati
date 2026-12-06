<?php

namespace Database\Factories;

use App\Models\OperatorLoginLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OperatorLoginLog>
 */
class OperatorLoginLogFactory extends Factory
{
    protected $model = OperatorLoginLog::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory()->operator(),
            'logged_in_at' => now(),
            'date' => now()->toDateString(),
            'ip_address' => fake()->ipv4(),
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
            'is_on_duty' => false,
            'late_minutes' => null,
        ];
    }

    public function onDuty(?int $lateMinutes = 0): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_on_duty' => true,
            'late_minutes' => $lateMinutes,
        ]);
    }
}
