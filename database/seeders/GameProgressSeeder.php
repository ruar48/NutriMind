<?php

namespace Database\Seeders;

use App\Enums\ProgressStatus;
use App\Models\CheckpointAnswer;
use App\Models\Classroom;
use App\Models\MindChallengeRun;
use App\Models\Mission;
use App\Models\MissionProgress;
use App\Models\SchoolYear;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\LevelCalculator;
use Database\Seeders\Support\BulkInsert;
use Database\Seeders\Support\Catalog\GameQuestionCatalog;
use Database\Seeders\Support\DemoClock;
use Database\Seeders\Support\DemoRandom;
use Database\Seeders\Support\LearnerProfile;
use Database\Seeders\Support\LearnerProfiles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Seeds what the demo learners would have synced from the Unity game over the last six weeks, so the teacher's
 * "Checkpoint answers", the learners' points and the in-game leaderboard have something to show:
 *
 * - progress on the game missions (GameDemoSeeder) of each learner's Science and PE classrooms, played in order,
 *   with every completed checkpoint's five answers, using the game's own question IDs and texts;
 * - a few "Test the Mind" runs per learner who played;
 * - the points of both added to the learner's total, with the level to match.
 *
 * Stronger learners get more answers right and get further. A learner who already has game mission progress or mind
 * challenge runs (synced from the game, or seeded before) is left alone, so running it again changes nothing and it
 * never overwrites real progress. The two game demo learners are left alone too: their demos start from zero.
 *
 * Run it after the normal seed and GameDemoSeeder: `php artisan db:seed --class=GameProgressSeeder`.
 */
class GameProgressSeeder extends Seeder
{
    /**
     * The days of game play seeded, up to the moment of seeding.
     */
    private const DAYS_OF_PLAY = 42;

    /**
     * How a learner's chance of a correct answer differs on each mission of a world (later missions are harder).
     */
    private const MISSION_ADJUSTMENT = [1 => 0.06, 2 => 0.0, 3 => -0.08];

    /**
     * The most "Test the Mind" runs a very engaged learner played.
     */
    private const MAX_MIND_RUNS = 8;

    /**
     * The seeded random stream in use: each learner's world and mind challenges have their own stream, so a learner's
     * outcome does not depend on which other learners are seeded (and a learner left without progress stays so).
     */
    private DemoRandom $random;

    /**
     * The anchored clock of this run.
     */
    private DemoClock $clock;

    /**
     * Run the database seeds.
     */
    public function run(LevelCalculator $levels): void
    {
        $missions = Mission::query()->whereNotNull('game_key')->where('is_active', true)->orderBy('game_key')->get();

        if ($missions->isEmpty()) {
            $this->command?->warn('No game missions yet: run `php artisan db:seed --class=GameDemoSeeder` first.');

            return;
        }

        $this->clock = DemoClock::start();
        $profiles = LearnerProfiles::load($this->clock->now);
        $skipped = $this->learnersToLeaveAlone($missions);

        $missionRows = [];
        $answers = [];
        $runRows = [];
        $gained = [];
        $lastPlayed = [];

        foreach ($missions->groupBy(fn (Mission $mission): string => $mission->subject_id.'-'.$mission->grade_level?->value) as $worldMissions) {
            $first = $worldMissions->first();

            foreach ($this->learnersOf($first->subject_id, $first->grade_level?->value) as $studentId) {
                $profile = $profiles[$studentId] ?? null;

                if ($profile === null || ! $profile->hasPlayed || isset($skipped[$studentId])) {
                    continue;
                }

                $this->random = DemoRandom::stream("game-progress-{$studentId}-{$first->game_key}");

                foreach ($this->playWorld($profile, $worldMissions->values()) as $played) {
                    $missionRows[] = ['mission_id' => $played['mission_id'], 'student_id' => $studentId, ...$played['row']];
                    $answers[$played['mission_id'].'-'.$studentId] = $played['answers'];
                    $gained[$studentId] = ($gained[$studentId] ?? 0) + $played['row']['points_earned'];
                    $lastPlayed[$studentId] = max($lastPlayed[$studentId] ?? 0, $played['last_at']);
                }
            }
        }

        foreach (array_keys($lastPlayed) as $studentId) {
            $this->random = DemoRandom::stream("game-mind-challenge-{$studentId}");

            foreach ($this->mindChallengeRuns($profiles[$studentId], $studentId) as $run) {
                $runRows[] = $run['row'];
                $gained[$studentId] += $run['points'];
                $lastPlayed[$studentId] = max($lastPlayed[$studentId], $run['at']);
            }
        }

        DB::transaction(function () use ($missionRows, $answers, $runRows, $gained, $lastPlayed, $levels): void {
            BulkInsert::models(MissionProgress::class, $missionRows);
            BulkInsert::models(CheckpointAnswer::class, $this->answerRows($answers));
            BulkInsert::models(MindChallengeRun::class, $runRows);
            $this->addPoints($levels, $gained, $lastPlayed);
        });

        $this->command?->info(sprintf(
            'Seeded game progress for %d learners: %d missions, %d checkpoint answers, %d mind challenge runs.',
            count($lastPlayed),
            count($missionRows),
            array_sum(array_map('count', $answers)),
            count($runRows),
        ));
    }

