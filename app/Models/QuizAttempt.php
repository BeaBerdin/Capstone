<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One started TIMED quiz attempt (untimed quizzes do not use this table).
 * It reserves an attempt slot from the moment it starts and is finalized
 * exactly once into a quiz_results row: submitted by the student or timed
 * out (App\Support\QuizAttempts).
 *
 * @property int $id
 * @property int $quiz_id
 * @property int $student_id
 * @property string $attempt_token
 * @property string|null $open_key
 * @property string $status
 * @property Carbon $started_at
 * @property Carbon $expires_at
 * @property int $time_limit_minutes
 * @property string $timeout_behavior
 * @property array<string, string>|null $answers
 * @property Carbon|null $answers_saved_at
 * @property Carbon|null $finalized_at
 * @property int|null $quiz_result_id
 */
class QuizAttempt extends Model
{
    public const IN_PROGRESS = 'in_progress';

    public const SUBMITTED = 'submitted';

    public const TIMED_OUT = 'timed_out';

    protected $fillable = [
        'quiz_id',
        'student_id',
        'attempt_token',
        'open_key',
        'status',
        'started_at',
        'expires_at',
        'time_limit_minutes',
        'timeout_behavior',
        'answers',
        'answers_saved_at',
        'finalized_at',
        'quiz_result_id',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
            'answers' => 'array',
            'answers_saved_at' => 'datetime',
            'finalized_at' => 'datetime',
            'time_limit_minutes' => 'integer',
        ];
    }

    public static function openKey(int $studentId, int $quizId): string
    {
        return $studentId.':'.$quizId;
    }

    public function isInProgress(): bool
    {
        return $this->status === self::IN_PROGRESS;
    }

    /** Seconds left on the countdown (0 once the deadline has passed). */
    public function secondsRemaining(): int
    {
        return max(0, $this->expires_at->getTimestamp() - now()->getTimestamp());
    }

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
     * @return BelongsTo<QuizResult, $this>
     */
    public function result(): BelongsTo
    {
        return $this->belongsTo(QuizResult::class, 'quiz_result_id');
    }
}
