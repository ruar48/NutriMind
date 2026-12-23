<?php

use App\Enums\ProgressStatus;
use App\Models\CheckpointAnswer;
use App\Models\Classroom;
use App\Models\MindChallengeRun;
use App\Models\Mission;
use App\Models\MissionProgress;
use App\Models\Reward;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Laravel\Sanctum\Sanctum;

/**
 * A save file as the Unity game serializes its StudentSave class.
 *
 * @param  list<array<string, mixed>>  $missions
 * @param  list<string>  $collectedRewards
 * @return array<string, mixed>
 */
function gameSave(User $student, array $missions = [], array $collectedRewards = []): array
{
    return [
        'studentId' => (string) $student->id,
        'grade' => 5,
        'totalPoints' => 999999,
        'collectedRewards' => $collectedRewards,
        'missions' => $missions,
        'quizHistory' => [['quizId' => 'ENG', 'score' => 8, 'totalQuestions' => 10, 'percentage' => 80, 'passed' => true, 'timestamp' => '2026-11-23T02:00:00Z']],
        'totalQuizzesTaken' => 1,
        'totalQuizzesPassed' => 1,
        'highestQuizScore' => 8,
        'lastSavedAt' => '2026-11-24T01:59:00Z',
        'needsSync' => true,
    ];
}

/**
 * One mission of a save file: the correct counts of its completed checkpoints, in order.
 *
 * @param  list<int>  $correctCounts
 * @return array<string, mixed>
 */
function gameSaveMission(string $missionId, array $correctCounts, bool $finalChallengeComplete = false): array
{
    return [
        'missionId' => $missionId,
        'finalChallengeComplete' => $finalChallengeComplete,
        'checkpoints' => array_map(fn (int $correctCount, int $index): array => [
            'checkpointId' => $missionId.'-CP'.($index + 1),
            'completed' => true,
            'correctCount' => $correctCount,
            'pointsEarned' => 5000,
            'rewardName' => '',
            'responses' => [['questionId' => 'Q1', 'selectedIndex' => 0, 'correct' => true]],
        ], $correctCounts, array_keys($correctCounts)),
        'writtenResponses' => [['stepId' => 'S1', 'text' => 'I eat vegetables.']],
    ];
}

it('shows a newly synced mission in the admin and teacher progress updates', function () {
    $classroom = Classroom::factory()->create();
    $student = User::factory()->student()->enrolledIn($classroom)->create();
    $admin = User::factory()->admin()->create();
    $mission = Mission::factory()->for($classroom->subject)->create(['game_key' => 'G5-ENG-M1']);
    $headers = ['X-Learner-Progress' => '1'];

    $this->actingAs($admin)->get(route('admin.students.show', $student), $headers)
        ->assertOk()->assertHeader('X-Learner-Progress', '1')->assertDontSeeText($mission->title);

    Sanctum::actingAs($student);
    $this->postJson(route('game.sync'), gameSave($student, [gameSaveMission('G5-ENG-M1', [5])]))->assertOk();

    $this->actingAs($admin, 'web')->get(route('admin.students.show', $student), $headers)
        ->assertOk()->assertHeader('X-Learner-Progress', '1')->assertSeeText($mission->title);

    $this->actingAs($classroom->teacher, 'web')->get(route('teacher.students.show', $student), $headers)
        ->assertOk()->assertHeader('X-Learner-Progress', '1')->assertSeeText($mission->title);
});

