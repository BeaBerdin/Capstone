<?php

namespace App\Http\Controllers;

use App\Models\Quiz;
use App\Models\QuizResult;
use App\Support\QuizAttemptResets;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Quiz results are a record of what students actually scored. They are
 * created only when a student submits a quiz (QuizController::submit).
 * Teachers and administrators can view them, but cannot add, edit or
 * delete them. They can RESET a student's attempts (QuizAttemptResets):
 * the rows stay, marked "Reset".
 */
class QuizResultController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $adminRoute = $request->routeIs('quiz-results.index');

        $results = QuizResult::with([
                'student',
                'quiz.course',
                'attemptReset.resetBy',
            ])
            ->whereHas('quiz', fn (Builder $quiz) => $adminRoute
                ? $quiz->manageableBy($user)
                : $quiz->withConsistentLesson()
                    ->whereHas('course', fn (Builder $course) => $course->where('teacher_id', $user->id)))
            ->latest('completed_at')
            ->latest('id')
            ->get();

        // "Reset attempts" (QuizAttemptResets): one button per student and
        // quiz, on their most recent attempt that still counts.
        $resetButtonRows = $results
            ->reject(fn (QuizResult $result) => $result->isReset())
            ->unique(fn (QuizResult $result) => $result->quiz_id.'-'.$result->student_id)
            ->pluck('id')
            ->flip();

        // "Reset attempts for all students": how many each quiz would reset now.
        $resetAllCounts = $results->pluck('quiz')->filter()->unique('id')
            ->mapWithKeys(fn (Quiz $quiz) => [$quiz->id => QuizAttemptResets::studentsForAll($quiz)->count()]);

        return view(
            'quiz-results.index',
            compact('results', 'resetButtonRows', 'resetAllCounts')
        );
    }
}
