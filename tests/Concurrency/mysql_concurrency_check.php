<?php

/*
|--------------------------------------------------------------------------
| MySQL concurrency check for quiz attempts (NOT part of the Pest suite)
|--------------------------------------------------------------------------
|
| Real parallel PHP processes against a THROWAWAY local MySQL database, to
| check what the SQLite feature tests cannot: that row locks and unique
| indexes keep one attempt = one result when requests truly overlap.
|
| Run it with tests/Concurrency/run-mysql-concurrency-check.sh, which
| creates the throwaway database, migrates it, starts the workers at the
| same instant, verifies the counts and drops the database again.
|
| Safety: refuses to run unless the connection is MySQL on 127.0.0.1 or
| localhost and the database name ends with "_concurrency_test".
|
| Modes:
|   php mysql_concurrency_check.php setup
|   php mysql_concurrency_check.php worker <scenario> <startAtMicrotime> <workerNo>
|   php mysql_concurrency_check.php verify <workers>
|
| Workers call App\Support\QuizAttempts directly (the same locks and checks
| as the HTTP actions) without the after-attempt hooks, so nothing calls an
| external service.
*/

use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\QuizResult;
use App\Models\User;
use App\Support\QuizAttempts;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = DB::connection();
$database = (string) $connection->getDatabaseName();
$host = (string) config('database.connections.'.$connection->getName().'.host');

if ($connection->getDriverName() !== 'mysql'
    || ! str_ends_with($database, '_concurrency_test')
    || ! in_array($host, ['127.0.0.1', 'localhost'], true)
    || app()->environment('production')) {
    fwrite(STDERR, "Refusing to run: needs local MySQL and a database named *_concurrency_test (got {$connection->getDriverName()} {$host}/{$database}).\n");
    exit(2);
}

$fixturesFile = sys_get_temp_dir().'/pathwise_concurrency_fixtures.json';
$mode = $argv[1] ?? '';

/** Fixture quiz names => [time limit, max attempts]. */
const QUIZZES = [
    'start_race' => [10, null],     // A: simultaneous opens of a timed quiz
    'finalize_race' => [10, null],  // B: submit vs timeout vs resubmit on one attempt
    'untimed_limit' => [null, 3],   // C: untimed, limit 3, distinct tokens
    'untimed_dup' => [null, null],  // D: untimed, one token sent by every worker
    'timed_limit' => [10, 2],       // E: timed, limit 2, start+submit loops
];

