<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Published quiz settings audit trail (reuses the existing audit_logs table).
|
| A change to a published quiz's settings is one audit_logs row: actor_id
| (who), quiz_id (which quiz), action (which setting, e.g.
| quiz.grading_method_changed), old_value -> new_value, created_at (when).
|
| ADDITIVE ONLY: one nullable column and its index. No existing row changes.
| quiz_id is deliberately not a foreign key: the entry keeps the quiz id even
| if the quiz is later deleted, so the trail is never emptied.
*/

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('audit_logs', 'quiz_id')) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('quiz_id')->nullable()->after('target_user_id');
            $table->index('quiz_id', 'audit_logs_quiz_id_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('audit_logs', 'quiz_id')) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex('audit_logs_quiz_id_index');
            $table->dropColumn('quiz_id');
        });
    }
};
