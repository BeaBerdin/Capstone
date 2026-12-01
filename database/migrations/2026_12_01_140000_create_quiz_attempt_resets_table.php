<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Reset quiz attempts (teacher Quiz Results page).
|
| A reset NEVER deletes a quiz result. Each reset is one quiz_attempt_resets
| row (quiz, one student or all who had not passed, who, reason, counts);
| the attempts it reset point to it through quiz_results.reset_id, and the
| extra-attempt grants it cleared through quiz_attempt_grants.reset_id.
| Rows with a reset_id stay in the history and reports but no longer count
| toward the attempt limit or the grade.
|
| Also an index on quiz_results (student_id, quiz_id), so locking one
| student's results never locks another student's rows.
|
| ADDITIVE ONLY: a new table, two nullable columns and an index. Existing rows keep
| reset_id NULL, so every existing attempt and grant counts exactly as before.
*/

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('quiz_attempt_resets')) {
            Schema::create('quiz_attempt_resets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('quiz_id')->constrained('quizzes')->cascadeOnDelete();
                // The student for a one-student reset; NULL for "all students".
                $table->foreignId('student_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('scope', 10); // student | all
                $table->foreignId('reset_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('reason', 500)->nullable();
                $table->unsignedInteger('students_reset')->default(0);
                $table->unsignedInteger('attempts_reset')->default(0);
                $table->timestamps();

                $table->index('quiz_id', 'quiz_attempt_resets_quiz_index');
            });
        }

        if (! Schema::hasColumn('quiz_results', 'reset_id')) {
            Schema::table('quiz_results', function (Blueprint $table) {
                $table->foreignId('reset_id')->nullable()->after('completion_type')
                    ->constrained('quiz_attempt_resets')->nullOnDelete();
            });
        }

        // Row locks on one student's results for a quiz (QuizAttempts,
        // QuizAttemptResets) then touch only that student's rows.
        if (! Schema::hasIndex('quiz_results', 'quiz_results_student_quiz_index')) {
            Schema::table('quiz_results', function (Blueprint $table) {
                $table->index(['student_id', 'quiz_id'], 'quiz_results_student_quiz_index');
            });
        }

        if (! Schema::hasColumn('quiz_attempt_grants', 'reset_id')) {
            Schema::table('quiz_attempt_grants', function (Blueprint $table) {
                $table->foreignId('reset_id')->nullable()->after('reason')
                    ->constrained('quiz_attempt_resets')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('quiz_results', 'quiz_results_student_quiz_index')) {
            // MySQL dropped the student_id foreign key's own index when the
            // composite one could serve it: give it back first.
            if (! Schema::hasIndex('quiz_results', ['student_id'])) {
                Schema::table('quiz_results', function (Blueprint $table) {
                    $table->index('student_id', 'quiz_results_student_id_foreign');
                });
            }

            Schema::table('quiz_results', function (Blueprint $table) {
                $table->dropIndex('quiz_results_student_quiz_index');
            });
        }

        foreach (['quiz_attempt_grants', 'quiz_results'] as $tableName) {
            if (Schema::hasColumn($tableName, 'reset_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropConstrainedForeignId('reset_id');
                });
            }
        }

        Schema::dropIfExists('quiz_attempt_resets');
    }
};