if ($mode === 'setup') {
    // Same fixtures as the Pest helpers (tests/Pest.php).
    $teacher = User::factory()->create(['email' => 'teacher@concurrency.test']);
    $student = User::factory()->create(['email' => 'student@concurrency.test']);
    $category = CourseCategory::firstOrCreate(['name' => 'Information Technology'], ['is_active' => true]);

    $courseId = Course::create([
        'teacher_id' => $teacher->id, 'category_id' => $category->id, 'title' => 'Concurrency Course',
        'description' => 'x', 'difficulty_level' => 'beginner', 'price' => 0, 'status' => 'published',
        'estimated_hours' => 1, 'certificate_available' => false,
    ])->id;
    Enrollment::create(['student_id' => $student->id, 'course_id' => $courseId, 'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 0]);

    $ids = ['student' => $student->id];
    foreach (QUIZZES as $name => [$minutes, $limit]) {
        $quiz = Quiz::create([
            'course_id' => $courseId, 'title' => $name, 'passing_score' => 50, 'is_published' => true,
            'time_limit_minutes' => $minutes, 'max_attempts' => $limit, 'grading_method' => 'highest',
        ]);
        QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Q?', 'option_a' => 'a', 'option_b' => 'b', 'correct_answer' => 'A', 'points' => 1]);
        $ids[$name] = $quiz->id;
    }

    // B needs one open attempt that every worker then tries to finalize.
    [, $attempt] = QuizAttempts::startOrResume(Quiz::find($ids['finalize_race']), $student->id);
    $ids['finalize_attempt'] = $attempt->id;
    $ids['dup_token'] = str()->random(40);

    file_put_contents($fixturesFile, json_encode($ids));
    echo "setup ok\n";
    exit(0);
}

$ids = json_decode((string) file_get_contents($fixturesFile), true);
$studentId = (int) $ids['student'];

if ($mode === 'worker') {
    [, , $scenario, $startAt, $workerNo] = $argv + [null, null, '', '0', '0'];
    $quiz = fn (string $name) => Quiz::with('questions')->find($ids[$name]);

    // Start every worker at the same instant.
    while (microtime(true) < (float) $startAt) {
        usleep(200);
    }

    $out = match ($scenario) {
        'start_race' => (function () use ($quiz, $studentId) {
            [$state, $attempt] = QuizAttempts::startOrResume($quiz('start_race'), $studentId);

            return $state.':'.$attempt?->attempt_token;
        })(),
        'finalize_race' => (function () use ($quiz, $studentId, $ids, $workerNo) {
            $q = $quiz('finalize_race');
            $attempt = QuizAttempt::find($ids['finalize_attempt']);
            // Even workers = the student's submission; odd = a timeout.
            $submitted = ((int) $workerNo) % 2 === 0;

            return QuizAttempts::finalize(
                $q,
                $studentId,
                $submitted ? QuizAttempts::score($q, [$q->questions[0]->id => 'A']) : QuizAttempts::zero($q),
                $attempt->attempt_token,
                $submitted ? QuizResult::COMPLETION_SUBMITTED : QuizResult::COMPLETION_TIMEOUT_ZERO,
                $attempt->id,
            )[0];
        })(),
        'untimed_limit' => QuizAttempts::finalize($quiz('untimed_limit'), $studentId, QuizAttempts::zero($quiz('untimed_limit')), str()->random(40), QuizResult::COMPLETION_SUBMITTED)[0],
        'untimed_dup' => QuizAttempts::finalize($quiz('untimed_dup'), $studentId, QuizAttempts::zero($quiz('untimed_dup')), $ids['dup_token'], QuizResult::COMPLETION_SUBMITTED)[0],
        'timed_limit' => (function () use ($quiz, $studentId) {
            $log = [];
            for ($round = 0; $round < 3; $round++) {
                $q = $quiz('timed_limit');
                [$state, $attempt] = QuizAttempts::startOrResume($q, $studentId);
                if ($state !== 'open') {
                    $log[] = $state;
                    break;
                }
                $log[] = QuizAttempts::finalize($q, $studentId, QuizAttempts::zero($q), $attempt->attempt_token, QuizResult::COMPLETION_SUBMITTED, $attempt->id)[0];
            }

            return implode(',', $log);
        })(),
        default => 'unknown scenario',
    };

    echo $scenario.' worker '.$workerNo.': '.$out."\n";
    exit(0);
}

if ($mode === 'verify') {
    $checks = [
        'A start_race: exactly 1 attempt row' => QuizAttempt::where('quiz_id', $ids['start_race'])->count() === 1,
        'A start_race: 1 open attempt, 0 results' => QuizAttempt::where('quiz_id', $ids['start_race'])->where('status', 'in_progress')->count() === 1
            && QuizResult::where('quiz_id', $ids['start_race'])->count() === 0,
        'B finalize_race: exactly 1 result' => QuizResult::where('quiz_id', $ids['finalize_race'])->count() === 1,
        'B finalize_race: attempt finalized once, linked to that result' => ($a = QuizAttempt::find($ids['finalize_attempt']))->status !== 'in_progress'
            && $a->open_key === null
            && $a->quiz_result_id === QuizResult::where('quiz_id', $ids['finalize_race'])->value('id'),
        'C untimed_limit: exactly 3 results (limit 3)' => QuizResult::where('quiz_id', $ids['untimed_limit'])->count() === 3,
        'C untimed_limit: attempt numbers 1,2,3' => QuizResult::where('quiz_id', $ids['untimed_limit'])->orderBy('attempt_number')->pluck('attempt_number')->all() === [1, 2, 3],
        'D untimed_dup: exactly 1 result for one token' => QuizResult::where('quiz_id', $ids['untimed_dup'])->count() === 1,
        'E timed_limit: exactly 2 results (limit 2)' => QuizResult::where('quiz_id', $ids['timed_limit'])->count() === 2,
        'E timed_limit: no open attempt left, 2 attempt rows' => QuizAttempt::where('quiz_id', $ids['timed_limit'])->where('status', 'in_progress')->count() === 0
            && QuizAttempt::where('quiz_id', $ids['timed_limit'])->count() === 2,
    ];

    $failed = 0;
    foreach ($checks as $label => $ok) {
        echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
        $failed += $ok ? 0 : 1;
    }

    @unlink($fixturesFile);
    echo $failed === 0 ? "ALL CHECKS PASSED\n" : "$failed CHECK(S) FAILED\n";
    exit($failed === 0 ? 0 : 1);
}

fwrite(STDERR, "Usage: setup | worker <scenario> <startAt> <n> | verify\n");
exit(2);
