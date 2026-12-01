<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Timed quiz attempts kept in the database (replaces the session timer).
|
| - quiz_attempts: one row per STARTED timed attempt. The start time, the
|   deadline and the timeout behavior are fixed when it starts; answers are
|   autosaved on it. A started attempt reserves an attempt slot and becomes
|   exactly one quiz_results row when it is finalized (submitted or timed
|   out). open_key is "student:quiz" only while the attempt is in progress
|   and unique, so a student can never have two open attempts on one quiz.
| - quizzes.timeout_behavior: what happens when time runs out
|   (auto_submit = grade the saved answers, zero = record 0%). Existing
|   quizzes get auto_submit.
| - quiz_results.completion_type: submitted / timeout_auto_submit /
|   timeout_zero. NULL on results saved before this change (= submitted).
|
| ADDITIVE ONLY: one new table and two new columns. No existing row is
| changed except that every existing quiz gets the auto_submit default.
| Untimed quizzes do not use quiz_attempts at all.
*/

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('quiz_attempts')) {
            Schema::create('quiz_attempts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('quiz_id')->constrained('quizzes')->cascadeOnDelete();
                $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();

                // Sent with the quiz page, the autosaves and the submission.
                $table->string('attempt_token', 40)->unique();

                // "student:quiz" while in progress, NULL once finalized.
                $table->string('open_key', 64)->nullable()->unique();

                // in_progress, submitted, timed_out
                $table->string('status', 16)->default('in_progress');

                // DATETIME (not TIMESTAMP): very long time limits stay in range.
                $table->dateTime('started_at');
                $table->dateTime('expires_at');
                $table->unsignedInteger('time_limit_minutes');
                $table->string('timeout_behavior', 16);

                // {"<question id>": "A".."D"} autosaved while in progress.
                $table->json('answers')->nullable();
                $table->dateTime('answers_saved_at')->nullable();

                $table->dateTime('finalized_at')->nullable();
                $table->foreignId('quiz_result_id')->nullable()->unique()
                    ->constrained('quiz_results')->nullOnDelete();

                $table->timestamps();

                $table->index(['student_id', 'quiz_id', 'status'], 'quiz_attempts_student_quiz_status_index');
                $table->index(['status', 'expires_at'], 'quiz_attempts_status_expires_index');
            });
        }

        if (! Schema::hasColumn('quizzes', 'timeout_behavior')) {
            Schema::table('quizzes', function (Blueprint $table) {
                $table->string('timeout_behavior', 16)->default('auto_submit')->after('grading_method');
            });

            DB::table('quizzes')
                ->whereNull('timeout_behavior')
                ->orWhere('timeout_behavior', '')
                ->update(['timeout_behavior' => 'auto_submit']);
        }

        if (! Schema::hasColumn('quiz_results', 'completion_type')) {
            Schema::table('quiz_results', function (Blueprint $table) {
                $table->string('completion_type', 20)->nullable()->after('attempt_token');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('quiz_attempts');

        if (Schema::hasColumn('quiz_results', 'completion_type')) {
            Schema::table('quiz_results', function (Blueprint $table) {
                $table->dropColumn('completion_type');
            });
        }

        if (Schema::hasColumn('quizzes', 'timeout_behavior')) {
            Schema::table('quizzes', function (Blueprint $table) {
                $table->dropColumn('timeout_behavior');
            });
        }
    }
};
