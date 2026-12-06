<?php

namespace Database\Factories;

use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveRequest>
 */
class LeaveRequestFactory extends Factory
{
    protected $model = LeaveRequest::class;

    public function definition(): array
    {
        $start = fake()->dateTimeBetween('+1 week', '+2 months');

        return [
            'user_id' => User::factory()->operator(),
            'type' => LeaveType::Cuti,
            'start_date' => $start->format('Y-m-d'),
            'end_date' => (clone $start)->modify('+1 day')->format('Y-m-d'),
            'reason' => fake()->sentence(),
            'attachment_path' => null,
            'status' => LeaveStatus::Pending,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_note' => null,
        ];
    }

    public function forOperator(User $operator): static
    {
        return $this->state(fn (array $attributes): array => [
            'user_id' => $operator->id,
        ]);
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => LeaveStatus::Approved,
            'reviewed_at' => now(),
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => LeaveStatus::Rejected,
            'reviewed_at' => now(),
            'review_note' => 'Tidak dapat disetujui.',
        ]);
    }

    public function between(string $start, string $end): static
    {
        return $this->state(fn (array $attributes): array => [
            'start_date' => $start,
            'end_date' => $end,
        ]);
    }
}
