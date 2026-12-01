<?php

use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use App\Models\QuizResult;

/*
| Create Quiz (List of Modules): the teacher saves the quiz settings and adds
| questions by hand in the Quiz Builder, without Gemini.
*/

function quizLessonFor($teacher, string $status = 'draft'): Lesson
{
    $course = pathwiseCourse($teacher, ['status' => $status]);

    return Lesson::create([
        'course_id' => $course->id,
        'title' => 'Web Basics Quiz',
        'lesson_type' => 'quiz',
        'lesson_order' => 1,
        'duration_minutes' => 15,
        'is_preview' => false,
        'is_published' => true,
    ]);
}

function savedQuizFor(Lesson $lesson): Quiz
{
    return Quiz::create([
        'course_id' => $lesson->course_id,
        'lesson_id' => $lesson->id,
        'title' => 'Web Basics Quiz',
        'passing_score' => 70,
        'time_limit_minutes' => 15,
        'is_published' => true,
    ]);
}

function validQuestion(array $overrides = []): array
{
    return array_merge([
        'question' => 'Which HTML element holds the page title shown in the browser tab?',
        'option_a' => 'body',
        'option_b' => 'title',
        'option_c' => 'h1',
        'option_d' => 'footer',
        'correct_answer' => 'B',
        'points' => 1,
    ], $overrides);
}

function quizBuilderSettings($test, Lesson $lesson, array $overrides = []): array
{
    $revision = $test->get(route('teacher.quiz.builder', $lesson))->assertOk()->viewData('quizRevision');

    return array_replace([
        'revision' => $revision,
        'title' => 'Web Basics Quiz',
        'passing_score' => 70,
        // Required since the Quiz Builder settings correction.
        'questions_per_page' => 5,
        'grading_method' => 'highest',
    ], $overrides);
}

test('a teacher can save the quiz settings of a quiz lesson', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);

    $this->actingAs($teacher);
    $this->post(route('teacher.quiz.save', $lesson), quizBuilderSettings($this, $lesson, [
            'title' => 'Web Basics Quiz',
            'description' => 'Five questions about HTML and CSS.',
            'passing_score' => 70,
            'time_limit_minutes' => 15,
            'is_published' => 1,
        ]))
        ->assertRedirect(route('teacher.quiz.builder', $lesson))
        ->assertSessionHas('quiz_saved', true);

    $quiz = Quiz::where('lesson_id', $lesson->id)->firstOrFail();

    expect($quiz->title)->toBe('Web Basics Quiz')
        ->and($quiz->passing_score)->toBe(70)
        ->and($quiz->time_limit_minutes)->toBe(15)
        ->and((bool) $quiz->is_published)->toBeFalse();
});

test('the quiz settings refuse an invalid passing score', function ($score) {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);

    $this->actingAs($teacher);
    $this->post(route('teacher.quiz.save', $lesson), quizBuilderSettings($this, $lesson, [
            'title' => 'Web Basics Quiz',
            'passing_score' => $score,
            'time_limit_minutes' => 15,
        ]))
        ->assertSessionHasErrors('passing_score');

    expect(Quiz::where('lesson_id', $lesson->id)->exists())->toBeFalse();
})->with([0, 101, 'seventy', null]);

test('the quiz settings refuse an invalid time limit', function ($minutes) {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);

    $this->actingAs($teacher);
    $this->post(route('teacher.quiz.save', $lesson), quizBuilderSettings($this, $lesson, [
            'title' => 'Web Basics Quiz',
            'passing_score' => 70,
            'time_limit_minutes' => $minutes,
        ]))
        ->assertSessionHasErrors('time_limit_minutes');

    expect(Quiz::where('lesson_id', $lesson->id)->exists())->toBeFalse();
})->with([0, -5, 'fifteen']);

test('the quiz settings require a title', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);

    $this->actingAs($teacher);
    $this->post(route('teacher.quiz.save', $lesson), quizBuilderSettings($this, $lesson, ['title' => '', 'passing_score' => 70]))
        ->assertSessionHasErrors('title');
});

