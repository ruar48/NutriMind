<?php

namespace App\Models;

use Database\Factories\CheckpointAnswerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A learner's answer to one question of a mission checkpoint in the Unity game, uploaded by the progress sync.
 */
#[Fillable(['checkpoint_key', 'question_key', 'position', 'question_text', 'selected_answer', 'correct_answer', 'is_correct'])]
class CheckpointAnswer extends Model
{
    /** @use HasFactory<CheckpointAnswerFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_correct' => 'boolean',
        ];
    }

    /**
     * Get the mission progress record the answer belongs to.
     *
     * @return BelongsTo<MissionProgress, $this>
     */
    public function missionProgress(): BelongsTo
    {
        return $this->belongsTo(MissionProgress::class);
    }
}
