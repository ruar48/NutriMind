<?php

namespace Database\Factories;

use App\Models\MindChallengeRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<MindChallengeRun>
 */
class MindChallengeRunFactory extends Factory
{
    /**
     * Define the model's default state: a finished run of three questions played in the last two weeks.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $correct = fake()->numberBetween(0, 3);

        return [
            'student_id' => User::factory()->student(),
            'run_key' => (string) Str::uuid(),
            'correct_count' => $correct,
            'wrong_count' => 3 - $correct,
            'played_at' => now()->subMinutes(fake()->numberBetween(5, 20160)),
        ];
    }
}
