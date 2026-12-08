<?php

namespace App\Http\Requests\Game;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the save file the Unity game uploads (its StudentSave class, serialized with JsonUtility).
 *
 * Field names stay in the game's camelCase so the game can send its save file unchanged. Only the fields the
 * server stores are validated; the rest (totalPoints, quizHistory, writtenResponses, …) are accepted and ignored.
 * studentId must be the signed-in learner's ID, so a save left on a shared device by another learner is refused.
 */
class SyncProgressRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $checkpointsPerMission = (int) config('nutrimind.game.checkpoints_per_mission');
        $questionsPerCheckpoint = (int) config('nutrimind.game.questions_per_checkpoint');
        $questionsPerRun = (int) config('nutrimind.game.mind_challenge.questions_per_run');

        return [
            'studentId' => ['required', 'string', Rule::in([(string) $this->user()->getKey()])],
            'missions' => ['present', 'array', 'max:200'],
            'missions.*' => ['array'],
            'missions.*.missionId' => ['required', 'string', 'max:40', 'distinct'],
            'missions.*.finalChallengeComplete' => ['required', 'boolean'],
            'missions.*.checkpoints' => ['present', 'array', 'max:'.$checkpointsPerMission],
            'missions.*.checkpoints.*.checkpointId' => ['required', 'string', 'max:60'],
            'missions.*.checkpoints.*.completed' => ['required', 'boolean'],
            'missions.*.checkpoints.*.correctCount' => ['required', 'integer', 'between:0,'.$questionsPerCheckpoint],
            'missions.*.checkpoints.*.responses' => ['sometimes', 'array', 'max:'.$questionsPerCheckpoint],
            'missions.*.checkpoints.*.responses.*' => ['array'],
            'missions.*.checkpoints.*.responses.*.questionId' => ['required', 'string', 'max:80'],
            'missions.*.checkpoints.*.responses.*.correct' => ['required', 'boolean'],
            'missions.*.checkpoints.*.responses.*.questionText' => ['nullable', 'string', 'max:1000'],
            'missions.*.checkpoints.*.responses.*.selectedAnswer' => ['nullable', 'string', 'max:500'],
            'missions.*.checkpoints.*.responses.*.correctAnswer' => ['nullable', 'string', 'max:500'],
            'collectedRewards' => ['present', 'array', 'max:500'],
            'collectedRewards.*' => ['string', 'max:255'],
            'mindChallengeRuns' => ['sometimes', 'array', 'max:'.(int) config('nutrimind.game.mind_challenge.max_runs_per_sync')],
            'mindChallengeRuns.*' => ['array'],
            'mindChallengeRuns.*.runId' => ['required', 'string', 'max:40', 'distinct'],
            'mindChallengeRuns.*.correctCount' => ['required', 'integer', 'between:0,'.$questionsPerRun],
            'mindChallengeRuns.*.wrongCount' => ['required', 'integer', 'between:0,'.$questionsPerRun],
            'mindChallengeRuns.*.playedAt' => ['nullable', 'date'],
        ];
    }

    /**
     * Get the field names used in validation messages.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'studentId' => 'student ID',
            'missions.*.missionId' => 'mission ID',
            'missions.*.checkpoints' => 'checkpoints',
            'missions.*.checkpoints.*.correctCount' => 'correct answer count',
            'missions.*.checkpoints.*.responses' => 'checkpoint answers',
            'missions.*.checkpoints.*.responses.*.questionId' => 'question ID',
            'mindChallengeRuns' => 'mind challenge runs',
            'mindChallengeRuns.*.runId' => 'mind challenge run ID',
            'mindChallengeRuns.*.correctCount' => 'mind challenge correct answer count',
            'mindChallengeRuns.*.wrongCount' => 'mind challenge wrong answer count',
        ];
    }

    /**
     * Get the custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'studentId.in' => 'This save belongs to another learner. Sign in as that learner to upload it.',
            'missions.*.missionId.distinct' => 'Each mission can appear only once in the save.',
            'mindChallengeRuns.*.runId.distinct' => 'Each mind challenge run can appear only once in the save.',
        ];
    }
}