test('another teacher cannot save the quiz settings', function () {
    $lesson = quizLessonFor(pathwiseApprovedTeacher());

    $this->actingAs(pathwiseApprovedTeacher())
        ->post(route('teacher.quiz.save', $lesson), ['title' => 'Web Basics Quiz', 'passing_score' => 70])
        ->assertForbidden();

    expect(Quiz::where('lesson_id', $lesson->id)->exists())->toBeFalse();
});

test('a teacher can add a question by hand', function () {
    $teacher = pathwiseApprovedTeacher();
    $quiz = savedQuizFor(quizLessonFor($teacher));

    $this->actingAs($teacher);
    $settings = quizBuilderSettings($this, $quiz->lesson);
    $this->post(route('teacher.quiz.question.store', $quiz), validQuestion() + ['revision' => $settings['revision']])
        ->assertRedirect(route('teacher.quiz.builder', $quiz->lesson_id))
        ->assertSessionHas('success', 'Question added successfully.');

    $question = QuizQuestion::where('quiz_id', $quiz->id)->firstOrFail();

    expect($question->option_b)->toBe('title')
        ->and($question->correct_answer)->toBe('B')
        ->and($question->points)->toBe(1);
});

test('a question needs options A and B', function (string $missing) {
    $teacher = pathwiseApprovedTeacher();
    $quiz = savedQuizFor(quizLessonFor($teacher));

    $this->actingAs($teacher);
    $settings = quizBuilderSettings($this, $quiz->lesson);
    $this->post(route('teacher.quiz.question.store', $quiz), validQuestion([$missing => '']) + ['revision' => $settings['revision']])
        ->assertSessionHasErrors($missing);

    expect(QuizQuestion::where('quiz_id', $quiz->id)->count())->toBe(0);
})->with(['option_a', 'option_b']);

test('a question needs a correct answer of A, B, C or D', function ($answer) {
    $teacher = pathwiseApprovedTeacher();
    $quiz = savedQuizFor(quizLessonFor($teacher));

    $this->actingAs($teacher);
    $settings = quizBuilderSettings($this, $quiz->lesson);
    $this->post(route('teacher.quiz.question.store', $quiz), validQuestion(['correct_answer' => $answer]) + ['revision' => $settings['revision']])
        ->assertSessionHasErrors('correct_answer');

    expect(QuizQuestion::where('quiz_id', $quiz->id)->count())->toBe(0);
})->with(['', 'E']);

test('the correct answer must point to an option that has text', function () {
    $teacher = pathwiseApprovedTeacher();
    $quiz = savedQuizFor(quizLessonFor($teacher));

    $this->actingAs($teacher);
    $settings = quizBuilderSettings($this, $quiz->lesson);
    $this->post(route('teacher.quiz.question.store', $quiz), validQuestion(['option_d' => '', 'correct_answer' => 'D']) + ['revision' => $settings['revision']])
        ->assertSessionHasErrors('correct_answer');

    expect(QuizQuestion::where('quiz_id', $quiz->id)->count())->toBe(0);
});

test('questions cannot be added while the course is pending approval', function () {
    $teacher = pathwiseApprovedTeacher();
    $quiz = savedQuizFor(quizLessonFor($teacher, 'pending'));

    $this->actingAs($teacher)
        ->post(route('teacher.quiz.question.store', $quiz), validQuestion())
        ->assertForbidden();

    expect(QuizQuestion::where('quiz_id', $quiz->id)->count())->toBe(0);
});

test('another teacher cannot add a question', function () {
    $quiz = savedQuizFor(quizLessonFor(pathwiseApprovedTeacher()));

    $this->actingAs(pathwiseApprovedTeacher())
        ->post(route('teacher.quiz.question.store', $quiz), validQuestion())
        ->assertForbidden();

    expect(QuizQuestion::where('quiz_id', $quiz->id)->count())->toBe(0);
});

