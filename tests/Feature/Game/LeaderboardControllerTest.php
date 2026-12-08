<?php

use App\Enums\GradeLevel;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\Classroom;
use App\Models\User;
use App\Services\RolePermissions;
use Database\Factories\UserFactory;
use Laravel\Sanctum\Sanctum;

/**
 * Create a grade-6 learner with the given name and total points, enrolled in the classrooms.
 */
function leaderboardLearner(string $name, int $points, Classroom ...$classrooms): User
{
    return leaderboardLearnerFactory($name, $points, ...$classrooms)->create();
}

/**
 * Build the factory of a grade-6 learner with the given name and total points, enrolled in the classrooms.
 */
function leaderboardLearnerFactory(string $name, int $points, Classroom ...$classrooms): UserFactory
{
    return User::factory()
        ->student(GradeLevel::Six)
        ->enrolledIn(...$classrooms)
        ->afterCreating(fn (User $student) => $student->studentProfile->forceFill(['total_points' => $points])->save())
        ->state(['name' => $name]);
}

/**
 * The JSON of one leaderboard row for a grade-6 learner.
 *
 * @return array<string, mixed>
 */
function leaderboardRow(int $rank, User $student, int $points, int $level, bool $isCurrentUser = false): array
{
    return [
        'rank' => $rank,
        'id' => $student->id,
        'name' => $student->name,
        'grade' => 6,
        'points' => $points,
        'level' => $level,
        'is_current_user' => $isCurrentUser,
    ];
}

it('returns 401 without a token', function () {
    $this->getJson(route('game.leaderboard'))
        ->assertUnauthorized()
        ->assertJson(['message' => 'Unauthenticated.']);
});

it('returns 403 for a token of a staff account', function () {
    Sanctum::actingAs(User::factory()->teacher()->create());

    $this->getJson(route('game.leaderboard'))->assertForbidden();
});

it('returns 403 with the permission message when the administrator revoked the leaderboard for learners', function () {
    $student = leaderboardLearner('Juan Dela Cruz', 100, Classroom::factory()->create());
    app(RolePermissions::class)->revoke(UserRole::Student, Permission::ViewLeaderboard);
    Sanctum::actingAs($student);

    $this->getJson(route('game.leaderboard'))
        ->assertForbidden()
        ->assertJson(['message' => 'You do not have permission to view the leaderboard.']);
});

it('ranks the learner against the active classmates of all their open classrooms by points', function () {
    $science = Classroom::factory()->create();
    $health = Classroom::factory()->create();
    $archived = Classroom::factory()->archived()->create();
    $student = leaderboardLearner('Juan Dela Cruz', 1200, $science, $health, $archived);
    $scienceClassmate = leaderboardLearner('Maya Santos', 1600, $science);
    $healthClassmate = leaderboardLearner('Liam Reyes', 300, $health);
    leaderboardLearner('Archived Classmate', 2000, $archived);
    leaderboardLearner('Other Class Learner', 2500, Classroom::factory()->create());
    leaderboardLearnerFactory('Deactivated Classmate', 1800, $science)->inactive()->create();
    Sanctum::actingAs($student);

    $this->getJson(route('game.leaderboard'))
        ->assertOk()
        ->assertExactJson([
            'data' => [
                leaderboardRow(1, $scienceClassmate, 1600, 4),
                leaderboardRow(2, $student, 1200, 3, isCurrentUser: true),
                leaderboardRow(3, $healthClassmate, 300, 1),
            ],
            'meta' => [
                'me' => leaderboardRow(2, $student, 1200, 3, isCurrentUser: true),
                'total' => 3,
            ],
        ]);
});

it('gives tied learners the same rank, lists them by name and skips the next rank', function () {
    $classroom = Classroom::factory()->create();
    $student = leaderboardLearner('Noah Mendoza', 500, $classroom);
    $tiedClassmate = leaderboardLearner('Ava Villanueva', 500, $classroom);
    $lastClassmate = leaderboardLearner('Ethan Garcia', 0, $classroom);
    Sanctum::actingAs($student);

    $this->getJson(route('game.leaderboard'))
        ->assertOk()
        ->assertJsonPath('data', [
            leaderboardRow(1, $tiedClassmate, 500, 2),
            leaderboardRow(1, $student, 500, 2, isCurrentUser: true),
            leaderboardRow(3, $lastClassmate, 0, 1),
        ]);
});

it('shows only the learner when they are in no open classroom', function () {
    leaderboardLearner('Other Class Learner', 900, Classroom::factory()->create());
    $student = leaderboardLearner('Juan Dela Cruz', 50, Classroom::factory()->archived()->create());
    Sanctum::actingAs($student);

    $this->getJson(route('game.leaderboard'))
        ->assertOk()
        ->assertExactJson([
            'data' => [leaderboardRow(1, $student, 50, 1, isCurrentUser: true)],
            'meta' => ['me' => leaderboardRow(1, $student, 50, 1, isCurrentUser: true), 'total' => 1],
        ]);
});

it('lists the top 50 and still returns the learner\'s own entry when they rank below them', function () {
    $classroom = Classroom::factory()->create();
    leaderboardLearnerFactory('Top Learner', 1000, $classroom)->count(50)->create();
    $student = leaderboardLearner('Juan Dela Cruz', 10, $classroom);
    Sanctum::actingAs($student);

    $response = $this->getJson(route('game.leaderboard'))
        ->assertOk()
        ->assertJsonCount(50, 'data')
        ->assertJsonPath('meta', [
            'me' => leaderboardRow(51, $student, 10, 1, isCurrentUser: true),
            'total' => 51,
        ]);

    expect($response->json('data.*.id'))->not->toContain($student->id);
});
