<?php

namespace App\Services\Game;

use App\Enums\ProgressStatus;
use App\Models\MindChallengeRun;
use App\Models\Mission;
use App\Models\MissionProgress;
use App\Models\Reward;
use App\Models\User;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stores the progress the Unity game uploads: the learner's whole save file (StudentSave), sent as-is.
 *
 * - Missions are found by their game key ("G5-ENG-M1"); a mission no administrator gave that key is ignored.
 * - A mission's points are recomputed from its completed checkpoints (correct answers × points per correct
 *   answer) plus the mission's reward points once its final challenge is complete. Progress is 25% per completed
 *   checkpoint and 100% once the final challenge is done.
 * - A sync never takes progress away: points and percentage only grow, and a completed mission stays completed,
 *   so an older save uploaded from another device cannot undo newer progress.
 * - Rewards are matched to active rewards by name and are only ever added.
 * - A completed checkpoint's answers are stored question by question, with the texts the game sent, so teachers can
 *   see which questions learners missed. Like the points, they are only replaced by answers with at least as many
 *   correct ones.
 * - "Test the Mind" runs are stored by the game's run ID, so a run uploaded twice counts once; its counts only grow.
 * - Written answers and the game's own practice quizzes are not stored; quizzes reach the server as attempts.
 */
#[Scoped]
class ProgressSync
{
    public function __construct(private StudentPoints $points) {}

    /**
     * Store the save's progress and return what the server could not match and the mind challenge runs it stored.
     *
     * "stored.mind_challenge_runs" lets the game drop those runs from its save: it only drops what is listed, so a
     * server that does not store runs never makes the game lose them.
     *
     * @param  array{missions?: list<array{missionId: string, finalChallengeComplete?: bool, checkpoints?: list<array{checkpointId: string, completed?: bool, correctCount?: int}>}>, collectedRewards?: list<string>, mindChallengeRuns?: list<array{runId: string, correctCount: int, wrongCount: int, playedAt?: ?string}>}  $save
     * @return array{ignored: array{missions: list<string>, rewards: list<string>}, stored: array{mind_challenge_runs: list<string>}}
     */
    public function sync(User $student, array $save): array
    {
        return DB::transaction(function () use ($student, $save): array {
            $student->studentProfile()->lockForUpdate()->first();

            $ignoredMissions = $this->syncMissions($student, $save['missions'] ?? []);
            $ignoredRewards = $this->syncRewards($student, $save['collectedRewards'] ?? []);
            $storedRuns = $this->syncMindChallengeRuns($student, $save['mindChallengeRuns'] ?? []);

            $student->studentProfile()->update(['last_synced_at' => now(), 'last_active_at' => now()]);
            $this->points->recalculate($student);

            return [
                'ignored' => ['missions' => $ignoredMissions, 'rewards' => $ignoredRewards],
                'stored' => ['mind_challenge_runs' => $storedRuns],
            ];
        });
    }

    /**
     * Create or advance the learner's mission progress records.
     *
     * @param  list<array{missionId: string, finalChallengeComplete?: bool, checkpoints?: list<array{checkpointId: string, completed?: bool, correctCount?: int}>}>  $entries
     * @return list<string>
     */
    private function syncMissions(User $student, array $entries): array
    {
        $missions = Mission::query()
            ->whereIn('game_key', array_column($entries, 'missionId'))
            ->get()
            ->keyBy('game_key');

        $existingProgress = $student->missionProgress()
            ->whereIn('mission_id', $missions->modelKeys())
            ->get()
            ->keyBy('mission_id');

        $ignored = [];

        foreach ($entries as $entry) {
            $mission = $missions->get($entry['missionId']);

            if ($mission === null) {
                $ignored[] = $entry['missionId'];

                continue;
            }

            $progress = $existingProgress->get($mission->id) ?? new MissionProgress(['mission_id' => $mission->id]);
            $this->advance($progress, $mission, $entry);
            $student->missionProgress()->save($progress);
            $this->syncCheckpointAnswers($progress, $entry['checkpoints'] ?? []);
        }

        return $ignored;
    }

    /**
     * Apply one mission entry of the save to the progress record without lowering anything already recorded.
     *
     * @param  array{missionId: string, finalChallengeComplete?: bool, checkpoints?: list<array{checkpointId: string, completed?: bool, correctCount?: int}>}  $entry
     */
    private function advance(MissionProgress $progress, Mission $mission, array $entry): void
    {
        $checkpointsPerMission = (int) config('nutrimind.game.checkpoints_per_mission');
        $questionsPerCheckpoint = (int) config('nutrimind.game.questions_per_checkpoint');
        $pointsPerCorrectAnswer = (int) config('nutrimind.game.points_per_correct_answer');

        /** @var Collection<int, array{checkpointId: string, completed?: bool, correctCount?: int}> $completedCheckpoints */
        $completedCheckpoints = collect($entry['checkpoints'] ?? [])
            ->filter(fn (array $checkpoint): bool => (bool) ($checkpoint['completed'] ?? false))
            ->unique('checkpointId')
            ->take($checkpointsPerMission);

        $isFinished = (bool) ($entry['finalChallengeComplete'] ?? false);

        $points = (int) $completedCheckpoints->sum(
            fn (array $checkpoint): int => min($questionsPerCheckpoint, max(0, (int) ($checkpoint['correctCount'] ?? 0))) * $pointsPerCorrectAnswer,
        ) + ($isFinished ? $mission->points_reward : 0);

        $percent = $isFinished ? 100 : intdiv($completedCheckpoints->count() * 100, $checkpointsPerMission + 1);

        $wasCompleted = $progress->status === ProgressStatus::Completed;

        $progress->fill([
            'status' => $isFinished || $wasCompleted ? ProgressStatus::Completed : ProgressStatus::InProgress,
            'progress_percent' => max((int) $progress->progress_percent, $percent),
            'points_earned' => max((int) $progress->points_earned, $points),
            'started_at' => $progress->started_at ?? now(),
            'completed_at' => $progress->completed_at ?? ($isFinished ? now() : null),
            'synced_at' => now(),
        ]);
    }