test('Save Changes persists settings, existing edits and a new question in the same form', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);
    $this->actingAs($teacher);
    $settings = quizBuilderSettings($this, $lesson, ['new_question' => validQuestion()]);
    $this->post(route('teacher.quiz.save', $lesson), $settings)->assertSessionHas('quiz_saved', true);

    $quiz = Quiz::where('lesson_id', $lesson->id)->sole();
    $original = $quiz->questions()->sole();
    $view = $this->get(route('teacher.quiz.builder', $lesson))->assertOk()
        ->assertSee('Save Changes')->assertSee('Publish Quiz')->assertSee('All changes saved')
        ->assertDontSee('name="is_published"', false);
    $document = new DOMDocument();
    $document->loadHTML($view->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $dom = new DOMXPath($document);
    expect($dom->query('//*[@form="quiz-edit-form" and @name="questions['.$original->id.'][question]"]')->length)->toBe(1)
        ->and($dom->query('//*[@form="quiz-edit-form" and @name="new_question[question]"]')->length)->toBe(1)
        ->and($dom->query('//button[@form="quiz-edit-form" and @name="intent"]')->item(0)->getAttribute('value'))->toBe('save');

    $this->post(route('teacher.quiz.save', $lesson), [
        'revision' => $view->viewData('quizRevision'),
        'intent' => 'save',
        'title' => 'Updated quiz title',
        'description' => 'Updated quiz description.',
        'passing_score' => 85,
        'time_limit_minutes' => 10,
        'questions_per_page' => 5,
        'grading_method' => 'average',
        'questions' => [$original->id => validQuestion(['question' => 'Updated question?', 'points' => 5, 'option_d' => ''])],
        'new_question' => validQuestion(['question' => 'Second question?']),
        'is_published' => 1,
    ])->assertRedirect(route('teacher.quiz.builder', $lesson))->assertSessionHas('quiz_saved', true);

    $this->get(route('teacher.quiz.builder', $lesson))->assertOk()
        ->assertSee('Updated quiz title')->assertSee('Updated question?')->assertSee('Second question?');
    expect($quiz->fresh()->passing_score)->toBe(85)
        ->and($quiz->fresh()->time_limit_minutes)->toBe(10)
        ->and((bool) $quiz->fresh()->is_published)->toBeFalse()
        ->and($original->fresh()->points)->toBe(5)
        ->and($original->fresh()->option_d)->toBeNull()
        ->and($quiz->questions()->count())->toBe(2);
});

test('publishing requires a complete question and only explicit actions change publication', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);
    $this->actingAs($teacher);
    $url = route('teacher.quiz.save', $lesson);
    $this->post($url, quizBuilderSettings($this, $lesson, ['intent' => 'publish']))->assertSessionHasErrors('quiz');
    expect(Quiz::count())->toBe(0);

    $this->post($url, quizBuilderSettings($this, $lesson, [
        'intent' => 'publish',
        'new_question' => validQuestion(),
    ]))->assertSessionHas('success', 'Quiz published.');

    $quiz = Quiz::sole();
    $question = $quiz->questions()->sole();
    expect((bool) $quiz->fresh()->is_published)->toBeTrue();
    $this->get(route('teacher.quiz.builder', $lesson))->assertOk()->assertSee('Return to Draft')->assertSee('Published');
    $this->post($url, quizBuilderSettings($this, $lesson, [
        'intent' => 'save', 'questions' => [$question->id => validQuestion()], 'is_published' => 0,
    ]))->assertSessionHas('quiz_saved', true);
    expect((bool) $quiz->fresh()->is_published)->toBeTrue();
    $this->delete(route('teacher.quiz.question.delete', [$quiz, $question]), [
        'revision' => quizBuilderSettings($this, $lesson)['revision'],
    ])->assertSessionHasErrors('quiz');
    expect($quiz->questions()->count())->toBe(1);

    $this->post($url, quizBuilderSettings($this, $lesson, [
        'intent' => 'unpublish', 'questions' => [$question->id => validQuestion()],
    ]))->assertSessionHas('success', 'Quiz returned to draft.');
    expect((bool) $quiz->fresh()->is_published)->toBeFalse();
});