it('stores mission progress, rewards and the recalculated points from the save', function () {
    Date::setTestNow('2026-11-24 10:00:00');
    $student = User::factory()->student()->create();
    $student->studentProfile->forceFill(['total_points' => 0, 'last_synced_at' => null])->save();
    $finished = Mission::factory()->create(['game_key' => 'G5-ENG-M1', 'points_reward' => 100]);
    $started = Mission::factory()->create(['game_key' => 'G5-ENG-M2']);
    Reward::factory()->create(['name' => 'Garden Clue Card']);
    Reward::factory()->inactive()->create(['name' => 'Retired Badge']);
    Sanctum::actingAs($student);

    $this->postJson(route('game.sync'), gameSave($student, [
        gameSaveMission('G5-ENG-M1', [5, 4, 3], finalChallengeComplete: true),
        gameSaveMission('G5-ENG-M2', [5]),
        gameSaveMission('G5-SCI-M1', [5, 5]),
    ], ['Garden Clue Card', 'Retired Badge', 'Mystery Medal']))
        ->assertOk()
        ->assertJsonPath('data.total_points', 270)
        ->assertJsonPath('data.rewards.0.name', 'Garden Clue Card')
        ->assertJsonPath('data.last_synced_at', '2026-11-24T10:00:00+08:00')
        ->assertJsonPath('ignored', [
            'missions' => ['G5-SCI-M1'],
            'rewards' => ['Retired Badge', 'Mystery Medal'],
        ]);

    expect(MissionProgress::query()->where('mission_id', $finished->id)->sole())
        ->student_id->toBe($student->id)
        ->status->toBe(ProgressStatus::Completed)
        ->progress_percent->toBe(100)
        ->points_earned->toBe(220)
        ->completed_at->toDateTimeString()->toBe('2026-11-24 10:00:00')
        ->synced_at->toDateTimeString()->toBe('2026-11-24 10:00:00')
        ->and(MissionProgress::query()->where('mission_id', $started->id)->sole())
        ->status->toBe(ProgressStatus::InProgress)
        ->progress_percent->toBe(25)
        ->points_earned->toBe(50)
        ->completed_at->toBeNull()
        ->and($student->studentProfile->refresh())
        ->total_points->toBe(270)
        ->last_synced_at->toDateTimeString()->toBe('2026-11-24 10:00:00');
});

it('counts the same save only once when the game uploads it again', function () {
    $student = User::factory()->student()->create();
    Mission::factory()->create(['game_key' => 'G5-ENG-M1', 'points_reward' => 100]);
    Reward::factory()->create(['name' => 'Garden Clue Card']);
    $save = gameSave($student, [gameSaveMission('G5-ENG-M1', [5, 5, 5], finalChallengeComplete: true)], ['Garden Clue Card']);
    Sanctum::actingAs($student);

    $this->postJson(route('game.sync'), $save)->assertOk();
    $this->postJson(route('game.sync'), $save)->assertOk()->assertJsonPath('data.total_points', 250);

    expect(MissionProgress::query()->count())->toBe(1)
        ->and($student->rewards()->count())->toBe(1);
});

it('never lowers progress already recorded', function () {
    $student = User::factory()->student()->create();
    $mission = Mission::factory()->create(['game_key' => 'G5-ENG-M1']);
    $progress = MissionProgress::factory()->for($mission)->for($student, 'student')->create([
        'status' => ProgressStatus::Completed,
        'progress_percent' => 100,
        'points_earned' => 220,
        'completed_at' => '2026-11-20 09:00:00',
    ]);
    Sanctum::actingAs($student);

    $this->postJson(route('game.sync'), gameSave($student, [gameSaveMission('G5-ENG-M1', [2])]))
        ->assertOk()
        ->assertJsonPath('data.total_points', 220);

    expect($progress->refresh())
        ->status->toBe(ProgressStatus::Completed)
        ->progress_percent->toBe(100)
        ->points_earned->toBe(220)
        ->completed_at->toDateTimeString()->toBe('2026-11-20 09:00:00');
});