    /**
     * Give the learner the active rewards named in the save that they do not have yet.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private function syncRewards(User $student, array $names): array
    {
        $names = array_values(array_unique($names));

        $rewards = Reward::query()->active()->whereIn('name', $names)->get();
        $ownedRewardIds = $student->rewards()->pluck('rewards.id')->all();

        $student->rewards()->attach(
            $rewards->reject(fn (Reward $reward): bool => in_array($reward->id, $ownedRewardIds, true))
                ->mapWithKeys(fn (Reward $reward): array => [$reward->id => ['awarded_at' => now()]])
                ->all(),
        );

        return array_values(array_diff($names, $rewards->pluck('name')->all()));
    }

    /**
     * Store the answers of the mission's completed checkpoints, keeping a checkpoint's stored answers when they have
     * more correct ones than the save's (an older save, or a worse replay).
     *
     * @param  list<array{checkpointId: string, completed?: bool, responses?: list<array{questionId: string, correct: bool, questionText?: ?string, selectedAnswer?: ?string, correctAnswer?: ?string}>}>  $checkpoints
     */
    private function syncCheckpointAnswers(MissionProgress $progress, array $checkpoints): void
    {
        $answered = collect($checkpoints)
            ->filter(fn (array $checkpoint): bool => (bool) ($checkpoint['completed'] ?? false) && ($checkpoint['responses'] ?? []) !== [])
            ->unique('checkpointId')
            ->take((int) config('nutrimind.game.checkpoints_per_mission'));

        if ($answered->isEmpty()) {
            return;
        }

        $storedCorrect = $progress->checkpointAnswers()
            ->toBase()
            ->groupBy('checkpoint_key')
            ->selectRaw('checkpoint_key, sum(case when is_correct then 1 else 0 end) as correct')
            ->pluck('correct', 'checkpoint_key');

        foreach ($answered as $checkpoint) {
            $responses = collect($checkpoint['responses'])->unique('questionId')->values();
            $correct = $responses->filter(fn (array $response): bool => (bool) $response['correct'])->count();

            if ($storedCorrect->has($checkpoint['checkpointId']) && (int) $storedCorrect[$checkpoint['checkpointId']] > $correct) {
                continue;
            }

            $progress->checkpointAnswers()
                ->where(fn (Builder $answers) => $answers
                    ->where('checkpoint_key', $checkpoint['checkpointId'])
                    ->orWhereIn('question_key', $responses->pluck('questionId')->all()))
                ->delete();

            $progress->checkpointAnswers()->createMany($responses->map(fn (array $response, int $index): array => [
                'checkpoint_key' => $checkpoint['checkpointId'],
                'question_key' => $response['questionId'],
                'position' => $index + 1,
                'question_text' => $response['questionText'] ?? null,
                'selected_answer' => $response['selectedAnswer'] ?? null,
                'correct_answer' => $response['correctAnswer'] ?? null,
                'is_correct' => (bool) $response['correct'],
            ])->all());
        }
    }

    /**
     * Store the save's "Test the Mind" runs by their game run ID, never lowering a run's counts and never letting a
     * run hold more answers than a run has questions.
     *
     * @param  list<array{runId: string, correctCount: int, wrongCount: int, playedAt?: ?string}>  $runs
     * @return list<string> the run IDs stored
     */
    private function syncMindChallengeRuns(User $student, array $runs): array
    {
        if ($runs === []) {
            return [];
        }

        $questionsPerRun = (int) config('nutrimind.game.mind_challenge.questions_per_run');

        $stored = $student->mindChallengeRuns()
            ->whereIn('run_key', array_column($runs, 'runId'))
            ->get()
            ->keyBy('run_key');

        MindChallengeRun::query()->upsert(
            array_map(function (array $run) use ($stored, $student, $questionsPerRun): array {
                $existing = $stored->get($run['runId']);
                $correct = max((int) $existing?->correct_count, min($questionsPerRun, (int) $run['correctCount']));
                $wrong = min($questionsPerRun - $correct, max((int) $existing?->wrong_count, (int) $run['wrongCount']));

                return [
                    'student_id' => $student->getKey(),
                    'run_key' => $run['runId'],
                    'correct_count' => $correct,
                    'wrong_count' => $wrong,
                    'played_at' => $existing?->played_at
                        ?? (filled($run['playedAt'] ?? null) ? Carbon::parse($run['playedAt'])->setTimezone(config('app.timezone')) : now()),
                ];
            }, $runs),
            ['student_id', 'run_key'],
            ['correct_count', 'wrong_count', 'played_at', 'updated_at'],
        );

        return array_values(array_column($runs, 'runId'));
    }
}