test('stale and tampered edits leave the entire quiz unchanged', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);
    $quiz = savedQuizFor($lesson);
    $first = $quiz->questions()->create(validQuestion());
    $otherQuiz = savedQuizFor(quizLessonFor($teacher));
    $foreignQuestion = $otherQuiz->questions()->create(validQuestion(['question' => 'Other quiz']));
    $url = route('teacher.quiz.save', $lesson);
    $this->actingAs($teacher);
    $loaded = quizBuilderSettings($this, $lesson, [
        'title' => 'Stale title', 'questions' => [$first->id => validQuestion()],
    ]);

    $this->put(route('teacher.quiz.question.update', [$quiz, $first]), [
        'revision' => $loaded['revision'],
    ] + validQuestion(['question' => 'An edit from another tab']))->assertSessionHasNoErrors();
    $this->post($url, $loaded + ['intent' => 'unpublish'])->assertSessionHasErrors('quiz');

    $this->post($url, quizBuilderSettings($this, $lesson, [
        'title' => 'Tampered title',
        'questions' => [$foreignQuestion->id => validQuestion()],
    ]))->assertSessionHasErrors('quiz');
    $this->post($url, quizBuilderSettings($this, $lesson, [
        'title' => 'Invalid content',
        'questions' => [$first->id => validQuestion(['correct_answer' => 'D', 'option_d' => ''])],
    ]))->assertSessionHasErrors('questions.'.$first->id.'.correct_answer');
    $this->post($url, ['title' => 'No revision', 'passing_score' => 100])->assertSessionHasErrors('revision');

    expect($quiz->fresh()->title)->toBe('Web Basics Quiz')
        ->and((bool) $quiz->fresh()->is_published)->toBeTrue()
        ->and($first->fresh()->question)->toBe('An edit from another tab')
        ->and($foreignQuestion->fresh()->question)->toBe('Other quiz');
});

