<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\QuizAttemptGrant;
use App\Models\QuizResult;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "Grant 1 extra attempt": a teacher (or Admin / Super Admin) unblocks one
 * student who used up a quiz's attempts.
 *
 * - The student's limit becomes max_attempts + their grants. The quiz's
 *   settings, grading method and other students are unchanged.
 * - Only when the student has no attempts left, the quiz has a limit, and
 *   the Average/Lowest retake-after-pass rule does not close the quiz.
 * - Runs under the same lock as QuizAttempts::startOrResume() and
 *   finalize(): the student's enrollment row first, then their results.
 *   Those read the grants after taking that lock, so a grant and an
 *   attempt can never race.
 * - Each grant writes an Audit Log entry in the same transaction.
 * - A reset (QuizAttemptResets) clears the student's grants on that quiz
 *   (reset_id set): the student starts again from the quiz's own limit,
 *   and grants given after the reset count again.
 */
final class QuizAttemptGrants
{
    public const GRANTED = 'granted';

    public const UNLIMITED = 'unlimited';

    public const ATTEMPTS_LEFT = 'attempts_left';

    public const RETAKE_CLOSED = 'retake_closed';

    public const NOT_ENROLLED = 'not_enrolled';

    /** Extra attempts granted to the student on this quiz. */
    public static function extraFor(Quiz|int $quiz, int $studentId): int
    {
        return QuizAttemptGrant::where('quiz_id', $quiz instanceof Quiz ? $quiz->id : $quiz)
            ->where('student_id', $studentId)
            ->whereNull('reset_id')
            ->count();
    }

    /**
     * Extra attempts per quiz id (quizzes without a grant are left out).
     *
     * @param  iterable<int>  $quizIds
     * @return array<int, int>
     */
    public static function extraForQuizzes(iterable $quizIds, int $studentId): array
    {
        $ids = collect($quizIds)->map(fn ($id) => (int) $id)->filter()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return QuizAttemptGrant::where('student_id', $studentId)
            ->whereNull('reset_id')
            ->whereIn('quiz_id', $ids)
            ->selectRaw('quiz_id, COUNT(*) as total')
            ->groupBy('quiz_id')
            ->pluck('total', 'quiz_id')
            ->mapWithKeys(fn ($total, $quizId) => [(int) $quizId => (int) $total])
            ->all();
    }

    /** The student's attempt limit on this quiz, or null when unlimited. */
    public static function limitFor(Quiz $quiz, int $studentId): ?int
    {
        $limit = $quiz->attemptLimit();

        return $limit === null ? null : $limit + self::extraFor($quiz, $studentId);
    }

    /**
     * Why an extra attempt cannot be granted now, or null when it can.
     * $grade must already include the student's grants.
     */
    public static function blocker(Quiz $quiz, ?QuizGrade $grade): ?string
    {
        if ($quiz->attemptLimit() === null) {
            return self::UNLIMITED;
        }

        if ($grade === null || $grade->hasAttemptsLeft()) {
            return self::ATTEMPTS_LEFT;
        }

        if ($grade->retakeClosedAfterPass()) {
            return self::RETAKE_CLOSED;
        }

        return null;
    }

    public static function canGrant(Quiz $quiz, ?QuizGrade $grade): bool
    {
        return self::blocker($quiz, $grade) === null;
    }

    /**
     * Grants one extra attempt. The caller has already checked that $actor
     * may manage the quiz's course.
     *
     * @return self::GRANTED|self::UNLIMITED|self::ATTEMPTS_LEFT|self::RETAKE_CLOSED|self::NOT_ENROLLED
     */
    public static function grant(Quiz $quiz, User $student, User $actor, ?string $reason): string
    {
        $reason = filled($reason) ? mb_substr(trim((string) $reason), 0, 500) : null;

        return DB::transaction(function () use ($quiz, $student, $actor, $reason): string {
            // Same lock order as QuizAttempts: enrollment, then results.
            $enrollment = Enrollment::where('student_id', $student->id)
                ->where('course_id', $quiz->course_id)
                ->lockForUpdate()
                ->first();

            if (! $enrollment) {
                return self::NOT_ENROLLED;
            }

            $settings = Quiz::whereKey($quiz->id)->firstOrFail();
            $results = QuizResult::where('student_id', $student->id)
                ->where('quiz_id', $quiz->id)
                ->lockForUpdate()
                ->get()
                ->reject(fn (QuizResult $result) => $result->isReset());

            $extra = self::extraFor($settings, $student->id);
            $grade = QuizGrading::fromAttempts($settings, $results, $extra);

            if ($blocker = self::blocker($settings, $grade)) {
                return $blocker;
            }

            $limit = (int) $settings->attemptLimit();

            QuizAttemptGrant::create([
                'quiz_id' => $settings->id,
                'student_id' => $student->id,
                'granted_by' => $actor->id,
                'reason' => $reason,
            ]);

            AuditLog::recordQuizExtraAttempt($settings, $student, $limit + $extra, $limit + $extra + 1, $reason);

            return self::GRANTED;
        }, 3);
    }
}
