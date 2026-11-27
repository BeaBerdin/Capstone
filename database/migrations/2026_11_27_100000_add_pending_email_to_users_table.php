<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Super Admin's email change waits here until the new address is
 * verified: the current email stays active (and verified) meanwhile, so the
 * Super Admin can never be locked out by a change. Additive and nullable:
 * existing users are unaffected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'pending_email')) {
                $table->string('pending_email')->nullable()->after('email');
            }

            if (! Schema::hasColumn('users', 'pending_email_requested_at')) {
                $table->timestamp('pending_email_requested_at')->nullable()->after('pending_email');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['pending_email_requested_at', 'pending_email'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
