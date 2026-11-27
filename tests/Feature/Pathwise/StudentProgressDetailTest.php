<?php

use App\Models\Assignment;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\Quiz;
use App\Models\QuizResult;
use App\Models\Submission;

/*
| Teacher > View Details (/teacher/course/{course}/student/{student}/progress)
| shows that one student's progress in that one course: enrollment, each
| lesson's status, quiz results and assignment submissions. It used to show
| the Student Progress list again (bug report 2026-11-27).
*/

beforeEach(function () {
    $this->teacher = pathwiseApprovedTeacher();
    $this->course = pathwiseCourse($this->teacher, ['title' => 'Barkong Marino', 'status' => 'published']);
    $this->student = pathwiseUser('student', ['name' => 'Emmanuel Joseph R. Abao', 'email' => 'abao@school.edu.ph']);
    $this->other = pathwiseUser('student', ['name' => 'Other Student']);

    foreach ([$this->student, $this->other] as $student) {
        Enrollment::create(['student_id' => $student->id, 'course_id' => $this->course->id, 'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 50]);
    }

    $lesson = fn (string $title, int $order) => Lesson::create([
        'course_id' => $this->course->id, 'title' => $title, 'content' => 'Content', 'lesson_type' => 'text',
        'lesson_order' => $order, 'duration_minutes' => 10, 'is_preview' => false, 'is_published' => true,
    ]);
    $this->lessonA = $lesson('Safety at Sea', 1);
    $this->lessonB = $lesson('Knots and Lines', 2);
    $this->lessonC = $lesson('Navigation Basics', 3);

    LessonProgress::create(['student_id' => $this->student->id, 'lesson_id' => $this->lessonA->id, 'status' => 'completed', 'started_at' => now()->subDay(), 'completed_at' => now()]);
    LessonProgress::create(['student_id' => $this->student->id, 'lesson_id' => $this->lessonB->id, 'status' => 'in_progress', 'started_at' => now()]);

    $quiz = Quiz::create(['course_id' => $this->course->id, 'lesson_id' => $this->lessonA->id, 'title' => 'Sea Safety Quiz', 'passing_score' => 75, 'is_published' => true]);
    QuizResult::create(['student_id' => $this->student->id, 'quiz_id' => $quiz->id, 'score' => 9, 'total_items' => 10, 'percentage' => 90, 'remarks' => 'passed', 'attempt_number' => 1, 'completed_at' => now()]);
    QuizResult::create(['student_id' => $this->other->id, 'quiz_id' => $quiz->id, 'score' => 2, 'total_items' => 10, 'percentage' => 20, 'remarks' => 'failed', 'attempt_number' => 1, 'completed_at' => now()]);

    $assignment = Assignment::create(['course_id' => $this->course->id, 'lesson_id' => $this->lessonB->id, 'title' => 'Tie Five Knots', 'description' => 'Photos', 'max_score' => 100, 'is_published' => true]);
    Submission::create(['assignment_id' => $assignment->id, 'student_id' => $this->student->id, 'answer_text' => 'Done', 'score' => 88, 'status' => 'graded', 'submitted_at' => now()]);
});

test('View Details shows the student\'s lessons, quiz results and assignment submissions', function () {
    $response = $this->actingAs($this->teacher)
        ->get(route('teacher.student.progress', [$this->course, $this->student]))
        ->assertOk()
        ->assertViewIs('Teacher.student-progress-detail')
        ->assertSee('data-test="student-progress-detail"', false)
        ->assertSeeText('Emmanuel Joseph R. Abao')
        ->assertSeeText('abao@school.edu.ph')
        ->assertSeeText('Barkong Marino')
        ->assertSeeText('1 / 3')
        ->assertSeeInOrder(['Safety at Sea', 'Completed', 'Knots and Lines', 'In progress', 'Navigation Basics', 'Not started'])
        ->assertSeeText('Sea Safety Quiz')
        ->assertSeeText('9 / 10 (90%)')
        ->assertSeeText('Passed')
        ->assertSeeText('Tie Five Knots')
        ->assertSeeText('88 / 100')
        ->assertSeeText('Graded');

    // Only this student: not the other student's quiz result, and not the list page.
    $response->assertDontSeeText('Other Student')
        ->assertDontSeeText('2 / 10')
        ->assertDontSeeText('View Details');
});

test('View Details for a student with no activity shows empty states', function () {
    $quiet = pathwiseUser('student', ['name' => 'Quiet Student']);
    Enrollment::create(['student_id' => $quiet->id, 'course_id' => $this->course->id, 'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 0]);

    $this->actingAs($this->teacher)
        ->get(route('teacher.student.progress', [$this->course, $quiet]))
        ->assertOk()
        ->assertSeeText('0 / 3')
        ->assertSeeText('No quiz attempts')
        ->assertSeeText('No submissions');
});

test('another teacher cannot open View Details for this course', function () {
    $this->actingAs(pathwiseApprovedTeacher())
        ->get(route('teacher.student.progress', [$this->course, $this->student]))
        ->assertForbidden();
});
