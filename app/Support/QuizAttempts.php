<?php

namespace App\Support;

use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizResult;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Quiz attempts: start, autosave, finalize, time out
|--------------------------------------------------------------------------
|
| finalize() is the only place a quiz result is created. An attempt counts
| when it is finalized; opening or refreshing a quiz never counts.
|
| UNTIMED quizzes (unchanged flow): the quiz page carries a random token;
| finalize() checks the attempt limit and the retake policy under the locks
| and records the submission once per token.
|
| TIMED quizzes: opening the quiz starts (or resumes) a quiz_attempts row.
| Starting reserves an attempt slot (checked under the locks), the deadline
| is fixed in the database, refreshes and other tabs get the same attempt,
| and clearing cookies changes nothing. The attempt is finalized exactly
| once, by whichever comes first:
|   - the student's submission (on time, or by the countdown at 0:00);
|   - a submission after the deadline + grace, which is treated as a
|     timeout: the saved answers (auto_submit) or 0% (zero);
|   - finalizeExpired(), run on the student's next quiz / course page load
|     and by the scheduled quiz-attempts:finalize-expired command.
|
| Concurrency: every finalization locks the student's enrollment row, then
| the attempt row, then their results for the quiz (always in that order),
| and only an in-progress attempt can be finalized. The unique
| quiz_attempts.open_key (one open attempt per student and quiz), the unique
| quiz_attempts.quiz_result_id and the unique (attempt_token, student_id,
| quiz_id) index on quiz_results back this up in the database.
|
| Reset attempts (QuizAttemptResets, quiz_results.reset_id) are locked like
| every result but never count toward the limit, the grade or the attempt
| number; a reset takes the same locks in the same order.
*/
final class QuizAttempts
{
    /** Network delay allowed after the deadline (unchanged: 30 seconds). */
    public const GRACE_SECONDS = 30;

    /** Answer letters a question can have. */
    private const LETTERS = ['A', 'B', 'C', 'D'];

    /**
     * Grades answers keyed by question id. Unanswered questions score zero.
     *
     * @param  array<int|string, mixed>  $answers
     * @return array{score: int, total_items: int, percentage: float, remarks: string}
     */
    public static function score(Quiz $quiz, array $answers): array
    {
        $quiz->loadMissing('questions');

        $score = 0;
        foreach ($quiz->questions as $question) {
            $answer = $answers[$question->id] ?? $answers[(string) $question->id] ?? null;

            if ($answer === $question->correct_answer) {
                $score++;
            }
        }

        $total = $quiz->questions->count();
        $percentage = $total > 0 ? round(($score / $total) * 100, 2) : 0.0;

        return [
            'score' => $score,
            'total_items' => $total,
            'percentage' => (float) $percentage,
            'remarks' => $percentage >= $quiz->passing_score ? 'passed' : 'failed',
        ];
    }

    /**
     * @return array{score: int, total_items: int, percentage: float, remarks: string}
     */
    public static function zero(Quiz $quiz): array
    {
        $quiz->loadMissing('questions');

        return ['score' => 0, 'total_items' => $quiz->questions->count(), 'percentage' => 0.0, 'remarks' => 'failed'];
    }

    /** The student's open (in-progress) attempt on this quiz, if any. */
    public static function openAttempt(Quiz $quiz, int $studentId): ?QuizAttempt
    {
        return QuizAttempt::where('student_id', $studentId)
            ->where('quiz_id', $quiz->id)
            ->where('status', QuizAttempt::IN_PROGRESS)
            ->first();
    }

    /** True once the deadline and the grace period have both passed. */
    public static function isPastGrace(QuizAttempt $attempt): bool
    {
        return now()->getTimestamp() > $attempt->expires_at->getTimestamp() + self::GRACE_SECONDS;
    }

