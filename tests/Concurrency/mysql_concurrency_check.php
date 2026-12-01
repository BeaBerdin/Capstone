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
|
| F reset_race: students starting and submitting a timed quiz (limit 2)
| while teachers reset one student and reset all students at the same
| time (App\Support\QuizAttemptResets). Any exception (e.g. a deadlock that
| survived the retries) is written to the errors file and fails verify.
*/

use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\AuditLog;
use App\Models\QuizAttempt;
use App\Models\QuizAttemptReset;
use App\Models\QuizQuestion;
use App\Models\QuizResult;
use App\Models\User;
use App\Support\QuizAttemptResets;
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
$errorsFile = sys_get_temp_dir().'/pathwise_concurrency_errors.log';
$mode = $argv[1] ?? '';

/** Fixture quiz names => [time limit, max attempts]. */
const QUIZZES = [
    'start_race' => [10, null],     // A: simultaneous opens of a timed quiz
    'finalize_race' => [10, null],  // B: submit vs timeout vs resubmit on one attempt
    'untimed_limit' => [null, 3],   // C: untimed, limit 3, distinct tokens
    'untimed_dup' => [null, null],  // D: untimed, one token sent by every worker
    'timed_limit' => [10, 2],       // E: timed, limit 2, start+submit loops
    'reset_race' => [10, 2],        // F: start/submit vs reset one vs reset all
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

    $student2 = User::factory()->create(['email' => 'student2@concurrency.test']);
    Enrollment::create(['student_id' => $student2->id, 'course_id' => $courseId, 'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 0]);

    $ids = ['student' => $student->id, 'student2' => $student2->id, 'teacher' => $teacher->id];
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

    // F: both students start with both attempts used (failed).
    $resetQuiz = Quiz::with('questions')->find($ids['reset_race']);
    foreach ([$student->id, $student2->id] as $sid) {
        foreach ([1, 2] as $n) {
            QuizAttempts::finalize($resetQuiz, $sid, QuizAttempts::zero($resetQuiz), str()->random(40), QuizResult::COMPLETION_SUBMITTED);
        }
    }
    @unlink($errorsFile);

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
        'reset_race' => (function () use ($quiz, $ids, $workerNo, $errorsFile) {
            try {
                $q = $quiz('reset_race');
                $teacher = User::find($ids['teacher']);
                $sid = ((int) $workerNo) % 2 === 0 ? (int) $ids['student'] : (int) $ids['student2'];

                return match (((int) $workerNo) % 3) {
                    // A teacher resets one student.
                    1 => 'reset_student:'.QuizAttemptResets::resetStudent($q, User::find($sid), $teacher, 'race '.$workerNo)[0],
                    // A teacher resets everyone who has not passed.
                    2 => 'reset_all:'.implode('/', QuizAttemptResets::resetAll($q, $teacher, 'race '.$workerNo)),
                    // The student starts and submits (failing) up to 3 times.
                    default => (function () use ($q, $sid) {
                        $log = [];
                        for ($round = 0; $round < 3; $round++) {
                            [$state, $attempt] = QuizAttempts::startOrResume($q, $sid);
                            if ($state !== 'open') {
                                $log[] = $state;
                                break;
                            }
                            $log[] = QuizAttempts::finalize($q, $sid, QuizAttempts::zero($q), $attempt->attempt_token, QuizResult::COMPLETION_SUBMITTED, $attempt->id)[0];
                        }

                        return implode(',', $log);
                    })(),
                };
            } catch (Throwable $e) {
                file_put_contents($errorsFile, 'worker '.$workerNo.': '.get_class($e).': '.$e->getMessage()."\n", FILE_APPEND);

                return 'ERROR '.$e->getMessage();
            }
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
        'F reset_race: no worker failed (no deadlock, no error)' => ! file_exists($errorsFile) || trim((string) file_get_contents($errorsFile)) === '',
        'F reset_race: each student has at most 2 counted attempts' => collect([$ids['student'], $ids['student2']])->every(
            fn ($sid) => QuizResult::where('quiz_id', $ids['reset_race'])->where('student_id', $sid)->whereNull('reset_id')->count() <= 2),
        'F reset_race: no results deleted (>= 4 rows), every reset attempt points to a reset' => QuizResult::where('quiz_id', $ids['reset_race'])->count() >= 4
            && QuizResult::where('quiz_id', $ids['reset_race'])->whereNotNull('reset_id')
                ->whereNotIn('reset_id', QuizAttemptReset::pluck('id'))->count() === 0,
        'F reset_race: reset counts match the rows marked' => (int) QuizAttemptReset::where('quiz_id', $ids['reset_race'])->sum('attempts_reset')
            === QuizResult::where('quiz_id', $ids['reset_race'])->whereNotNull('reset_id')->count(),
        'F reset_race: one Audit Log entry per reset' => QuizAttemptReset::where('quiz_id', $ids['reset_race'])->count()
            === AuditLog::where('action', AuditLog::QUIZ_ATTEMPTS_RESET)->where('quiz_id', $ids['reset_race'])->count(),
        'F reset_race: no open attempt left' => QuizAttempt::where('quiz_id', $ids['reset_race'])->where('status', 'in_progress')->count() === 0,
        'F reset_race: at least one reset happened' => QuizAttemptReset::where('quiz_id', $ids['reset_race'])->exists(),
    ];
    if (file_exists($errorsFile) && trim((string) file_get_contents($errorsFile)) !== '') {
        echo file_get_contents($errorsFile);
    }

    $failed = 0;
    foreach ($checks as $label => $ok) {
        echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
        $failed += $ok ? 0 : 1;
    }

    @unlink($fixturesFile);
    @unlink($errorsFile);
    echo $failed === 0 ? "ALL CHECKS PASSED\n" : "$failed CHECK(S) FAILED\n";
    exit($failed === 0 ? 0 : 1);
}

fwrite(STDERR, "Usage: setup | worker <scenario> <startAt> <n> | verify\n");
exit(2);
