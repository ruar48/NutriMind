<?php

namespace App\Models;

use Database\Factories\MindChallengeRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One "Test the Mind" challenge a learner played in the Unity game, uploaded by the progress sync.
 */
#[Fillable(['run_key', 'correct_count', 'wrong_count', 'played_at'])]
class MindChallengeRun extends Model
{
    /** @use HasFactory<MindChallengeRunFactory> */
    use HasFactory;

    /**
     * The model's default values for attributes, mirroring the database defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'correct_count' => 0,
        'wrong_count' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'correct_count' => 'integer',
            'wrong_count' => 'integer',
            'played_at' => 'datetime',
        ];
    }

    /**
     * Get the learner who played the challenge.
     *
     * @return BelongsTo<User, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }
}
