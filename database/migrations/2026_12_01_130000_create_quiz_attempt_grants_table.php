<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Extra quiz attempts granted to one student (Grant extra attempt).
|
| Each row is ONE extra attempt for one student on one quiz, granted by a
| teacher (or Admin / Super Admin). The student's attempt limit is the
| quiz's max_attempts plus their rows; the quiz itself and other students
| are not changed. Every grant is also written to the Audit Log.
|
| ADDITIVE ONLY: a new table. No existing row changes.
*/

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('quiz_attempt_grants')) {
            return;
        }

        Schema::create('quiz_attempt_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quiz_id')->constrained('quizzes')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500)->nullable();
            $table->timestamps();

            $table->index(['quiz_id', 'student_id'], 'quiz_attempt_grants_quiz_student_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quiz_attempt_grants');
    }
};