    /**
     * Get the learners whose game progress must not change: the game demo learners and every learner who already
     * has progress on a game mission or a mind challenge run, keyed by user ID.
     *
     * @param  Collection<int, Mission>  $missions
     * @return array<int, true>
     */
    private function learnersToLeaveAlone(Collection $missions): array
    {
        return User::query()
            ->whereIn('username', array_keys(GameDemoSeeder::LEARNERS))
            ->orWhereHas('missionProgress', fn (Builder $progress) => $progress->whereIn('mission_id', $missions->modelKeys()))
            ->orWhereHas('mindChallengeRuns')
            ->pluck('id')
            ->mapWithKeys(fn (int $id): array => [$id => true])
            ->all();
    }

    /**
     * Get the learners of the active classrooms of the subject and grade this school year, in ID order.
     *
     * @return list<int>
     */
    private function learnersOf(int $subjectId, ?int $grade): array
    {
        $classrooms = Classroom::query()
            ->active()
            ->where('subject_id', $subjectId)
            ->when($grade !== null, fn (Builder $query) => $query->where('grade_level', $grade))
            ->whereIn('school_year_id', SchoolYear::query()->active()->select('id'))
            ->pluck('id');

        return (new Classroom)->students()->newPivotStatement()
            ->whereIn('classroom_id', $classrooms->all())
            ->distinct()
            ->orderBy('student_id')
            ->pluck('student_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Play a world's missions in order: a learner moves on only after finishing a mission's final challenge.
     *
     * @param  Collection<int, Mission>  $missions  the world's missions, first mission first
     * @return list<array{mission_id: int, last_at: int, row: array<string, mixed>, answers: list<array<string, mixed>>}>
     */
    private function playWorld(LearnerProfile $profile, Collection $missions): array
    {
        $played = [];
        $until = min($profile->activeUntil($this->clock->now), $this->clock->now - 10 * 60);
        $from = $this->clock->now - self::DAYS_OF_PLAY * DemoClock::DAY;

        foreach ($missions as $index => $mission) {
            $number = $index + 1;

            if ($until - $from < 2 * DemoClock::HOUR || ! $this->random->chance($profile->engagement * ($number === 1 ? 0.95 : 0.8))) {
                break;
            }

            $mission = $this->playMission($profile, $mission, $number, $from, $until);
            $played[] = $mission;

            if ($mission['row']['status'] !== ProgressStatus::Completed->value) {
                break;
            }

            $from = $mission['last_at'] + DemoClock::HOUR;
        }

        return $played;
    }

    /**
     * Play one mission: some or all of its checkpoints, then perhaps its final challenge.
     *
     * Points and progress follow the server's sync rules: 10 points per correct checkpoint answer plus the mission's
     * reward for the final challenge, and 25% per completed checkpoint until the final challenge makes it 100%.
     *
     * @return array{mission_id: int, last_at: int, row: array<string, mixed>, answers: list<array<string, mixed>>}
     */
    private function playMission(LearnerProfile $profile, Mission $mission, int $number, int $from, int $until): array
    {
        $checkpoints = GameQuestionCatalog::checkpoints($mission->game_key);
        $completedCount = $this->random->chance(0.6 + 0.3 * $profile->ability) ? count($checkpoints) : $this->random->int(1, max(1, count($checkpoints) - 1));
        $isFinished = $completedCount === count($checkpoints) && $this->random->chance(0.35 + 0.55 * $profile->ability);

        $startedAt = DemoClock::playTime($this->random, $from, max($from, $until - DemoClock::HOUR));
        $moment = $startedAt;
        $answers = [];
        $correctAnswers = 0;

        foreach (array_slice($checkpoints, 0, $completedCount, true) as $checkpointId => $questions) {
            $moment = min($until, $moment + $this->random->int(10, 120) * 60);

            foreach ($questions as $position => $question) {
                $isCorrect = $this->random->chance(max(0.2, min(0.97, $this->random->normal($profile->ability + self::MISSION_ADJUSTMENT[$number], 0.08))));
                $chosen = $isCorrect ? $question['correct'] : $this->wrongOption($question);
                $correctAnswers += $isCorrect ? 1 : 0;

                $answers[] = [
                    'checkpoint_key' => $checkpointId,
                    'question_key' => $question['id'],
                    'position' => $position + 1,
                    'question_text' => $question['text'],
                    'selected_answer' => $question['options'][$chosen],
                    'correct_answer' => $question['options'][$question['correct']],
                    'is_correct' => $isCorrect,
                    'created_at' => DemoClock::format($moment),
                    'updated_at' => DemoClock::format($moment),
                ];
            }
        }

        $completedAt = $isFinished ? min($until, $moment + $this->random->int(5, 45) * 60) : null;
        $lastAt = $completedAt ?? $moment;
        $points = $correctAnswers * (int) config('nutrimind.game.points_per_correct_answer') + ($isFinished ? $mission->points_reward : 0);

        return [
            'mission_id' => $mission->id,
            'last_at' => $lastAt,
            'answers' => $answers,
            'row' => [
                'status' => ($isFinished ? ProgressStatus::Completed : ProgressStatus::InProgress)->value,
                'progress_percent' => $isFinished ? 100 : intdiv($completedCount * 100, count($checkpoints) + 1),
                'points_earned' => $points,
                'started_at' => DemoClock::format($startedAt),
                'completed_at' => $completedAt === null ? null : DemoClock::format($completedAt),
                'synced_at' => DemoClock::format($lastAt),
                'created_at' => DemoClock::format($startedAt),
                'updated_at' => DemoClock::format($lastAt),
            ],
        ];
    }

    /**
     * Pick one of a question's wrong options.
     *
     * @param  array{options: list<string>, correct: int}  $question
     */
    private function wrongOption(array $question): int
    {
        return $this->random->pick(array_values(array_diff(array_keys($question['options']), [$question['correct']])));
    }

    /**
     * Play a few "Test the Mind" runs; a run's points follow the server: +5 per correct answer, -3 per wrong one.
     *
     * @return list<array{at: int, points: int, row: array<string, mixed>}>
     */
    private function mindChallengeRuns(LearnerProfile $profile, int $studentId): array
    {
        $questionsPerRun = (int) config('nutrimind.game.mind_challenge.questions_per_run');
        $until = min($profile->activeUntil($this->clock->now), $this->clock->now - 10 * 60);
        $from = $until - self::DAYS_OF_PLAY * DemoClock::DAY;
        $runCount = $this->random->int(0, (int) round($profile->engagement * self::MAX_MIND_RUNS));
        $runs = [];

        for ($run = 1; $run <= $runCount; $run++) {
            $correct = 0;

            for ($question = 0; $question < $questionsPerRun; $question++) {
                $correct += $this->random->chance(max(0.2, min(0.95, $this->random->normal($profile->ability, 0.1)))) ? 1 : 0;
            }

            $playedAt = DemoClock::playTime($this->random, $from, $until);
            $wrong = $questionsPerRun - $correct;

            $runs[] = [
                'at' => $playedAt,
                'points' => $correct * (int) config('nutrimind.game.mind_challenge.points_per_correct')
                    - $wrong * (int) config('nutrimind.game.mind_challenge.points_per_wrong'),
                'row' => [
                    'student_id' => $studentId,
                    'run_key' => "demo-{$studentId}-{$run}",
                    'correct_count' => $correct,
                    'wrong_count' => $wrong,
                    'played_at' => DemoClock::format($playedAt),
                    'created_at' => DemoClock::format($playedAt),
                    'updated_at' => DemoClock::format($playedAt),
                ],
            ];
        }

        return $runs;
    }

    /**
     * Attach the answers to the mission progress rows they belong to, now that those rows have IDs.
     *
     * @param  array<string, list<array<string, mixed>>>  $answers  keyed by "missionId-studentId"
     * @return list<array<string, mixed>>
     */
    private function answerRows(array $answers): array
    {
        $progressIds = MissionProgress::query()
            ->whereIn('student_id', array_unique(array_map(fn (string $key): int => (int) explode('-', $key)[1], array_keys($answers))))
            ->get(['id', 'mission_id', 'student_id'])
            ->mapWithKeys(fn (MissionProgress $progress): array => [$progress->mission_id.'-'.$progress->student_id => $progress->id]);

        $rows = [];

        foreach ($answers as $key => $missionAnswers) {
            foreach ($missionAnswers as $answer) {
                $rows[] = ['mission_progress_id' => $progressIds[$key], ...$answer];
            }
        }

        return $rows;
    }

    /**
     * Add the game points to each learner's total (never below zero), with the level to match, and move their last
     * activity and sync forward to their latest game play.
     *
     * @param  array<int, int>  $gained
     * @param  array<int, int>  $lastPlayed
     */
    private function addPoints(LevelCalculator $levels, array $gained, array $lastPlayed): void
    {
        $profiles = StudentProfile::query()->whereIn('user_id', array_keys($gained))->get()->keyBy('user_id');

        foreach ($gained as $studentId => $points) {
            $profile = $profiles[$studentId];
            $total = max(0, (int) $profile->total_points + $points);
            $playedAt = DemoClock::format($lastPlayed[$studentId]);

            StudentProfile::query()->whereKey($profile->id)->toBase()->update([
                'total_points' => $total,
                'level' => $levels->levelFor($total),
                'last_active_at' => max((string) $profile->getRawOriginal('last_active_at'), $playedAt),
                'last_synced_at' => max((string) $profile->getRawOriginal('last_synced_at'), $playedAt),
            ]);
        }
    }
}
