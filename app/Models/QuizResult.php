<?php

namespace App\Models;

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

    /** Submitted by the student. NULL on results saved before timed attempts. */
    public const COMPLETION_SUBMITTED = 'submitted';

    /** Time ran out; the saved answers were graded. */
    public const COMPLETION_TIMEOUT_AUTO_SUBMIT = 'timeout_auto_submit';

    /** Time ran out; the attempt was recorded as 0%. */
    public const COMPLETION_TIMEOUT_ZERO = 'timeout_zero';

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
