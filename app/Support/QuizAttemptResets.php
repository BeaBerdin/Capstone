<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizAttemptGrant;
use App\Models\QuizAttemptReset;
use App\Models\QuizResult;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Reset attempts" on the teacher's Quiz Results page: one student, or every
 * student who has not passed the quiz, starts the quiz again with its full
 * attempt limit.
 *
 * - Nothing is deleted. The reset attempts keep their quiz_results row with
 *   reset_id set (who, when and why are on the quiz_attempt_resets row); they
 *   stay in the history and reports but no longer count toward the attempt
 *   limit or the grade (QuizGrading, QuizAttempts ignore them).
 * - The student's extra-attempt grants on the quiz are cleared the same way,
 *   so the limit is the quiz's own again ("full attempt limit").
 * - An open timed attempt is finalized first (its saved answers are graded),
 *   then reset with the others.
 * - Certificates and completed enrollments are not touched.
 * - Locks, per student, in the same order as QuizAttempts::startOrResume()
 *   and finalize(): enrollment row, open attempt row, results, grants. A
 *   reset of all students handles one student per transaction, in id
 *   order, so no transaction ever holds two students' locks.
 * - Every reset writes one Audit Log entry in the same transaction.
 */
final class QuizAttemptResets
{
    public const RESET = 'reset';

    public const NOTHING_TO_RESET = 'nothing_to_reset';

    public const NOT_ENROLLED = 'not_enrolled';

    /**
     * Students "Reset attempts for all students" would reset now: enrolled,
     * with a counted or open attempt, and not passed. Read without locks; the
     * reset itself checks again under the locks.
     *
     * @return Collection<int, int> student ids
     */
    public static function studentsForAll(Quiz $quiz): Collection
    {
        $candidates = self::candidates($quiz);

        if ($candidates->isEmpty()) {
            return collect();
        }

        $results = QuizResult::counted()
            ->where('quiz_id', $quiz->id)
            ->whereIn('student_id', $candidates)
            ->get()
            ->groupBy('student_id');

        return $candidates
            ->reject(function (int $studentId) use ($quiz, $results) {
                $grade = QuizGrading::fromAttempts($quiz, $results->get($studentId, collect()), QuizAttemptGrants::extraFor($quiz, $studentId));

                return $grade?->passed() ?? false;
            })
            ->values();
    }

    /**
     * Resets one student's attempts on the quiz.
     *
     * @return array{0: self::RESET|self::NOTHING_TO_RESET|self::NOT_ENROLLED, 1: int} status and attempts reset
     */
    public static function resetStudent(Quiz $quiz, User $student, User $actor, ?string $reason): array
    {
        $reason = self::cleanReason($reason);

        return DB::transaction(function () use ($quiz, $student, $actor, $reason): array {
            $quiz = Quiz::with('questions')->findOrFail($quiz->id);

            $locked = self::lockAndFinalize($quiz, (int) $student->id);
            if ($locked === null) {
                return [self::NOT_ENROLLED, 0];
            }

            [$counted, $grants] = $locked;
            if ($counted->isEmpty() && $grants->isEmpty()) {
                return [self::NOTHING_TO_RESET, 0];
            }

            $reset = QuizAttemptReset::create([
                'quiz_id' => $quiz->id,
                'student_id' => $student->id,
                'scope' => QuizAttemptReset::SCOPE_STUDENT,
                'reset_by' => $actor->id,
                'reason' => $reason,
                'students_reset' => 1,
                'attempts_reset' => $counted->count(),
            ]);

            self::mark($reset, $counted, $grants);
            AuditLog::recordQuizAttemptsReset($reset, $actor);

            return [self::RESET, $counted->count()];
        }, 3);
    }

