<?php

namespace App\Support;

use App\Models\Enrollment;
use App\Models\LessonProgress;
use App\Models\Quiz;
use App\Services\RecommendationService;

/**
 * What happens after a quiz attempt is recorded, whoever finalized it: the
 * student's own submission, a timeout finalized on a later page load, or the
 * scheduled command (which has no signed-in user, so the student id is
 * always passed in). Moved unchanged from QuizController::submit().
 *
 * Progress follows the student's effective grade (the quiz's grading
 * method; the latest attempt for legacy quizzes).
 */
final class QuizCompletion
{
    public static function afterAttempt(Quiz $quiz, int $studentId, float $percentage): void
    {
        $quiz->loadMissing('course');

        app(RecommendationService::class)->generate($studentId, $quiz, $percentage);

        if (QuizGrading::passed($quiz, $studentId)) {
            self::syncCourseProgressAfterPassedQuiz($quiz, $studentId);
        } else {
            self::markCourseAsActiveAfterFailedQuiz($quiz, $studentId);
        }
    }

    private static function markCourseAsActiveAfterFailedQuiz(Quiz $quiz, int $studentId): void
    {
        $course = $quiz->course;

        if (! $course) {
            return;
        }

        $totalLessons = $course->lessons()->count();

        $completedLessons = LessonProgress::where('student_id', $studentId)
            ->whereHas('lesson', fn ($query) => $query->where('course_id', $course->id))
            ->where('status', 'completed')
            ->count();

        $progressPercentage = $totalLessons > 0
            ? (int) round(($completedLessons / $totalLessons) * 100)
            : 0;

        Enrollment::where('student_id', $studentId)
            ->where('course_id', $course->id)
            // Only an active enrollment is updated: failing a retake must
            // not downgrade a completed course, and a cancelled enrollment
            // must stay cancelled.
            ->where('status', 'active')
            ->update(['progress_percentage' => $progressPercentage]);
    }

    private static function syncCourseProgressAfterPassedQuiz(Quiz $quiz, int $studentId): void
    {
        $course = $quiz->course;

        if (! $course) {
            return;
        }

        /*
         * If this quiz belongs to a quiz lesson, passing the quiz also
         * completes that lesson in the persisted lesson_progress table.
         * This keeps My Courses, teacher analytics, and the learning page
         * synchronized instead of relying only on UI-calculated progress.
         */
        if ($quiz->lesson_id) {
            LessonProgress::updateOrCreate(
                ['student_id' => $studentId, 'lesson_id' => $quiz->lesson_id],
                ['status' => 'completed', 'completed_at' => now()]
            );
        }

        $totalLessons = $course->lessons()->count();

        $completedLessons = LessonProgress::where('student_id', $studentId)
            ->whereHas('lesson', fn ($query) => $query->where('course_id', $course->id))
            ->where('status', 'completed')
            ->count();

        $progressPercentage = $totalLessons > 0
            ? round(($completedLessons / $totalLessons) * 100, 2)
            : 0;

        /*
         * Match the student learning page: a course may have one optional
         * standalone/final quiz (a published quiz with no lesson_id).
         * The course is complete only when all lessons are complete and the
         * final quiz's effective grade (its grading method; the latest
         * attempt for legacy quizzes) is a pass, when such a quiz exists.
         */
        $finalQuiz = Quiz::where('course_id', $course->id)
            ->where('is_published', true)
            ->whereNull('lesson_id')
            ->first();

        $passedFinalQuiz = $finalQuiz ? QuizGrading::passed($finalQuiz, $studentId) : true;

        $allLessonsCompleted = $totalLessons > 0 && $completedLessons >= $totalLessons;

        $courseCompleted = $allLessonsCompleted && $passedFinalQuiz;

        $enrollment = Enrollment::where('student_id', $studentId)
            ->where('course_id', $course->id)
            ->first();

        if ($enrollment) {
            $enrollmentData = ['progress_percentage' => $progressPercentage];

            if ($courseCompleted) {
                $enrollmentData['status'] = 'completed';
                $enrollmentData['completed_at'] = $enrollment->completed_at ?? now();
            } elseif ($enrollment->status !== 'completed') {
                // A completed course stays completed (e.g. after a teacher
                // reset the student's quiz attempts and they retake it).
                $enrollmentData['status'] = 'active';
            }

            $enrollment->update($enrollmentData);
        }

        if (! $courseCompleted || ! $course->certificate_available) {
            return;
        }

        // Issued only when every requirement is met, including a passing
        // final teacher grade on every published activity/assignment.
        CertificateEligibility::issueIfEligible($course, $studentId);
    }
}
