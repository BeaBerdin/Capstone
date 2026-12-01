<?php

namespace App\Support;

use App\Models\Quiz;
use App\Models\QuizResult;

/**
 * A student's effective result on one quiz, after applying the quiz's
 * grading method to every submitted attempt (QuizGrading).
 *
 * It exposes `percentage` and `remarks` like a QuizResult, so pages that
 * showed the latest attempt can show the effective grade unchanged.
 */
final class QuizGrade
{
    /** e.g. "Latest score", "Highest score". */
    public readonly string $scoreLabel;

    /** e.g. "Latest Result", "Average Result". */
    public readonly string $resultLabel;

    public function __construct(
        public readonly string $method,
        public readonly float $percentage,
        /** 'passed' or 'failed' */
        public readonly string $remarks,
        public readonly int $attemptsUsed,
        public readonly ?int $maxAttempts,
        public readonly QuizResult $latestAttempt,
    ) {
        $word = match ($method) {
            Quiz::GRADING_HIGHEST => 'Highest',
            Quiz::GRADING_AVERAGE => 'Average',
            Quiz::GRADING_LOWEST => 'Lowest',
            default => 'Latest',
        };

        $this->scoreLabel = $word.' score';
        $this->resultLabel = $word.' Result';
    }

    public function passed(): bool
    {
        return $this->remarks === 'passed';
    }

    /** Attempts still available, or null when attempts are unlimited. */
    public function attemptsLeft(): ?int
    {
        return $this->maxAttempts === null ? null : max(0, $this->maxAttempts - $this->attemptsUsed);
    }

    public function hasAttemptsLeft(): bool
    {
        return $this->maxAttempts === null || $this->attemptsUsed < $this->maxAttempts;
    }

    /**
     * Retake policy after a pass: an Average or Lowest quiz closes once the
     * student's grade is a pass, so a retake cannot pull a passing grade
     * down. Highest stays open (subject to the attempt limit), and the
     * hidden legacy "latest" mode keeps its previous behavior (open).
     */
    public function retakeClosedAfterPass(): bool
    {
        return $this->passed()
            && in_array($this->method, [Quiz::GRADING_AVERAGE, Quiz::GRADING_LOWEST], true);
    }

    /** True when the student may start and submit another attempt. */
    public function canRetake(): bool
    {
        return $this->hasAttemptsLeft() && ! $this->retakeClosedAfterPass();
    }
}
