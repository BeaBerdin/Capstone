<?php

namespace App\Support;

use App\Models\Quiz;
use App\Models\QuizResult;
use Illuminate\Support\Collection;

/**
 * The single place that turns a student's quiz attempts into an effective
 * grade. Progress, lesson unlocking, the final-quiz check, certificate
 * eligibility and the student pages all read pass/fail from here, so the
 * quiz's grading method applies everywhere the same way.
 *
 * - latest  (hidden legacy mode, every quiz created before grading methods):
 *           exactly the previous behavior. The most recent attempt (by
 *           completed_at, then id) decides, using the remark stored with it.
 * - highest / average / lowest: the highest, average (2 decimals) or lowest
 *           percentage across all submitted attempts, compared with the
 *           quiz's passing score.
 *
 * Attempts themselves are never changed or removed; every attempt stays in
 * the history and reports. Attempts a teacher RESET (quiz_results.reset_id,
 * QuizAttemptResets) are left out here: they no longer count toward the
 * grade or the attempt limit.
 */
final class QuizGrading
{
    /**
     * The effective grade from the given attempts, or null when there are none.
     *
     * $extraAttempts: attempts granted to this student on top of the
     * quiz's limit (QuizAttemptGrants).
     *
     * @param  iterable<QuizResult>  $attempts
     */
    public static function fromAttempts(Quiz $quiz, iterable $attempts, int $extraAttempts = 0): ?QuizGrade
    {
        // Reset attempts never count.
        $attempts = collect($attempts)->reject(fn (QuizResult $attempt) => $attempt->isReset())->values();

        if ($attempts->isEmpty()) {
            return null;
        }

        // Most recent first: completed_at, then id (NULL completion last).
        $latest = $attempts->sort(function (QuizResult $a, QuizResult $b): int {
            return [(string) $b->getRawOriginal('completed_at', $b->completed_at), $b->id]
                <=> [(string) $a->getRawOriginal('completed_at', $a->completed_at), $a->id];
        })->first();

        $method = $quiz->gradingMethod();

        if ($method === Quiz::GRADING_LATEST) {
            $percentage = (float) $latest->percentage;
            $remarks = strtolower(trim((string) $latest->remarks)) === 'passed' ? 'passed' : 'failed';
        } else {
            $percentages = $attempts->map(fn (QuizResult $attempt) => (float) $attempt->percentage);

            $percentage = match ($method) {
                Quiz::GRADING_HIGHEST => (float) $percentages->max(),
                Quiz::GRADING_LOWEST => (float) $percentages->min(),
                default => round((float) $percentages->avg(), 2),
            };

            $remarks = $percentage >= (float) $quiz->passing_score ? 'passed' : 'failed';
        }

        return new QuizGrade(
            method: $method,
            percentage: $percentage,
            remarks: $remarks,
            attemptsUsed: $attempts->count(),
            maxAttempts: $quiz->attemptLimit() === null ? null : $quiz->attemptLimit() + max(0, $extraAttempts),
            latestAttempt: $latest,
        );
    }

    /** A student's effective grade on one quiz, or null before any attempt. */
    public static function for(Quiz $quiz, int $studentId): ?QuizGrade
    {
        return self::fromAttempts(
            $quiz,
            QuizResult::counted()->where('student_id', $studentId)->where('quiz_id', $quiz->id)->get(),
            QuizAttemptGrants::extraFor($quiz, $studentId),
        );
    }

    /**
     * Effective grades for several quizzes with one query, keyed by quiz id.
     * Quizzes without an attempt are left out.
     *
     * @param  iterable<Quiz>  $quizzes
     * @return Collection<int, QuizGrade>
     */
    public static function forQuizzes(iterable $quizzes, int $studentId): Collection
    {
        $quizzes = collect($quizzes)->keyBy('id');

        if ($quizzes->isEmpty()) {
            return collect();
        }

        $extra = QuizAttemptGrants::extraForQuizzes($quizzes->keys(), $studentId);

        return QuizResult::counted()
            ->where('student_id', $studentId)
            ->whereIn('quiz_id', $quizzes->keys())
            ->get()
            ->groupBy('quiz_id')
            ->map(fn (Collection $attempts, $quizId) => self::fromAttempts($quizzes->get($quizId), $attempts, $extra[(int) $quizId] ?? 0))
            ->filter();
    }

    /** True when the student's effective grade on the quiz is a pass. */
    public static function passed(Quiz $quiz, int $studentId): bool
    {
        return self::for($quiz, $studentId)?->passed() ?? false;
    }

    /** Finalized (persisted) attempts that count; opening a quiz never counts. */
    public static function attemptsUsed(Quiz $quiz, int $studentId): int
    {
        return QuizResult::counted()->where('student_id', $studentId)->where('quiz_id', $quiz->id)->count();
    }
}
