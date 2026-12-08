<?php

namespace App\Http\Controllers\Game;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Game\ClassroomLeaderboard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class LeaderboardController extends Controller
{
    /**
     * Rank the signed-in learner against their classmates by total points: the top of the board in "data", and the
     * learner's own entry in "meta.me" so the game can show it even when the learner is below the top.
     */
    #[Authorize(Permission::ViewLeaderboard)]
    public function __invoke(Request $request, ClassroomLeaderboard $leaderboard): JsonResponse
    {
        /** @var User $student */
        $student = $request->user();
        $board = $leaderboard->for($student);

        return response()->json([
            'data' => array_map($this->entry(...), $board['entries']),
            'meta' => [
                'me' => $this->entry($board['me']),
                'total' => $board['total'],
            ],
        ]);
    }

    /**
     * Shape one leaderboard row for the game.
     *
     * @param  array{rank: int, student: User, grade: ?int, points: int, level: int, is_current_user: bool}  $entry
     * @return array<string, mixed>
     */
    private function entry(array $entry): array
    {
        return [
            'rank' => $entry['rank'],
            'id' => $entry['student']->id,
            'name' => $entry['student']->name,
            'grade' => $entry['grade'],
            'points' => $entry['points'],
            'level' => $entry['level'],
            'is_current_user' => $entry['is_current_user'],
        ];
    }
}