test('a linked quiz opens and grades only for an enrolled student with a published lesson and quiz', function () {
    $teacher = pathwiseApprovedTeacher();
    $student = pathwiseUser('student');
    $lesson = quizLessonFor($teacher, 'published');
    $quiz = savedQuizFor($lesson);
    $quiz->update(['is_published' => false, 'time_limit_minutes' => null]);
    $question = $quiz->questions()->create(validQuestion());
    $course = $lesson->course;
    Enrollment::create(['course_id' => $course->id, 'student_id' => $student->id,
        'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 0]);
    $take = route('student.quiz.take', $quiz);
    $submit = route('student.quiz.submit', $quiz);
    $answers = ['question_'.$question->id => 'B'];

    $this->actingAs($student)->get($take)->assertForbidden();
    $this->post($submit, $answers)->assertForbidden();
    $this->get(route('student.learn.course', $course))->assertOk()->assertDontSee($take, false);

    $quiz->update(['is_published' => true]);
    $lesson->update(['is_published' => false]);
    $this->get($take)->assertForbidden();
    $this->post($submit, $answers)->assertForbidden();
    expect(QuizResult::count())->toBe(0);

    $lesson->update(['is_published' => true]);
    $this->actingAs(pathwiseUser('student'))->get($take)->assertForbidden();
    $this->actingAs($student)->get($take)->assertOk()->assertSee($question->question);
    $this->get(route('student.learn.course', $course))->assertOk()->assertSee($take, false);
    $this->post($submit, $answers)->assertRedirect(route('student.learn.course', $course));
    expect((float) QuizResult::sole()->percentage)->toBe(100.0);

    $this->actingAs($teacher)->get(route('teacher.quiz.builder', $lesson))->assertOk()
        ->assertDontSee('Save Changes')->assertDontSee('Return to Draft');
    $this->post(route('teacher.quiz.save', $lesson), ['intent' => 'unpublish'])->assertForbidden();
});

test('student quiz access rechecks the publication state after route binding', function (string $action) {
    $teacher = pathwiseApprovedTeacher();
    $student = pathwiseUser('student');
    $lesson = quizLessonFor($teacher, 'published');
    $quiz = savedQuizFor($lesson);
    $quiz->update(['time_limit_minutes' => null]);
    $question = $quiz->questions()->create(validQuestion());
    Enrollment::create(['course_id' => $quiz->course_id, 'student_id' => $student->id,
        'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 0]);

    $changed = false;
    Quiz::retrieved(function (Quiz $boundQuiz) use ($quiz, &$changed) {
        if (! $changed && $boundQuiz->id === $quiz->id) {
            $changed = true;
            Quiz::whereKey($quiz->id)->update(['is_published' => false]);
        }
    });

    $this->actingAs($student);
    $response = $action === 'take'
        ? $this->get(route('student.quiz.take', $quiz))
        : $this->post(route('student.quiz.submit', $quiz), ['question_'.$question->id => 'B']);
    $response->assertForbidden();
    expect($changed)->toBeTrue()->and(QuizResult::count())->toBe(0);
})->with(['take', 'submit']);

/*
| Add Question button (below the Add a Question form). It saves through the
| same Save Changes action, but the new question is required.
*/

test('the Add a Question form has its own Add Question button after Save Changes', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);
    $this->actingAs($teacher);

    $view = $this->get(route('teacher.quiz.builder', $lesson))->assertOk()
        ->assertSee('Complete the question, then click Add Question or Save Changes.');
    $document = new DOMDocument();
    $document->loadHTML($view->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $buttons = (new DOMXPath($document))->query('//button[@form="quiz-edit-form" and @name="intent"]');
    $values = array_map(fn ($button) => $button->getAttribute('value'), iterator_to_array($buttons));

    expect($values[0])->toBe('save')
        ->and($values)->toContain('add_question')
        ->and(trim($buttons->item(array_search('add_question', $values, true))->textContent))->toBe('Add Question');
});

test('Add Question saves the new question, lists it and clears the form', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);
    $quiz = savedQuizFor($lesson);
    $first = $quiz->questions()->create(validQuestion(['question' => 'First question?']));
    $this->actingAs($teacher);

    $this->post(route('teacher.quiz.save', $lesson), quizBuilderSettings($this, $lesson, [
        'intent' => 'add_question',
        'questions' => [$first->id => validQuestion(['question' => 'First question?'])],
        'new_question' => validQuestion(['question' => 'Which tag creates a hyperlink?', 'option_b' => '<a>']),
    ]))
        ->assertRedirect(route('teacher.quiz.builder', $lesson).'#add-question-actions')
        ->assertSessionHas('question_added', 'Question added.')
        ->assertSessionHas('quiz_saved', true)
        ->assertSessionMissing('success');

    expect($quiz->questions()->count())->toBe(2)
        ->and($quiz->questions()->latest('id')->first()->question)->toBe('Which tag creates a hyperlink?')
        ->and((bool) $quiz->fresh()->is_published)->toBeTrue(); // publication is unchanged

    $page = $this->get(route('teacher.quiz.builder', $lesson))->assertOk()
        ->assertSee('Question added.')->assertSee('Which tag creates a hyperlink?');
    $document = new DOMDocument();
    $document->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $dom = new DOMXPath($document);
    expect($dom->query('//textarea[starts-with(@name, "questions[")]')->length)->toBe(2)
        ->and(trim($dom->query('//textarea[@name="new_question[question]"]')->item(0)->textContent))->toBe('')
        ->and($dom->query('//input[@name="new_question[option_a]"]')->item(0)->getAttribute('value'))->toBe('')
        // the form is closed again, with "+ Add Question" to reopen it
        ->and($dom->query('//section[@id="new-question-form" and @hidden]')->length)->toBe(1)
        ->and($dom->query('//button[@data-add-question-open and not(@hidden)]')->length)->toBe(1);
});

/*
| Validation errors are checked on the page the redirect leads to (as in the
| browser). Session assertions between two requests empty the error bag when
| sessions use JSON serialization, so these tests follow the redirect instead.
*/
function saveQuizFollowingRedirects($test, Lesson $lesson, array $overrides)
{
    // Load the builder (for the revision) first: followingRedirects() applies to the next request only.
    $data = quizBuilderSettings($test, $lesson, $overrides);

    return $test->from(route('teacher.quiz.builder', $lesson))->followingRedirects()
        ->post(route('teacher.quiz.save', $lesson), $data);
}

function builderDom($response): DOMXPath
{
    $document = new DOMDocument();
    $document->loadHTML($response->assertOk()->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);

    return new DOMXPath($document);
}

test('Add Question requires the question, options A and B, the correct answer and points, shown inline', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);
    $quiz = savedQuizFor($lesson);
    $this->actingAs($teacher);
    $builder = route('teacher.quiz.builder', $lesson);

    $page = saveQuizFollowingRedirects($this, $lesson, [
        'intent' => 'add_question',
        'title' => 'Changed title',
        'new_question' => ['question' => '', 'option_a' => '', 'option_b' => '', 'option_c' => '',
            'option_d' => '', 'correct_answer' => '', 'points' => ''],
    ]);
    $dom = builderDom($page);
    $inline = fn (string $field) => trim($dom->query('//*[@id="new-question-'.$field.'-error"]')->item(0)?->textContent ?? '');

    expect($dom->query('//section[@id="new-question-form" and @data-add-question-errors and not(@hidden)]')->length)->toBe(1)
        ->and($dom->query('//*[@name="new_question[question]" and @aria-invalid="true"]')->length)->toBe(1)
        ->and($inline('question'))->toBe('Enter the question.')
        ->and($inline('option-a'))->toBe('Enter option A.')
        ->and($inline('option-b'))->toBe('Enter option B.')
        ->and($inline('correct-answer'))->toBe('Choose the correct answer.')
        ->and($inline('points'))->toBe('Enter the points for this question.')
        ->and($quiz->questions()->count())->toBe(0)
        ->and($quiz->fresh()->title)->toBe('Web Basics Quiz'); // nothing saved
});

