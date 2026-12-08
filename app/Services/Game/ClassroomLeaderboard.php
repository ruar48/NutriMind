<?php

namespace App\Services\Game;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\LevelCalculator;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Ranks a learner against their classmates by total game points, for the in-game leaderboard.
 *
 * Classmates are the active learners who share at least one non-archived classroom with the learner; the learner
 * is always on the board, even without a classroom. Ties share a rank (1, 1, 3) and are listed by name, like the
 * teacher analytics leaderboard. Levels follow the current level settings.
 */
#[Scoped]
class ClassroomLeaderboard
{
    /**
     * The most entries the board lists; the learner's own entry is returned separately as well.
     */
    public const LIMIT = 50;

    public function __construct(private LevelCalculator $levels) {}

    /**
     * Rank the learner's classmates and find the learner's own entry.
     *
     * @return array{entries: list<array{rank: int, student: User, grade: ?int, points: int, level: int, is_current_user: bool}>, me: array{rank: int, student: User, grade: ?int, points: int, level: int, is_current_user: bool}, total: int}
     */
    public function for(User $student, int $limit = self::LIMIT): array
    {
        $ranked = $this->rank($this->classmates($student), $student);

        return [
            'entries' => $ranked->take($limit)->values()->all(),
            'me' => $ranked->firstWhere('is_current_user', true),
            'total' => $ranked->count(),
        ];
    }

    /**
     * Get the learner and the active learners who share a non-archived classroom with them, with their profiles.
     *
     * @return Collection<int, User>
     */
    private function classmates(User $student): Collection
    {
        $classroomIds = $student->enrolledClassrooms()
            ->whereNull('classrooms.archived_at')
            ->pluck('classrooms.id');

        return User::query()
            ->ofRole(UserRole::Student)
            ->where(fn (Builder $learners) => $learners
                ->whereKey($student->getKey())
                ->orWhere(fn (Builder $classmates) => $classmates
                    ->active()
                    ->whereHas('enrolledClassrooms', fn (Builder $classrooms) => $classrooms->whereKey($classroomIds->all()))))
            ->with('studentProfile')
            ->get();
    }

    /**
     * Sort the learners by points (then name) and number them, ties sharing a rank.
     *
     * @param  Collection<int, User>  $learners
     * @return Collection<int, array{rank: int, student: User, grade: ?int, points: int, level: int, is_current_user: bool}>
     */
    private function rank(Collection $learners, User $student): Collection
    {
        $rows = $learners
            ->map(fn (User $learner): array => [
                'student' => $learner,
                'points' => (int) ($learner->studentProfile?->total_points ?? 0),
            ])
            ->sort(fn (array $first, array $second): int => [$second['points'], Str::lower($first['student']->name), $first['student']->id]
                <=> [$first['points'], Str::lower($second['student']->name), $second['student']->id])
            ->values();

        $previousPoints = null;
        $rank = 0;

        return $rows->map(function (array $row, int $position) use (&$previousPoints, &$rank, $student): array {
            if ($row['points'] !== $previousPoints) {
                $rank = $position + 1;
                $previousPoints = $row['points'];
            }

            return [
                'rank' => $rank,
                'student' => $row['student'],
                'grade' => $row['student']->studentProfile?->grade_level?->value,
                'points' => $row['points'],
                'level' => $this->levels->levelFor($row['points']),
                'is_current_user' => $row['student']->is($student),
            ];
        });
    }
}
