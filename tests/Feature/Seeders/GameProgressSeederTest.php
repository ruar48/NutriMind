<?php

use App\Enums\GradeLevel;
use App\Enums\ProgressStatus;
use App\Models\CheckpointAnswer;
use App\Models\Classroom;
use App\Models\MindChallengeRun;
use App\Models\Mission;
use App\Models\MissionProgress;
use App\Models\SchoolYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\LevelCalculator;
use Database\Seeders\GameDemoSeeder;
use Database\Seeders\GameProgressSeeder;

/**
 * Create a Grade 5 Science classroom (a game world) and a Grade 5 Health classroom (no game world) in the active
 * school year, each with learners who joined a month ago and start with 100 points, then seed the game missions.
 *
 * @return array{science: list<User>, health: User}
 */
function gameProgressSchool(): array
{
    $year = SchoolYear::factory()->active()->create();
    $science = Classroom::factory()->for($year)->for(Subject::factory()->create(['code' => 'SCIENCE']))->create(['grade_level' => GradeLevel::Five]);
    $health = Classroom::factory()->for($year)->for(Subject::factory()->create(['code' => 'HEALTH']))->create(['grade_level' => GradeLevel::Five]);
    $learner = fn (Classroom $classroom): User => tap(
        User::factory()->student(GradeLevel::Five)->enrolledIn($classroom)->create(['created_at' => now()->subDays(30)]),
        fn (User $student) => $student->studentProfile->forceFill(['total_points' => 100, 'level' => 1])->save(),
    );

    $school = ['science' => array_map(fn (): User => $learner($science), range(1, 12)), 'health' => $learner($health)];
    test()->seed(GameDemoSeeder::class);

    return $school;
}

it('gives learners of game-world classrooms consistent game progress, answers and mind challenge runs', function () {
    $school = gameProgressSchool();

    $this->seed(GameProgressSeeder::class);

    $scienceMissions = Mission::query()->where('game_key', 'like', 'G5-SCI-%')->pluck('id', 'game_key');
    $progress = MissionProgress::query()->with(['mission', 'checkpointAnswers'])->get();

    expect($progress)->not->toBeEmpty()
        ->and($progress->pluck('mission_id')->unique()->diff($scienceMissions->values()))->toBeEmpty()
        ->and(MindChallengeRun::query()->exists())->toBeTrue();

    foreach ($progress as $missionProgress) {
        $answers = $missionProgress->checkpointAnswers;
        $finished = $missionProgress->status === ProgressStatus::Completed;

        expect($answers->count() % 5)->toBe(0)
            ->and($answers->pluck('question_key')->every(fn (string $key): bool => str_starts_with($key, $missionProgress->mission->game_key.'-CP')))->toBeTrue()
            ->and($answers->whereNull('question_text'))->toBeEmpty()
            ->and($answers->every(fn (CheckpointAnswer $answer): bool => $answer->is_correct === ($answer->selected_answer === $answer->correct_answer)))->toBeTrue()
            ->and($missionProgress->points_earned)->toBe($answers->where('is_correct', true)->count() * 10 + ($finished ? 100 : 0))
            ->and($missionProgress->progress_percent)->toBe($finished ? 100 : intdiv($answers->count() / 5 * 100, 4));
    }

    foreach ($school['science'] as $student) {
        $runs = $student->mindChallengeRuns()->get();
        $expected = max(0, 100
            + (int) $student->missionProgress()->sum('points_earned')
            + (int) $runs->sum(fn (MindChallengeRun $run): int => $run->correct_count * 5 - $run->wrong_count * 3));

        expect($runs->every(fn (MindChallengeRun $run): bool => $run->correct_count + $run->wrong_count === 3))->toBeTrue()
            ->and($student->studentProfile->refresh())
            ->total_points->toBe($expected)
            ->level->toBe(app(LevelCalculator::class)->levelFor($expected));
    }

    expect($school['health']->missionProgress()->exists())->toBeFalse()
        ->and($school['health']->mindChallengeRuns()->exists())->toBeFalse()
        ->and($school['health']->studentProfile->refresh()->total_points)->toBe(100);
});

it('leaves learners who already have game progress alone, so running it again changes nothing', function () {
    $school = gameProgressSchool();
    $synced = $school['science'][0];
    MindChallengeRun::factory()->for($synced, 'student')->create(['run_key' => 'synced-run', 'correct_count' => 3, 'wrong_count' => 0]);

    $this->seed(GameProgressSeeder::class);
    $counts = [MissionProgress::query()->count(), CheckpointAnswer::query()->count(), MindChallengeRun::query()->count()];
    $points = User::query()->with('studentProfile')->get()->mapWithKeys(fn (User $user): array => [$user->id => $user->studentProfile?->total_points])->all();

    $this->seed(GameProgressSeeder::class);

    expect([MissionProgress::query()->count(), CheckpointAnswer::query()->count(), MindChallengeRun::query()->count()])->toBe($counts)
        ->and(User::query()->with('studentProfile')->get()->mapWithKeys(fn (User $user): array => [$user->id => $user->studentProfile?->total_points])->all())->toBe($points)
        ->and($synced->mindChallengeRuns()->pluck('run_key')->all())->toBe(['synced-run'])
        ->and($synced->missionProgress()->exists())->toBeFalse()
        ->and($synced->studentProfile->refresh()->total_points)->toBe(100);
});

it('leaves the game demo learners without progress', function () {
    gameProgressSchool();

    $this->seed(GameProgressSeeder::class);

    $demoLearners = User::query()->whereIn('username', array_keys(GameDemoSeeder::LEARNERS))->pluck('id');
    expect(MissionProgress::query()->whereIn('student_id', $demoLearners)->exists())->toBeFalse()
        ->and(MindChallengeRun::query()->whereIn('student_id', $demoLearners)->exists())->toBeFalse();
});

it('seeds nothing before the game missions exist', function () {
    $classroom = Classroom::factory()->for(SchoolYear::factory()->active()->create())->create();
    User::factory()->student()->enrolledIn($classroom)->create(['created_at' => now()->subDays(30)]);

    $this->artisan('db:seed', ['--class' => GameProgressSeeder::class])
        ->expectsOutputToContain('No game missions yet')
        ->assertSuccessful();

    expect(MissionProgress::query()->count())->toBe(0)
        ->and(MindChallengeRun::query()->count())->toBe(0);
});
