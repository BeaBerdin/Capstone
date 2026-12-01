<?php

namespace App\Http\Controllers;

use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\User;
use App\Support\QuizAttemptResets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * "Reset attempts" on the Quiz Results page, for one student or for every
 * student who has not passed. Allowed for the teacher who owns the quiz's
 * course and for an Admin / Super Admin who manages it; works on published
 * courses. Quiz results are never deleted (QuizAttemptResets).
 */
class QuizAttemptResetController extends Controller
{
    public function student(Request $request, Quiz $quiz, User $student): RedirectResponse
    {
        $actor = $this->authorizeQuiz($request, $quiz);

        abort_unless(
            $student->hasRole('student')
                && Enrollment::where('course_id', $quiz->course_id)->where('student_id', $student->id)->exists(),
            404
        );

        [$status, $attempts] = QuizAttemptResets::resetStudent($quiz, $student, $actor, $this->reason($request));

        if ($status !== QuizAttemptResets::RESET) {
            return back()->with('error', $status === QuizAttemptResets::NOT_ENROLLED
                ? $student->name.' is not enrolled in this course.'
                : $student->name.' has no attempts to reset on "'.$quiz->title.'".');
        }

        return back()->with('success', 'Reset '.$attempts.' '.Str::plural('attempt', $attempts).' of '.$student->name
            .' on "'.$quiz->title.'". They can take the quiz again with the full attempt limit; the reset attempts stay in the history.');
    }

    public function all(Request $request, Quiz $quiz): RedirectResponse
    {
        $actor = $this->authorizeQuiz($request, $quiz);

        [$students, $attempts] = QuizAttemptResets::resetAll($quiz, $actor, $this->reason($request));

        if ($students === 0) {
            return back()->with('error', 'No student needed a reset on "'.$quiz->title.'": everyone with attempts has passed.');
        }

        return back()->with('success', 'Reset attempts for '.$students.' '.Str::plural('student', $students)
            .' on "'.$quiz->title.'" ('.$attempts.' '.Str::plural('attempt', $attempts).'). Students who passed were not changed.');
    }

    private function authorizeQuiz(Request $request, Quiz $quiz): User
    {
        $actor = $request->user();
        $course = $quiz->course;

        abort_unless($course !== null, 404);

        $ownsCourse = $actor->hasRole('teacher') && (int) $course->teacher_id === (int) $actor->id;
        $manages = ($actor->hasRole('admin') || $actor->hasRole('super_admin')) && $course->isManageableBy($actor);

        abort_unless($ownsCourse || $manages, 403);

        return $actor;
    }

    private function reason(Request $request): ?string
    {
        return $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;
    }
}
