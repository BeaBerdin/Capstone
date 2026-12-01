<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\User;
use App\Support\QuizAttemptGrants;
use App\Support\QuizGrading;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Grant 1 extra attempt" on a teacher's student progress page. Allowed
 * for the teacher who owns the course, and for an Admin / Super Admin who
 * manages it, for students enrolled in that course. Works on published
 * courses too: only this student's attempt limit changes.
 */
class QuizAttemptGrantController extends Controller
{
    public function store(Request $request, Course $course, User $student, Quiz $quiz): RedirectResponse
    {
        $actor = $request->user();

        $ownsCourse = $actor->hasRole('teacher') && (int) $course->teacher_id === (int) $actor->id;
        $manages = ($actor->hasRole('admin') || $actor->hasRole('super_admin')) && $course->isManageableBy($actor);
        $allowed = $ownsCourse || $manages;

        abort_unless($allowed, 403);
        abort_unless((int) $quiz->course_id === (int) $course->id, 404);
        abort_unless(
            $student->hasRole('student')
                && Enrollment::where('course_id', $course->id)->where('student_id', $student->id)->exists(),
            404
        );

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $status = QuizAttemptGrants::grant($quiz, $student, $actor, $data['reason'] ?? null);

        if ($status !== QuizAttemptGrants::GRANTED) {
            return back()->with('error', match ($status) {
                QuizAttemptGrants::UNLIMITED => '"'.$quiz->title.'" has no attempt limit, so no extra attempt is needed.',
                QuizAttemptGrants::RETAKE_CLOSED => $student->name.' already passed "'.$quiz->title.'". It is graded by the '
                    .($quiz->gradingMethod() === Quiz::GRADING_AVERAGE ? 'average' : 'lowest')
                    .' score, so retakes stay closed and no extra attempt was granted.',
                QuizAttemptGrants::NOT_ENROLLED => $student->name.' is not enrolled in this course.',
                default => $student->name.' still has attempts left on "'.$quiz->title.'", so no extra attempt was granted.',
            });
        }

        $grade = QuizGrading::for($quiz, $student->id);

        return back()->with('success', 'Granted 1 extra attempt on "'.$quiz->title.'" to '.$student->name
            .'. Attempts used: '.($grade?->attemptsUsed ?? 0).' of '.($grade?->maxAttempts ?? '—').'.');
    }
}