    /**
     * Resets every enrolled student who has not passed the quiz.
     *
     * @return array{0: int, 1: int} students reset, attempts reset
     */
    public static function resetAll(Quiz $quiz, User $actor, ?string $reason): array
    {
        $quiz = Quiz::with('questions')->findOrFail($quiz->id);

        $reset = QuizAttemptReset::create([
            'quiz_id' => $quiz->id,
            'student_id' => null,
            'scope' => QuizAttemptReset::SCOPE_ALL,
            'reset_by' => $actor->id,
            'reason' => self::cleanReason($reason),
        ]);

        $students = 0;
        $attempts = 0;

        try {
            // One student per transaction, in ascending id order: like
            // finalize() and startOrResume(), a transaction never holds two
            // students' locks, so it cannot deadlock with them.
            foreach (self::candidates($quiz)->sort()->values() as $studentId) {
                $count = DB::transaction(function () use ($quiz, $studentId, $reset): int {
                    $locked = self::lockAndFinalize($quiz, $studentId);
                    if ($locked === null) {
                        return 0;
                    }

                    [$counted, $grants] = $locked;
                    if ($counted->isEmpty()) {
                        return 0;
                    }

                    // Only students who have NOT passed (grants included in their limit).
                    if (QuizGrading::fromAttempts($quiz, $counted, $grants->count())?->passed()) {
                        return 0;
                    }

                    self::mark($reset, $counted, $grants);

                    return $counted->count();
                }, 3);

                if ($count > 0) {
                    $students++;
                    $attempts += $count;
                }
            }
        } finally {
            // Also after an error: what was reset is counted and logged.
            DB::transaction(function () use ($reset, $actor, $students, $attempts): void {
                if ($students === 0) {
                    $reset->delete();

                    return;
                }

                $reset->update(['students_reset' => $students, 'attempts_reset' => $attempts]);
                AuditLog::recordQuizAttemptsReset($reset, $actor);
            });
        }

        return [$students, $attempts];
    }

    /**
     * Enrolled students with a counted or an open attempt on the quiz.
     *
     * @return Collection<int, int>
     */
    private static function candidates(Quiz $quiz): Collection
    {
        $withResults = QuizResult::counted()->where('quiz_id', $quiz->id)->distinct()->pluck('student_id');
        $withOpen = QuizAttempt::where('quiz_id', $quiz->id)->where('status', QuizAttempt::IN_PROGRESS)->pluck('student_id');

        $ids = $withResults->merge($withOpen)->map(fn ($id) => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        return Enrollment::where('course_id', $quiz->course_id)
            ->whereIn('student_id', $ids)
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    /**
     * Inside the caller's transaction: locks the student's enrollment, their
     * open attempt (finalizing it), then their results and grants.
     *
     * @return array{0: Collection<int, QuizResult>, 1: Collection<int, QuizAttemptGrant>}|null null when not enrolled
     */
    private static function lockAndFinalize(Quiz $quiz, int $studentId): ?array
    {
        $enrollment = Enrollment::where('student_id', $studentId)
            ->where('course_id', $quiz->course_id)
            ->lockForUpdate()
            ->first();

        if (! $enrollment) {
            return null;
        }

        $open = QuizAttempt::where('student_id', $studentId)
            ->where('quiz_id', $quiz->id)
            ->where('status', QuizAttempt::IN_PROGRESS)
            ->lockForUpdate()
            ->first();

        if ($open) {
            // Finalized first (its saved answers are graded), then reset below.
            QuizAttempts::finalize(
                $quiz,
                $studentId,
                fn (?QuizAttempt $attempt) => QuizAttempts::score($quiz, $attempt?->answers ?? []),
                $open->attempt_token,
                QuizResult::COMPLETION_RESET_FINALIZED,
                $open->id,
            );
        }

        $counted = QuizResult::where('student_id', $studentId)
            ->where('quiz_id', $quiz->id)
            ->lockForUpdate()
            ->get()
            ->reject(fn (QuizResult $result) => $result->isReset())
            ->values();

        $grants = QuizAttemptGrant::where('student_id', $studentId)
            ->where('quiz_id', $quiz->id)
            ->whereNull('reset_id')
            ->lockForUpdate()
            ->get();

        return [$counted, $grants];
    }

    private static function mark(QuizAttemptReset $reset, Collection $results, Collection $grants): void
    {
        if ($results->isNotEmpty()) {
            QuizResult::whereIn('id', $results->pluck('id'))->whereNull('reset_id')->update(['reset_id' => $reset->id]);
        }

        if ($grants->isNotEmpty()) {
            QuizAttemptGrant::whereIn('id', $grants->pluck('id'))->whereNull('reset_id')->update(['reset_id' => $reset->id]);
        }
    }

    private static function cleanReason(?string $reason): ?string
    {
        return filled($reason) ? mb_substr(trim((string) $reason), 0, 500) : null;
    }
}
