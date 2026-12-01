<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One extra attempt granted to one student on one quiz
 * (App\Support\QuizAttemptGrants).
 *
 * @property int $id
 * @property int $quiz_id
 * @property int $student_id
 * @property int|null $granted_by
 * @property string|null $reason
 * @property Carbon $created_at
 */
class QuizAttemptGrant extends Model
{
    protected $fillable = [
        'quiz_id',
        'student_id',
        'granted_by',
        'reason',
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
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }
}