    /**
     * Opening a timed quiz: resumes the open attempt or starts a new one.
     *
     * @return array{0: 'open'|'limit_reached'|'retake_closed'|'untimed', 1: ?QuizAttempt}
     */
    public static function startOrResume(Quiz $quiz, int $studentId): array
    {
        try {
            return DB::transaction(function () use ($quiz, $studentId): array {
                self::lockEnrollment($quiz, $studentId);

                $open = QuizAttempt::where('student_id', $studentId)
                    ->where('quiz_id', $quiz->id)
                    ->where('status', QuizAttempt::IN_PROGRESS)
                    ->lockForUpdate()
                    ->first();

                if ($open) {
                    return ['open', $open];
                }

                $results = self::counted(self::lockResults($quiz, $studentId));
                $settings = self::currentSettings($quiz);

                // Reserve a slot: no new attempt once the limit (plus any
                // extra attempts granted to this student) is used up.
                $limit = self::limitAfterLocks($settings, $studentId);
                if ($limit !== null && $results->count() >= $limit) {
                    return ['limit_reached', null];
                }

                if (QuizGrading::fromAttempts($settings, $results)?->retakeClosedAfterPass()) {
                    return ['retake_closed', null];
                }

                $minutes = $settings->timeLimitMinutes();
                if ($minutes === null) {
                    return ['untimed', null];
                }

                $now = now();

                return ['open', QuizAttempt::create([
                    'quiz_id' => $quiz->id,
                    'student_id' => $studentId,
                    'attempt_token' => Str::random(40),
                    'open_key' => QuizAttempt::openKey($studentId, $quiz->id),
                    'status' => QuizAttempt::IN_PROGRESS,
                    'started_at' => $now,
                    'expires_at' => $now->copy()->addMinutes($minutes),
                    'time_limit_minutes' => $minutes,
                    'timeout_behavior' => $settings->timeoutBehavior(),
                ])];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Another tab started it at the same moment: use that one.
            $open = self::openAttempt($quiz, $studentId);

            return $open ? ['open', $open] : ['limit_reached', null];
        }
    }

    /**
     * Saves the student's current answers on their open attempt.
     *
     * @param  array<int|string, mixed>  $answers  question id => letter
     * @return 'saved'|'not_found'|'closed'
     */
    public static function autosave(Quiz $quiz, int $studentId, string $token, array $answers): string
    {
        $quiz->loadMissing('questions');
        $questionIds = $quiz->questions->pluck('id')->map(fn ($id) => (string) $id)->all();

        $clean = [];
        foreach ($answers as $questionId => $letter) {
            if (in_array((string) $questionId, $questionIds, true) && in_array($letter, self::LETTERS, true)) {
                $clean[(string) $questionId] = $letter;
            }
        }

        return DB::transaction(function () use ($quiz, $studentId, $token, $clean): string {
            $attempt = QuizAttempt::where('attempt_token', $token)
                ->where('student_id', $studentId)
                ->where('quiz_id', $quiz->id)
                ->lockForUpdate()
                ->first();

            if (! $attempt) {
                return 'not_found';
            }

            // Answers chosen after the deadline (+ network grace) never count.
            if (! $attempt->isInProgress() || self::isPastGrace($attempt)) {
                return 'closed';
            }

            $attempt->update(['answers' => $clean, 'answers_saved_at' => now()]);

            return 'saved';
        }, 3);
    }

    /**
     * Records one attempt. With $attemptId (timed quizzes) the attempt's
     * slot was reserved when it started, so only "still in progress" is
     * checked; without it (untimed quizzes) the attempt limit and the
     * retake policy are checked here. $outcome may be a closure that
     * receives the locked attempt (used to grade the saved answers).
     *
     * @param  array{score: int, total_items: int, percentage: float|int, remarks: string}|Closure(?QuizAttempt): array  $outcome
     * @return array{0: 'recorded'|'duplicate'|'limit_reached'|'retake_closed', 1: ?QuizResult}
     */
    public static function finalize(
        Quiz $quiz,
        int $studentId,
        array|Closure $outcome,
        ?string $attemptToken,
        string $completionType,
        ?int $attemptId = null,
    ): array {
        $attemptToken = filled($attemptToken) ? $attemptToken : null;

        try {
            return DB::transaction(function () use ($quiz, $studentId, $outcome, $attemptToken, $completionType, $attemptId): array {
                self::lockEnrollment($quiz, $studentId);

                $attempt = null;
                if ($attemptId !== null) {
                    $attempt = QuizAttempt::whereKey($attemptId)->lockForUpdate()->first();

                    // Already submitted or timed out: it counts only once.
                    if (! $attempt || ! $attempt->isInProgress()) {
                        return ['duplicate', null];
                    }
                }

                $allResults = self::lockResults($quiz, $studentId);

                // A token counts once, even if that attempt was later reset.
                if ($attemptToken !== null && $allResults->contains('attempt_token', $attemptToken)) {
                    return ['duplicate', null];
                }

                $results = self::counted($allResults);

                if ($attempt === null) {
                    $settings = self::currentSettings($quiz);

                    $limit = self::limitAfterLocks($settings, $studentId);
                    if ($limit !== null && $results->count() >= $limit) {
                        return ['limit_reached', null];
                    }

                    // Average/Lowest: a passed grade closes the quiz to retakes.
                    if (QuizGrading::fromAttempts($settings, $results)?->retakeClosedAfterPass()) {
                        return ['retake_closed', null];
                    }
                }

                $values = $outcome instanceof Closure ? $outcome($attempt) : $outcome;

                $result = QuizResult::create($values + [
                    'student_id' => $studentId,
                    'quiz_id' => $quiz->id,
                    'attempt_number' => $results->count() + 1,
                    'attempt_token' => $attemptToken,
                    'completion_type' => $completionType,
                    'completed_at' => now(),
                ]);

                $attempt?->update([
                    'status' => $completionType === QuizResult::COMPLETION_SUBMITTED
                        ? QuizAttempt::SUBMITTED
                        : QuizAttempt::TIMED_OUT,
                    'open_key' => null,
                    'finalized_at' => now(),
                    'quiz_result_id' => $result->id,
                ]);

                return ['recorded', $result];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // The same attempt was finalized by a request running alongside.
            return ['duplicate', null];
        }
    }

    /**
     * Finalizes a timed attempt whose time ran out: grades its saved
     * answers (auto_submit) or records 0% (zero), then runs the same
     * progress rules as a submission.
     *
     * @return array{0: 'recorded'|'duplicate', 1: ?QuizResult}
     */
    public static function finalizeTimedOut(QuizAttempt $attempt): array
    {
        $quiz = Quiz::with(['questions', 'course'])->find($attempt->quiz_id);

        if (! $quiz) {
            return ['duplicate', null];
        }

        $zero = $attempt->timeout_behavior === Quiz::TIMEOUT_ZERO;

        [$status, $result] = self::finalize(
            $quiz,
            (int) $attempt->student_id,
            // Graded from the answers saved when the lock is held.
            fn (?QuizAttempt $locked) => $zero ? self::zero($quiz) : self::score($quiz, $locked?->answers ?? []),
            $attempt->attempt_token,
            $zero ? QuizResult::COMPLETION_TIMEOUT_ZERO : QuizResult::COMPLETION_TIMEOUT_AUTO_SUBMIT,
            $attempt->id,
        );

        if ($status === 'recorded') {
            QuizCompletion::afterAttempt($quiz, (int) $attempt->student_id, (float) $result->percentage);
        }

        return [$status === 'recorded' ? 'recorded' : 'duplicate', $result];
    }

    /**
     * Finalizes every attempt whose deadline + grace has passed. Called on
     * quiz and course page loads (works without cron) and by the scheduled
     * command.
     *
     * @param  array<int>|null  $quizIds
     * @return int attempts finalized by this call
     */
    public static function finalizeExpired(?int $studentId = null, ?array $quizIds = null): int
    {
        $expired = QuizAttempt::where('status', QuizAttempt::IN_PROGRESS)
            ->where('expires_at', '<', now()->subSeconds(self::GRACE_SECONDS))
            ->when($studentId !== null, fn ($query) => $query->where('student_id', $studentId))
            ->when($quizIds !== null, fn ($query) => $query->whereIn('quiz_id', $quizIds))
            ->orderBy('id')
            ->get();

        $finalized = 0;
        foreach ($expired as $attempt) {
            if (self::finalizeTimedOut($attempt)[0] === 'recorded') {
                $finalized++;
            }
        }

        return $finalized;
    }

    private static function lockEnrollment(Quiz $quiz, int $studentId): void
    {
        // Serializes this student's attempts for the course.
        Enrollment::where('student_id', $studentId)
            ->where('course_id', $quiz->course_id)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Locks ALL the student's results on the quiz (reset ones too: the same
     * rows QuizAttemptResets locks). Count only self::counted($results).
     */
    private static function lockResults(Quiz $quiz, int $studentId)
    {
        return QuizResult::where('student_id', $studentId)
            ->where('quiz_id', $quiz->id)
            ->lockForUpdate()
            ->get(['id', 'attempt_token', 'percentage', 'remarks', 'completed_at', 'reset_id']);
    }

    /** Attempts that count toward the limit and the grade (not reset). */
    private static function counted($results)
    {
        return $results->reject(fn (QuizResult $result) => $result->isReset())->values();
    }

    /**
     * The student's attempt limit, read after the enrollment lock. A grant
     * (QuizAttemptGrants::grant) takes the same lock, so it is either fully
     * visible here or waits until this attempt is recorded.
     */
    private static function limitAfterLocks(Quiz $settings, int $studentId): ?int
    {
        $limit = $settings->attemptLimit();

        return $limit === null ? null : $limit + QuizAttemptGrants::extraFor($settings, $studentId);
    }

    /** The quiz's settings as they are now, read after the locks. */
    private static function currentSettings(Quiz $quiz): Quiz
    {
        return Quiz::whereKey($quiz->id)->first([
            'id', 'course_id', 'max_attempts', 'grading_method', 'passing_score', 'time_limit_minutes', 'timeout_behavior',
        ]);
    }
}
