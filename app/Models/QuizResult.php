<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuizResult extends Model
{
    protected $fillable = [
        'student_id',
        'quiz_id',
        'score',
        'total_items',
        'percentage',
        'remarks',
        'attempt_number',
        'attempt_token',
        'completion_type',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'reset_id' => 'integer',
        ];
    }

    /** Submitted by the student. NULL on results saved before timed attempts. */
    public const COMPLETION_SUBMITTED = 'submitted';

    /** Time ran out; the saved answers were graded. */
    public const COMPLETION_TIMEOUT_AUTO_SUBMIT = 'timeout_auto_submit';

    /** Time ran out; the attempt was recorded as 0%. */
    public const COMPLETION_TIMEOUT_ZERO = 'timeout_zero';

    /** An open timed attempt finalized (saved answers graded) because a teacher reset the attempts. */
    public const COMPLETION_RESET_FINALIZED = 'reset_finalized';

    /**
     * True when a teacher reset this attempt (QuizAttemptResets): it stays in
     * the history and reports, but no longer counts toward the attempt limit
     * or the grade.
     */
    public function isReset(): bool
    {
        return $this->getAttribute('reset_id') !== null;
    }

    /**
     * Attempts that count (not reset).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCounted(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('reset_id'));
    }

    /**
     * @return BelongsTo<QuizAttemptReset, $this>
     */
    public function attemptReset(): BelongsTo
    {
        return $this->belongsTo(QuizAttemptReset::class, 'reset_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /**
     * @return BelongsTo<Quiz, $this>
     */
    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class);
    }
}
