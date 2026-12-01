<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Quiz;

/**
 * Audit trail for settings changes on a published quiz.
 *
 * Call snapshot() on the locked quiz row before it is changed, save the quiz,
 * then call record() inside the SAME database transaction. One AuditLog row
 * is written per setting whose value actually changed; if writing it fails,
 * the exception rolls the whole transaction back, settings included.
 *
 * "Published" means the quiz was published before this save, i.e. students
 * could already see it and its settings decided their grades. Saving a
 * draft quiz (including the save that first publishes it) writes nothing.
 *
 * Values are stored in a canonical, queryable form: "all" for every question
 * on one page, "unlimited" for no attempt limit, "none" for no time limit,
 * the grading method key (latest/highest/average/lowest), or the number.
 */
final class QuizSettingsAudit
{
    /** Quiz attribute => audit action. */
    public const SETTINGS = [
        'grading_method' => AuditLog::QUIZ_GRADING_METHOD_CHANGED,
        'max_attempts' => AuditLog::QUIZ_MAX_ATTEMPTS_CHANGED,
        'questions_per_page' => AuditLog::QUIZ_QUESTIONS_PER_PAGE_CHANGED,
        'passing_score' => AuditLog::QUIZ_PASSING_SCORE_CHANGED,
        'time_limit_minutes' => AuditLog::QUIZ_TIME_LIMIT_CHANGED,
        'timeout_behavior' => AuditLog::QUIZ_TIMEOUT_BEHAVIOR_CHANGED,
    ];

    /**
     * The stored settings and publication state, read before the change.
     *
     * @return array{published: bool, values: array<string, string>}
     */
    public static function snapshot(?Quiz $quiz): array
    {
        if ($quiz === null || ! $quiz->exists) {
            return ['published' => false, 'values' => []];
        }

        return [
            'published' => (bool) $quiz->getRawOriginal('is_published'),
            'values' => self::values($quiz, fn (string $attribute) => $quiz->getRawOriginal($attribute)),
        ];
    }

    /**
     * Writes one entry per changed setting. Must run inside the transaction
     * that saved the quiz.
     *
     * @param  array{published: bool, values: array<string, string>}  $before
     * @return int the number of entries written
     */
    public static function record(Quiz $quiz, array $before): int
    {
        if (! $before['published']) {
            return 0;
        }

        $after = self::values($quiz, fn (string $attribute) => $quiz->getAttribute($attribute));
        $written = 0;

        foreach (self::SETTINGS as $attribute => $action) {
            $old = $before['values'][$attribute];
            $new = $after[$attribute];

            if ($old !== $new) {
                AuditLog::recordQuizSetting($action, $quiz, $old, $new);
                $written++;
            }
        }

        return $written;
    }

    /** Readable form of a stored value, for the Audit Log page. */
    public static function label(string $action, string $value): string
    {
        return match ($action) {
            AuditLog::QUIZ_GRADING_METHOD_CHANGED => $value === Quiz::GRADING_LATEST
                ? 'Latest attempt (legacy)'
                : (QuizSettings::GRADING_METHODS[$value]['label'] ?? $value),
            AuditLog::QUIZ_MAX_ATTEMPTS_CHANGED => $value === 'unlimited' ? 'Unlimited' : $value,
            AuditLog::QUIZ_QUESTIONS_PER_PAGE_CHANGED => $value === 'all' ? 'All' : $value,
            AuditLog::QUIZ_PASSING_SCORE_CHANGED => $value.'%',
            AuditLog::QUIZ_TIME_LIMIT_CHANGED => $value === 'none' ? 'No time limit' : $value.' min',
            AuditLog::QUIZ_TIMEOUT_BEHAVIOR_CHANGED => QuizSettings::TIMEOUT_BEHAVIORS[$value]['label'] ?? $value,
            AuditLog::QUIZ_EXTRA_ATTEMPT_GRANTED => $value.' '.($value === '1' ? 'attempt' : 'attempts'),
            default => $value,
        };
    }

    /**
     * @param  callable(string): mixed  $read
     * @return array<string, string>
     */
    private static function values(Quiz $quiz, callable $read): array
    {
        $number = fn ($value, string $empty) => (int) $value > 0 ? (string) (int) $value : $empty;
        $grading = (string) $read('grading_method');
        $known = [Quiz::GRADING_LATEST, Quiz::GRADING_HIGHEST, Quiz::GRADING_AVERAGE, Quiz::GRADING_LOWEST];

        return [
            'grading_method' => in_array($grading, $known, true) ? $grading : Quiz::GRADING_LATEST,
            'max_attempts' => $number($read('max_attempts'), 'unlimited'),
            'questions_per_page' => $number($read('questions_per_page'), 'all'),
            'passing_score' => (string) (int) $read('passing_score'),
            'time_limit_minutes' => $number($read('time_limit_minutes'), 'none'),
            // NULL only on a quiz not yet saved: the column default applies.
            'timeout_behavior' => (string) $read('timeout_behavior') === Quiz::TIMEOUT_ZERO ? Quiz::TIMEOUT_ZERO : Quiz::TIMEOUT_AUTO_SUBMIT,
        ];
    }
}
