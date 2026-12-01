<?php

use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\QuizResult;

/*
| Manuscript Table 13: quizzes.time_limit_minutes.
| The time limit is enforced by the server, not only by the browser. Since
| the timer correction the attempt and its deadline are stored in the
| database (quiz_attempts), not in the session.
*/

function timedQuizSetup(?int $minutes = 10): array
{
    $teacher = pathwiseUser('teacher');
    $student = pathwiseUser('student');
    $course = pathwiseCourse($teacher, ['status' => 'published']);

    Enrollment::create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'status' => 'active',
        'enrolled_at' => now(),
        'progress_percentage' => 0,
    ]);

    $quiz = Quiz::create([
        'course_id' => $course->id,
        'title' => 'Timed Quiz',
        'passing_score' => 50,
        'time_limit_minutes' => $minutes,
        'is_published' => true,
    ]);

    $question = QuizQuestion::create([
        'quiz_id' => $quiz->id,
        'question' => 'What does HTML stand for?',
        'option_a' => 'HyperText Markup Language',
        'option_b' => 'High Tech Machine Language',
        'correct_answer' => 'A',
        'points' => 1,
    ]);

    return [$student, $quiz, $question];
}

/** The student's timed attempt on the quiz (the latest one). */
function timedAttempt(Quiz $quiz, $student): ?QuizAttempt
{
    return QuizAttempt::where('quiz_id', $quiz->id)->where('student_id', $student->id)->latest('id')->first();
}

test('opening a timed quiz shows the countdown and records the start time', function () {
    [$student, $quiz] = timedQuizSetup(10);

    $this->actingAs($student)
        ->get(route('student.quiz.take', $quiz))
        ->assertOk()
        ->assertSee('Time remaining')
        ->assertSee('10:00');

    expect(timedAttempt($quiz, $student))->not->toBeNull()
        ->and(timedAttempt($quiz, $student)->status)->toBe(QuizAttempt::IN_PROGRESS);
});

test('empty options C and D are not shown', function () {
    [$student, $quiz] = timedQuizSetup(10);

    $this->actingAs($student)
        ->get(route('student.quiz.take', $quiz))
        ->assertOk()
        ->assertSee('HyperText Markup Language')
        ->assertDontSee('value="C"', false);
});

test('refreshing the quiz page does not reset the timer', function () {
    [$student, $quiz] = timedQuizSetup(10);

    $this->actingAs($student)->get(route('student.quiz.take', $quiz));
    $first = timedAttempt($quiz, $student);

    $this->travel(3)->minutes();

    $this->actingAs($student)
        ->get(route('student.quiz.take', $quiz))
        ->assertSee('07:00');

    expect(QuizAttempt::count())->toBe(1)
        ->and(timedAttempt($quiz, $student)->started_at->equalTo($first->started_at))->toBeTrue();
});

test('a submission within the time limit is graded', function () {
    [$student, $quiz, $question] = timedQuizSetup(10);

    $token = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->viewData('attemptToken');

    $this->travel(5)->minutes();

    $this->actingAs($student)
        ->post(route('student.quiz.submit', $quiz), ['question_'.$question->id => 'A', 'attempt_token' => $token])
        ->assertRedirect(route('student.learn.course', $quiz->course));

    $result = QuizResult::where('quiz_id', $quiz->id)->where('student_id', $student->id)->first();

    expect($result)->not->toBeNull()
        ->and((float) $result->percentage)->toBe(100.0)
        ->and($result->completion_type)->toBe(QuizResult::COMPLETION_SUBMITTED)
        ->and(timedAttempt($quiz, $student)->status)->toBe(QuizAttempt::SUBMITTED);
});

test('a submission after the time limit is a timeout: only the saved answers are graded', function () {
    [$student, $quiz, $question] = timedQuizSetup(10);

    $token = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->viewData('attemptToken');

    $this->travel(11)->minutes();

    // The late answer "A" is ignored; nothing was saved in time.
    $this->actingAs($student)
        ->post(route('student.quiz.submit', $quiz), ['question_'.$question->id => 'A', 'attempt_token' => $token])
        ->assertRedirect(route('student.learn.course', $quiz->course))
        ->assertSessionHas('success', 'Time ran out, so your saved answers were submitted. Your score is 0%.');

    expect(QuizResult::count())->toBe(1)
        ->and((float) QuizResult::first()->percentage)->toBe(0.0)
        ->and(QuizResult::first()->completion_type)->toBe(QuizResult::COMPLETION_TIMEOUT_AUTO_SUBMIT);
});

test('a timed quiz cannot be submitted without opening it first', function () {
    [$student, $quiz, $question] = timedQuizSetup(10);

    $this->actingAs($student)
        ->post(route('student.quiz.submit', $quiz), ['question_'.$question->id => 'A'])
        ->assertRedirect(route('student.quiz.take', $quiz));

    expect(QuizResult::count())->toBe(0);
});

test('a quiz without a time limit works as before', function () {
    [$student, $quiz, $question] = timedQuizSetup(null);

    $this->actingAs($student)
        ->get(route('student.quiz.take', $quiz))
        ->assertOk()
        ->assertDontSee('Time remaining');

    $this->actingAs($student)
        ->post(route('student.quiz.submit', $quiz), ['question_'.$question->id => 'B'])
        ->assertRedirect(route('student.learn.course', $quiz->course));

    expect(QuizResult::count())->toBe(1)
        ->and(QuizResult::first()->remarks)->toBe('failed');
});
