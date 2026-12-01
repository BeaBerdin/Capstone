<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One "Reset attempts" action (App\Support\QuizAttemptResets): one student,
 * or every student who had not passed. The attempts it reset keep their row
 * in quiz_results with reset_id pointing here.
 */
class QuizAttemptReset extends Model
{
    public const SCOPE_STUDENT = 'student';

    public const SCOPE_ALL = 'all';

    protected $fillable = [
        'quiz_id',
        'student_id',
        'scope',
        'reset_by',
        'reason',
        'students_reset',
        'attempts_reset',
    ];

    /**
     * @return BelongsTo<Quiz, $this>
     */
    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resetBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reset_by');
    }

    /**
     * @return HasMany<QuizResult, $this>
     */
    public function results(): HasMany
    {
        return $this->hasMany(QuizResult::class, 'reset_id');
    }
}
