<?php

namespace App\Console\Commands;

use App\Support\QuizAttempts;
use Illuminate\Console\Command;

/**
 * Finalizes timed quiz attempts whose time (plus the 30-second grace period)
 * ran out while the student was away: the saved answers are graded, or 0% is
 * recorded, per the quiz's "When time runs out" setting.
 *
 * Scheduled every minute in routes/console.php. The same finalization also
 * runs whenever the student opens the quiz or the course, so nothing depends
 * on the scheduler; it only makes grades current sooner.
 */
class FinalizeExpiredQuizAttempts extends Command
{
    protected $signature = 'quiz-attempts:finalize-expired';

    protected $description = 'Finalize timed quiz attempts whose time ran out';

    public function handle(): int
    {
        $finalized = QuizAttempts::finalizeExpired();

        $this->info($finalized.' expired quiz '.($finalized === 1 ? 'attempt' : 'attempts').' finalized.');

        return self::SUCCESS;
    }
}
