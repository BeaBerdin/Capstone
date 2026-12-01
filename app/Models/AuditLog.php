<?php

namespace App\Models;

use App\Support\QuizSettingsAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One sensitive Super Admin action. Entries are written once and can never
 * be edited or deleted through the application; no route changes them.
 * Never pass passwords, tokens or file contents to record().
 *
 * @property int $id
 * @property int|null $actor_id
 * @property int|null $target_user_id
 * @property int|null $quiz_id
 * @property string $action
 * @property string|null $old_value
 * @property string|null $new_value
 * @property string|null $reason
 * @property string|null $ip_address
 * @property Carbon $created_at
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    public const ROLE_CHANGED = 'user.role_changed';

    public const PROMOTED_SUPER_ADMIN = 'user.promoted_super_admin';

    public const EMAIL_VERIFIED = 'user.email_verified';

    public const ACTIVATED = 'user.activated';

    public const DEACTIVATED = 'user.deactivated';

    public const DETAILS_UPDATED = 'user.details_updated';

    public const APPLICATION_APPROVED = 'application.approved';

    public const APPLICATION_REJECTED = 'application.rejected';

    public const DEPARTMENT_REMOVED = 'user.department_removed';

    // Published quiz settings (one entry per changed setting).
    public const QUIZ_GRADING_METHOD_CHANGED = 'quiz.grading_method_changed';

    public const QUIZ_MAX_ATTEMPTS_CHANGED = 'quiz.max_attempts_changed';

    public const QUIZ_QUESTIONS_PER_PAGE_CHANGED = 'quiz.questions_per_page_changed';

    public const QUIZ_PASSING_SCORE_CHANGED = 'quiz.passing_score_changed';

    public const QUIZ_TIME_LIMIT_CHANGED = 'quiz.time_limit_changed';

    public const QUIZ_TIMEOUT_BEHAVIOR_CHANGED = 'quiz.timeout_behavior_changed';

    // One student's attempt limit raised by one (Grant extra attempt).
    public const QUIZ_EXTRA_ATTEMPT_GRANTED = 'quiz.extra_attempt_granted';

    // Quiz attempts reset for one student (target_user_id) or all students who
    // had not passed (target_user_id NULL). old_value: attempts reset;
    // new_value: students reset.
    public const QUIZ_ATTEMPTS_RESET = 'quiz.attempts_reset';

    /** Labels for the Audit Log page and its filter. */
    public const ACTIONS = [
        self::ROLE_CHANGED => 'Role changed',
        self::PROMOTED_SUPER_ADMIN => 'Promoted to Super Admin',
        self::EMAIL_VERIFIED => 'Email marked verified',
        self::ACTIVATED => 'Account activated',
        self::DEACTIVATED => 'Account deactivated',
        self::DETAILS_UPDATED => 'Name / email edited',
        self::APPLICATION_APPROVED => 'Application approved',
        self::APPLICATION_REJECTED => 'Application rejected',
        self::DEPARTMENT_REMOVED => 'Removed from department',
        self::QUIZ_GRADING_METHOD_CHANGED => 'Quiz grading method changed',
        self::QUIZ_MAX_ATTEMPTS_CHANGED => 'Quiz maximum attempts changed',
        self::QUIZ_QUESTIONS_PER_PAGE_CHANGED => 'Quiz questions per page changed',
        self::QUIZ_PASSING_SCORE_CHANGED => 'Quiz passing score changed',
        self::QUIZ_TIME_LIMIT_CHANGED => 'Quiz time limit changed',
        self::QUIZ_TIMEOUT_BEHAVIOR_CHANGED => 'Quiz timeout behavior changed',
        self::QUIZ_EXTRA_ATTEMPT_GRANTED => 'Extra quiz attempt granted',
        self::QUIZ_ATTEMPTS_RESET => 'Quiz attempts reset',
    ];

    protected $fillable = [
        'actor_id',
        'target_user_id',
        'quiz_id',
        'action',
        'old_value',
        'new_value',
        'reason',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit log entries cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Audit log entries cannot be deleted.'));
    }

    /**
     * Write one entry for the signed-in user's action.
     */
    public static function record(
        string $action,
        ?User $target,
        ?string $old = null,
        ?string $new = null,
        ?string $reason = null,
    ): self {
        return self::create([
            'actor_id' => auth()->id(),
            'target_user_id' => $target?->id,
            'action' => $action,
            'old_value' => $old,
            'new_value' => $new,
            'reason' => filled($reason) ? mb_substr(trim($reason), 0, 2000) : null,
            'ip_address' => request()?->ip(),
        ]);
    }

    /**
     * Write one entry for a setting the signed-in user changed on a
     * published quiz (see App\Support\QuizSettingsAudit).
     */
    public static function recordQuizSetting(string $action, Quiz $quiz, ?string $old, ?string $new): self
    {
        return self::create([
            'actor_id' => auth()->id(),
            'target_user_id' => null,
            'quiz_id' => $quiz->id,
            'action' => $action,
            'old_value' => $old,
            'new_value' => $new,
            'reason' => null,
            'ip_address' => request()?->ip(),
        ]);
    }

    /**
     * Write one entry for an extra attempt the signed-in user granted to a
     * student: the student's attempt limit $old -> $new on $quiz.
     */
    public static function recordQuizExtraAttempt(Quiz $quiz, User $student, int $old, int $new, ?string $reason): self
    {
        return self::create([
            'actor_id' => auth()->id(),
            'target_user_id' => $student->id,
            'quiz_id' => $quiz->id,
            'action' => self::QUIZ_EXTRA_ATTEMPT_GRANTED,
            'old_value' => (string) $old,
            'new_value' => (string) $new,
            'reason' => filled($reason) ? mb_substr(trim($reason), 0, 2000) : null,
            'ip_address' => request()?->ip(),
        ]);
    }

    public static function recordQuizAttemptsReset(QuizAttemptReset $reset, User $actor): self
    {
        return self::create([
            'actor_id' => $actor->id,
            'target_user_id' => $reset->student_id,
            'quiz_id' => $reset->quiz_id,
            'action' => self::QUIZ_ATTEMPTS_RESET,
            'old_value' => (string) $reset->attempts_reset,
            'new_value' => (string) $reset->students_reset,
            'reason' => $reset->reason,
            'ip_address' => request()?->ip(),
        ]);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function target(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    /**
     * @return BelongsTo<Quiz, $this>
     */
    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class, 'quiz_id');
    }

    public function actionLabel(): string
    {
        return self::ACTIONS[$this->action] ?? $this->action;
    }

    /** The old or new value as shown on the Audit Log page. */
    public function valueLabel(?string $value): ?string
    {
        if ($value === null || ! str_starts_with($this->action, 'quiz.')) {
            return $value;
        }

        return QuizSettingsAudit::label($this->action, $value);
    }
}
