<?php

namespace App\Models;

use App\Models\Concerns\HasCourseAndOptionalLesson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Quiz extends Model
{
    use HasCourseAndOptionalLesson;

    /**
     * Hidden legacy grading: the latest attempt decides the grade. Every quiz
     * created before grading methods existed keeps it until a teacher or
     * administrator chooses Highest, Average or Lowest in a builder.
     */
    public const GRADING_LATEST = 'latest';

    public const GRADING_HIGHEST = 'highest';

    public const GRADING_AVERAGE = 'average';

    public const GRADING_LOWEST = 'lowest';

    /** When time runs out on a timed attempt: grade the saved answers. */
    public const TIMEOUT_AUTO_SUBMIT = 'auto_submit';

    /** When time runs out on a timed attempt: record 0%. */
    public const TIMEOUT_ZERO = 'zero';

    protected $fillable = [
        'course_id',
        'lesson_id',
        'title',
        'description',
        'passing_score',
        'time_limit_minutes',
        'questions_per_page',
        'max_attempts',
        'grading_method',
        'timeout_behavior',
        'is_published',
    ];

    protected function casts(): array
    {
        return [
            'questions_per_page' => 'integer',
            'max_attempts' => 'integer',
        ];
    }

    /**
     * The grading method in effect. Anything not recognised (including a
     * missing value) is treated as the legacy latest-attempt grading.
     */
    public function gradingMethod(): string
    {
        $method = strtolower(trim((string) $this->grading_method));

        return in_array($method, [self::GRADING_HIGHEST, self::GRADING_AVERAGE, self::GRADING_LOWEST], true)
            ? $method
            : self::GRADING_LATEST;
    }

    public function usesLegacyGrading(): bool
    {
        return $this->gradingMethod() === self::GRADING_LATEST;
    }

    /**
     * Hidden legacy "All": every question on one page. Kept by quizzes saved
     * before the builders offered only 1, 5 or 10 per page.
     */
    public function usesLegacyQuestionsPerPage(): bool
    {
        return (int) $this->questions_per_page <= 0;
    }

    /** auto_submit (the default, also for every older quiz) or zero. */
    public function timeoutBehavior(): string
    {
        return $this->timeout_behavior === self::TIMEOUT_ZERO ? self::TIMEOUT_ZERO : self::TIMEOUT_AUTO_SUBMIT;
    }

    /** The time limit in minutes, or null for an untimed quiz. */
    public function timeLimitMinutes(): ?int
    {
        $minutes = (int) $this->time_limit_minutes;

        return $minutes > 0 ? $minutes : null;
    }

    /** The attempt limit, or null when attempts are unlimited. */
    public function attemptLimit(): ?int
    {
        $limit = (int) $this->max_attempts;

        return $limit > 0 ? $limit : null;
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return HasMany<QuizQuestion, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(QuizQuestion::class);
    }

    /**
     * @return BelongsTo<Lesson, $this>
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }
}
