<?php

namespace App\Services\Game;

use App\Models\QuizAttempt;
use App\Models\User;
use App\Services\LevelCalculator;
use Illuminate\Container\Attributes\Scoped;

/**
 * Recalculates a learner's total points (XP) and level from what the server has recorded.
 *
 * Total = the points of every mission progress record + the best submitted score of every quiz + the points of the
 * "Test the Mind" challenges (correct answers add, wrong answers take away), never below zero. The total is
 * rebuilt from the records instead of being added to, so a repeated game sync or a quiz retake never counts the
 * same points twice, and the number the game keeps on the device is never trusted.
 */
#[Scoped]
class StudentPoints
{
    public function __construct(private LevelCalculator $levels) {}

    /**
     * Store the learner's recalculated total points and level on their profile; a learner without one is skipped.
     */
    public function recalculate(User $student): void
    {
        $profile = $student->studentProfile()->first();

        if ($profile === null) {
            return;
        }

        $missionPoints = (int) $student->missionProgress()->sum('points_earned');

        $quizPoints = (int) QuizAttempt::query()
            ->where('student_id', $student->getKey())
            ->submitted()
            ->selectRaw('max(score) as best_score')
            ->groupBy('quiz_id')
            ->pluck('best_score')
            ->sum();

        $mindChallengeAnswers = $student->mindChallengeRuns()
            ->toBase()
            ->selectRaw('coalesce(sum(correct_count), 0) as correct, coalesce(sum(wrong_count), 0) as wrong')
            ->first();

        $mindChallengePoints = (int) $mindChallengeAnswers->correct * (int) config('nutrimind.game.mind_challenge.points_per_correct')
            - (int) $mindChallengeAnswers->wrong * (int) config('nutrimind.game.mind_challenge.points_per_wrong');

        $totalPoints = max(0, $missionPoints + $quizPoints + $mindChallengePoints);

        $profile->forceFill([
            'total_points' => $totalPoints,
            'level' => $this->levels->levelFor($totalPoints),
        ])->save();

        $student->setRelation('studentProfile', $profile);
    }
}
