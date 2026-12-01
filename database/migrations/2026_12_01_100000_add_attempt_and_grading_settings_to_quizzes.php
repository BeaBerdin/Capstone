<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quiz Builder settings (oral defense, Nov 28, 2026): questions per page,
 * maximum attempts and grading method.
 *
 * Existing quizzes keep their exact behavior:
 * - questions_per_page NULL = all questions on one page;
 * - max_attempts NULL = unlimited attempts;
 * - grading_method 'latest' = graded by the latest attempt (the hidden
 *   legacy mode; the builders offer only highest, average and lowest).
 *
 * quiz_results.attempt_token identifies one opened attempt, so finalizing
 * the same attempt twice (double submit, or a future timeout handler racing
 * a manual submit) can never count as two attempts. Old results keep NULL.
 */
return new class extends Migration
{
    private const TOKEN_INDEX = 'quiz_results_attempt_token_student_quiz_unique';

    public function up(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            if (! Schema::hasColumn('quizzes', 'questions_per_page')) {
                $table->unsignedTinyInteger('questions_per_page')->nullable()->after('time_limit_minutes');
            }

            if (! Schema::hasColumn('quizzes', 'max_attempts')) {
                $table->unsignedTinyInteger('max_attempts')->nullable()->after('questions_per_page');
            }

            if (! Schema::hasColumn('quizzes', 'grading_method')) {
                $table->string('grading_method', 10)->default('latest')->after('max_attempts');
            }
        });

        // Every quiz that existed before this migration keeps latest-attempt grading.
        DB::table('quizzes')
            ->whereNull('grading_method')
            ->orWhere('grading_method', '')
            ->update(['grading_method' => 'latest']);

        if (! Schema::hasColumn('quiz_results', 'attempt_token')) {
            Schema::table('quiz_results', function (Blueprint $table) {
                $table->string('attempt_token', 64)->nullable()->after('attempt_number');
                // Token first, so MySQL never adopts this index for the student_id or
                // quiz_id foreign keys (that would block dropping it on rollback).
                $table->unique(['attempt_token', 'student_id', 'quiz_id'], self::TOKEN_INDEX);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('quiz_results', 'attempt_token')) {
            Schema::table('quiz_results', function (Blueprint $table) {
                $table->dropUnique(self::TOKEN_INDEX);
                $table->dropColumn('attempt_token');
            });
        }

        Schema::table('quizzes', function (Blueprint $table) {
            foreach (['grading_method', 'max_attempts', 'questions_per_page'] as $column) {
                if (Schema::hasColumn('quizzes', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