it('refuses a save that belongs to another learner', function () {
    $student = User::factory()->student()->create();
    Mission::factory()->create(['game_key' => 'G5-ENG-M1']);
    Sanctum::actingAs($student);

    $this->postJson(route('game.sync'), gameSave(User::factory()->student()->create(), [gameSaveMission('G5-ENG-M1', [5])]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['studentId' => 'This save belongs to another learner. Sign in as that learner to upload it.']);

    expect(MissionProgress::query()->count())->toBe(0);
});

it('rejects a save the game could not have produced', function (array $mission, string $field, string $message) {
    $student = User::factory()->student()->create();
    Sanctum::actingAs($student);

    $this->postJson(route('game.sync'), gameSave($student, [$mission]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field => $message]);

    expect(MissionProgress::query()->count())->toBe(0);
})->with([
    'more correct answers than questions' => [gameSaveMission('G5-ENG-M1', [6]), 'missions.0.checkpoints.0.correctCount', 'The correct answer count field must be between 0 and 5.'],
    'more checkpoints than a mission has' => [gameSaveMission('G5-ENG-M1', [5, 5, 5, 5]), 'missions.0.checkpoints', 'The checkpoints field must not have more than 3 items.'],
    'no mission ID' => [['finalChallengeComplete' => false, 'checkpoints' => []], 'missions.0.missionId', 'The mission ID field is required.'],
]);

/**
 * One completed checkpoint of a save whose answers carry the texts the game shows.
 *
 * @param  list<array{0: string, 1: bool, 2: string}>  $answers  question ID, correct, chosen answer
 * @return array<string, mixed>
 */
function gameSaveCheckpoint(string $checkpointId, array $answers): array
{
    return [
        'checkpointId' => $checkpointId,
        'completed' => true,
        'correctCount' => count(array_filter(array_column($answers, 1))),
        'pointsEarned' => 0,
        'rewardName' => '',
        'responses' => array_map(fn (array $answer): array => [
            'questionId' => $answer[0],
            'selectedIndex' => 1,
            'correct' => $answer[1],
            'questionText' => 'Question '.$answer[0].'?',
            'selectedAnswer' => $answer[2],
            'correctAnswer' => 'Carrot',
        ], $answers),
    ];
}

/**
 * One "Test the Mind" run of a save.
 *
 * @return array<string, mixed>
 */
function gameSaveMindRun(string $runId, int $correctCount, int $wrongCount): array
{
    return ['runId' => $runId, 'correctCount' => $correctCount, 'wrongCount' => $wrongCount, 'playedAt' => '2026-11-24T01:30:00Z'];
}

describe('checkpoint answers', function () {
    it('stores each answer of the completed checkpoints with the texts the game sent', function () {
        $student = User::factory()->student()->create();
        Mission::factory()->create(['game_key' => 'G5-ENG-M1']);
        Sanctum::actingAs($student);

        $this->postJson(route('game.sync'), gameSave($student, [[
            'missionId' => 'G5-ENG-M1',
            'finalChallengeComplete' => false,
            'checkpoints' => [
                gameSaveCheckpoint('CP1', [['CP1-Q1', true, 'Carrot'], ['CP1-Q2', false, 'Candy']]),
                [...gameSaveCheckpoint('CP2', [['CP2-Q1', true, 'Carrot']]), 'completed' => false],
            ],
        ]]))->assertOk();

        expect(CheckpointAnswer::query()->orderBy('position')->get()->map(fn (CheckpointAnswer $answer): array => $answer->only([
            'checkpoint_key', 'question_key', 'position', 'question_text', 'selected_answer', 'correct_answer', 'is_correct',
        ]))->all())->toBe([
            ['checkpoint_key' => 'CP1', 'question_key' => 'CP1-Q1', 'position' => 1, 'question_text' => 'Question CP1-Q1?', 'selected_answer' => 'Carrot', 'correct_answer' => 'Carrot', 'is_correct' => true],
            ['checkpoint_key' => 'CP1', 'question_key' => 'CP1-Q2', 'position' => 2, 'question_text' => 'Question CP1-Q2?', 'selected_answer' => 'Candy', 'correct_answer' => 'Carrot', 'is_correct' => false],
        ]);
    });

    it('replaces a checkpoint\'s answers only with answers that have at least as many correct ones', function () {
        $student = User::factory()->student()->create();
        Mission::factory()->create(['game_key' => 'G5-ENG-M1']);
        Sanctum::actingAs($student);
        $syncCheckpoint = fn (array $answers) => $this->postJson(route('game.sync'), gameSave($student, [[
            'missionId' => 'G5-ENG-M1',
            'finalChallengeComplete' => false,
            'checkpoints' => [gameSaveCheckpoint('CP1', $answers)],
        ]]))->assertOk();

        $syncCheckpoint([['CP1-Q1', true, 'Carrot'], ['CP1-Q2', false, 'Candy']]);
        $syncCheckpoint([['CP1-Q1', false, 'Chips'], ['CP1-Q2', false, 'Soda']]);

        expect(CheckpointAnswer::query()->orderBy('position')->pluck('selected_answer')->all())->toBe(['Carrot', 'Candy']);

        $syncCheckpoint([['CP1-Q1', true, 'Carrot'], ['CP1-Q2', true, 'Carrot']]);

        expect(CheckpointAnswer::query()->orderBy('position')->pluck('selected_answer')->all())->toBe(['Carrot', 'Carrot']);
    });
});

describe('mind challenge runs', function () {
    it('adds the runs\' points to the total and counts a run uploaded again only once', function () {
        Date::setTestNow('2026-11-24 10:00:00');
        $student = User::factory()->student()->create();
        Mission::factory()->create(['game_key' => 'G5-ENG-M1', 'points_reward' => 100]);
        Sanctum::actingAs($student);
        $save = [...gameSave($student, [gameSaveMission('G5-ENG-M1', [5])]), 'mindChallengeRuns' => [
            gameSaveMindRun('run-a', 3, 0),
            gameSaveMindRun('run-b', 1, 2),
        ]];

        $this->postJson(route('game.sync'), $save)
            ->assertOk()
            ->assertJsonPath('data.total_points', 66)
            ->assertJsonPath('stored', ['mind_challenge_runs' => ['run-a', 'run-b']]);
        $this->postJson(route('game.sync'), $save)->assertOk()->assertJsonPath('data.total_points', 66);

        expect(MindChallengeRun::query()->where('run_key', 'run-a')->sole())
            ->student_id->toBe($student->id)
            ->correct_count->toBe(3)
            ->wrong_count->toBe(0)
            ->played_at->toDateTimeString()->toBe('2026-11-24 09:30:00');
    });

    it('updates a run that was still being played, never lowering its counts', function () {
        $student = User::factory()->student()->create();
        Sanctum::actingAs($student);
        $syncRun = fn (int $correct, int $wrong) => $this->postJson(route('game.sync'), [
            ...gameSave($student),
            'mindChallengeRuns' => [gameSaveMindRun('run-a', $correct, $wrong)],
        ])->assertOk();

        $syncRun(1, 0);
        $syncRun(2, 1)->assertJsonPath('data.total_points', 8);
        $syncRun(1, 0)->assertJsonPath('data.total_points', 8);

        expect(MindChallengeRun::query()->sole())->correct_count->toBe(2)->wrong_count->toBe(1);
    });

    it('keeps the learner\'s total at zero when wrong answers outweigh everything else', function () {
        $student = User::factory()->student()->create();
        Sanctum::actingAs($student);

        $this->postJson(route('game.sync'), [...gameSave($student), 'mindChallengeRuns' => [gameSaveMindRun('run-a', 0, 3)]])
            ->assertOk()
            ->assertJsonPath('data.total_points', 0);
    });

    it('rejects runs the game could not have produced', function (array $runs, string $field, string $message) {
        $student = User::factory()->student()->create();
        Sanctum::actingAs($student);

        $this->postJson(route('game.sync'), [...gameSave($student), 'mindChallengeRuns' => $runs])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field => $message]);

        expect(MindChallengeRun::query()->count())->toBe(0);
    })->with([
        'more correct answers than a run has questions' => [[gameSaveMindRun('run-a', 4, 0)], 'mindChallengeRuns.0.correctCount', 'The mind challenge correct answer count field must be between 0 and 3.'],
        'the same run twice' => [[gameSaveMindRun('run-a', 1, 0), gameSaveMindRun('run-a', 2, 0)], 'mindChallengeRuns.0.runId', 'Each mind challenge run can appear only once in the save.'],
    ]);
});

it('requires the save fields', function () {
    Sanctum::actingAs(User::factory()->student()->create());

    $this->postJson(route('game.sync'), [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'studentId' => 'The student ID field is required.',
            'missions' => 'The missions field must be present.',
            'collectedRewards' => 'The collected rewards field must be present.',
        ]);
});