test('Add Question refuses a correct answer whose option is empty, inline', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);
    $quiz = savedQuizFor($lesson);
    $this->actingAs($teacher);
    $builder = route('teacher.quiz.builder', $lesson);

    $dom = builderDom(saveQuizFollowingRedirects($this, $lesson, [
        'intent' => 'add_question',
        'new_question' => validQuestion(['option_c' => '', 'correct_answer' => 'C']),
    ]));

    expect(trim($dom->query('//*[@id="new-question-correct-answer-error"]')->item(0)?->textContent ?? ''))
        ->toBe('Fill in option C for the selected correct answer.')
        ->and($quiz->questions()->count())->toBe(0);
});

test('Save Changes behaves as before: optional new question, errors only in the summary', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);
    $quiz = savedQuizFor($lesson);
    $quiz->update(['is_published' => false]);
    $this->actingAs($teacher);
    $builder = route('teacher.quiz.builder', $lesson);

    // An empty Add a Question form is ignored by Save Changes.
    $this->post(route('teacher.quiz.save', $lesson), quizBuilderSettings($this, $lesson, [
        'intent' => 'save',
        'new_question' => ['question' => '', 'option_a' => '', 'option_b' => '', 'correct_answer' => '', 'points' => '1'],
    ]))->assertRedirect($builder)->assertSessionHasNoErrors()->assertSessionMissing('question_added');
    expect($quiz->questions()->count())->toBe(0);

    // Case-008: the same validation message as before, not shown inline.
    $page = saveQuizFollowingRedirects($this, $lesson, [
        'intent' => 'save',
        'new_question' => validQuestion(['option_c' => '', 'option_d' => '', 'correct_answer' => 'C']),
    ]);
    $page->assertSee('Fill in option C for the selected correct answer.');
    $dom = builderDom($page);
    expect($dom->query('//*[@data-add-question-errors]')->length)->toBe(0)
        ->and($dom->query('//*[@id="new-question-correct-answer-error"]')->length)->toBe(0)
        ->and($quiz->questions()->count())->toBe(0);

    // Save Changes still adds a filled-in question (Case-006).
    $this->post(route('teacher.quiz.save', $lesson), quizBuilderSettings($this, $lesson, [
        'intent' => 'save',
        'new_question' => validQuestion(['question' => 'Which tag creates a hyperlink?']),
    ]))->assertRedirect($builder)->assertSessionHas('quiz_saved', true)->assertSessionMissing('question_added');
    expect($quiz->questions()->sole()->question)->toBe('Which tag creates a hyperlink?');
});

