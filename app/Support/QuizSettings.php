<?php

namespace App\Support;

use App\Models\Quiz;
use Illuminate\Validation\Rule;

/**
 * Questions per page, maximum attempts and grading method: one definition
 * shared by the teacher Quiz Builder and the Admin/Super Admin quiz form, so
 * both builders offer the same options and validate them the same way.
 *
 * The hidden legacy "latest" grading is never offered and never accepted
 * from a builder. A legacy quiz keeps it until a visible choice is saved.
 */
final class QuizSettings
{
    /**
     * Questions per page a builder may choose. NULL ("All", every question
     * on one page) is a hidden legacy value: quizzes saved before the panel
     * revision keep it, but it is never offered or accepted from a builder.
     */
    public const QUESTIONS_PER_PAGE = [1, 5, 10];

    /** Preselected for a new quiz. */
    public const DEFAULT_QUESTIONS_PER_PAGE = 5;

    /** Highest allowed attempt limit (null = unlimited). */
    public const MAX_ATTEMPTS = 10;

    /** The grading methods a builder may choose, with their explanations. */
    public const GRADING_METHODS = [
        Quiz::GRADING_HIGHEST => [
            'label' => 'Highest',
            'description' => "Uses the student's highest score across submitted attempts.",
        ],
        Quiz::GRADING_AVERAGE => [
            'label' => 'Average',
            'description' => 'Uses the average score across submitted attempts.',
        ],
        Quiz::GRADING_LOWEST => [
            'label' => 'Lowest',
            'description' => "Uses the student's lowest score across submitted attempts.",
            'warning' => "One failed or timed-out attempt means the quiz can't be passed.",
        ],
    ];

    /** What happens when time runs out on a timed quiz. */
    public const TIMEOUT_BEHAVIORS = [
        Quiz::TIMEOUT_AUTO_SUBMIT => [
            'label' => 'Submit saved answers',
            'description' => "The student's saved answers are graded; unanswered questions score zero.",
        ],
        Quiz::TIMEOUT_ZERO => [
            'label' => 'Score zero',
            'description' => 'The attempt is recorded as 0%.',
        ],
    ];

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'questions_per_page' => ['required', 'integer', Rule::in(self::QUESTIONS_PER_PAGE)],
            'max_attempts' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_ATTEMPTS],
            'grading_method' => ['required', 'string', Rule::in(array_keys(self::GRADING_METHODS))],
            // Left out of a request = the quiz keeps its current behavior
            // (auto_submit for new and older quizzes).
            'timeout_behavior' => ['nullable', 'string', Rule::in(array_keys(self::TIMEOUT_BEHAVIORS))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(?Quiz $quiz = null): array
    {
        return [
            'questions_per_page.required' => $quiz?->exists && $quiz->usesLegacyQuestionsPerPage()
                ? 'Choose 1, 5 or 10 questions per page. Until a choice is saved, this quiz keeps showing all questions on one page.'
                : 'Choose 1, 5 or 10 questions per page.',
            'questions_per_page.integer' => 'Choose 1, 5 or 10 questions per page.',
            'questions_per_page.in' => 'Choose 1, 5 or 10 questions per page.',
            'max_attempts.integer' => 'Choose Unlimited or an attempt limit from 1 to '.self::MAX_ATTEMPTS.'.',
            'max_attempts.min' => 'Choose Unlimited or an attempt limit from 1 to '.self::MAX_ATTEMPTS.'.',
            'max_attempts.max' => 'Choose Unlimited or an attempt limit from 1 to '.self::MAX_ATTEMPTS.'.',
            'grading_method.required' => $quiz?->exists && $quiz->usesLegacyGrading()
                ? 'Choose Highest, Average or Lowest for this quiz. Until a choice is saved, it keeps grading by the latest attempt.'
                : 'Choose how this quiz is graded: Highest, Average or Lowest.',
            'grading_method.in' => 'Choose Highest, Average or Lowest.',
            'timeout_behavior.in' => 'Choose what happens when time runs out: submit saved answers or score zero.',
        ];
    }

    /**
     * The validated settings as quiz attributes.
     *
     * @param  array<string, mixed>  $validated
     * @return array{questions_per_page: int, max_attempts: ?int, grading_method: string, timeout_behavior?: string}
     */
    public static function values(array $validated): array
    {
        return [
            'questions_per_page' => (int) $validated['questions_per_page'],
            'max_attempts' => filled($validated['max_attempts'] ?? null) ? (int) $validated['max_attempts'] : null,
            'grading_method' => (string) $validated['grading_method'],
        ] + (filled($validated['timeout_behavior'] ?? null)
            ? ['timeout_behavior' => (string) $validated['timeout_behavior']]
            : []);
    }
}
