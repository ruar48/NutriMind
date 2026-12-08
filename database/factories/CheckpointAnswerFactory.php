<?php

namespace Database\Factories;

use App\Models\CheckpointAnswer;
use App\Models\MissionProgress;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CheckpointAnswer>
 */
class CheckpointAnswerFactory extends Factory
{
    /**
     * Define the model's default state: a correct answer to the first question of the first checkpoint.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $answer = fake()->words(2, true);

        return [
            'mission_progress_id' => MissionProgress::factory(),
            'checkpoint_key' => 'CP1',
            'question_key' => 'CP1-Q'.fake()->unique()->numberBetween(1, 99999),
            'position' => 1,
            'question_text' => rtrim(fake()->sentence(), '.').'?',
            'selected_answer' => $answer,
            'correct_answer' => $answer,
            'is_correct' => true,
        ];
    }

    /**
     * Indicate that the learner chose a wrong answer.
     */
    public function wrong(): static
    {
        return $this->state([
            'selected_answer' => fn (): string => fake()->words(3, true),
            'is_correct' => false,
        ]);
    }
}