test('the Add a Question form is open for a quiz without questions and closed behind "+ Add Question" otherwise', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);
    $this->actingAs($teacher);
    $dom = function () use ($lesson) {
        $document = new DOMDocument();
        $document->loadHTML($this->get(route('teacher.quiz.builder', $lesson))->assertOk()->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    };

    // No quiz yet, then a saved quiz with no questions: open by default.
    foreach ([null, savedQuizFor($lesson)] as $quiz) {
        $page = $dom();
        expect($page->query('//section[@id="new-question-form" and not(@hidden)]')->length)->toBe(1)
            ->and($page->query('//button[@data-add-question-open and @hidden]')->length)->toBe(1)
            ->and($page->query('//section[@id="new-question-form"]//button[@data-add-question-cancel]')->length)->toBe(1)
            ->and(trim($page->query('//section[@id="new-question-form"]//button[@value="add_question"]')->item(0)->textContent))->toBe('Add Question');
    }

    // With a question: closed, and "+ Add Question" is shown.
    $quiz->questions()->create(validQuestion());
    $page = $dom();
    expect($page->query('//section[@id="new-question-form" and @hidden]')->length)->toBe(1)
        ->and(trim($page->query('//button[@data-add-question-open and not(@hidden)]')->item(0)->textContent))->toBe('+ Add Question');
});

test('Save Changes with the Add a Question form empty or hidden creates no blank question', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);
    $quiz = savedQuizFor($lesson);
    $first = $quiz->questions()->create(validQuestion());
    $this->actingAs($teacher);
    $existing = ['questions' => [$first->id => validQuestion()]];

    // Hidden form: its fields are disabled, so nothing named new_question is sent.
    $this->post(route('teacher.quiz.save', $lesson), quizBuilderSettings($this, $lesson, $existing + ['intent' => 'save']))
        ->assertSessionHasNoErrors()->assertSessionHas('quiz_saved', true);
    // Open but empty (default points 1).
    $this->post(route('teacher.quiz.save', $lesson), quizBuilderSettings($this, $lesson, $existing + [
        'intent' => 'save',
        'new_question' => ['question' => '', 'option_a' => '', 'option_b' => '', 'option_c' => '',
            'option_d' => '', 'correct_answer' => '', 'points' => '1'],
    ]))->assertSessionHasNoErrors();

    expect($quiz->questions()->count())->toBe(1);
});

test('the Add a Question form stays open with the typed input after a validation error', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = quizLessonFor($teacher);
    $quiz = savedQuizFor($lesson);
    $first = $quiz->questions()->create(validQuestion());
    $this->actingAs($teacher);
    $builder = route('teacher.quiz.builder', $lesson);

    $dom = builderDom(saveQuizFollowingRedirects($this, $lesson, [
        'intent' => 'add_question',
        'questions' => [$first->id => validQuestion()],
        'new_question' => ['question' => 'Half-written question?', 'option_a' => 'yes', 'option_b' => '',
            'correct_answer' => '', 'points' => '1'],
    ]));
    expect($dom->query('//section[@id="new-question-form" and not(@hidden)]')->length)->toBe(1)
        ->and(trim($dom->query('//textarea[@name="new_question[question]"]')->item(0)->textContent))->toBe('Half-written question?')
        ->and(trim($dom->query('//*[@id="new-question-option-b-error"]')->item(0)->textContent))->toBe('Enter option B.')
        ->and($quiz->questions()->count())->toBe(1);
});
