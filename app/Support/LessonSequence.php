<?php

namespace App\Support;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\Quiz;
use Illuminate\Support\Collection;

/**
 * Sequential lessons (panel revision): a student opens the course's
 * published lessons in order.
 *
 * - A lesson is unlocked when every published lesson before it (order:
 *   lesson_order, then id) is completed. Readings, videos, activities and
 *   quiz lessons all count; a quiz lesson is completed by passing it.
 * - A lesson the student already completed always stays open, so progress
 *   made before this rule existed is never lost or hidden.
 * - The standalone final quiz/assessment (a published quiz without a lesson)
 *   is unlocked only when ALL published lessons are completed.
 *
 * The pages use it to show locks, and the server uses it to refuse locked
 * lessons, quizzes, activities and lesson files opened by direct URL.
 */
final class LessonSequence
{
    /** @param Collection<int, Lesson> $lessons published lessons in order */
    private function __construct(
        public readonly Collection $lessons,
        /** @var array<int, true> */
        private readonly array $completed,
    ) {}

    public static function for(Course $course, int $studentId): self
    {
        $lessons = $course->lessons()
            ->where('is_published', true)
            ->orderBy('lesson_order')
            ->orderBy('id')
            ->get(['id', 'course_id', 'title', 'lesson_type', 'lesson_order'])
            ->values();

        $completed = LessonProgress::query()
            ->where('student_id', $studentId)
            ->where('status', 'completed')
            ->whereIn('lesson_id', $lessons->pluck('id'))
            ->pluck('lesson_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();

        // A quiz lesson also counts as completed when its quiz is passed
        // (as the course page shows it), even without a progress row.
        $openQuizLessons = $lessons
            ->filter(fn (Lesson $lesson) => strtolower(trim((string) $lesson->lesson_type)) === 'quiz' && ! isset($completed[(int) $lesson->id]))
            ->pluck('id');

        if ($openQuizLessons->isNotEmpty()) {
            $quizzes = Quiz::query()
                ->whereIn('lesson_id', $openQuizLessons)
                ->where('is_published', true)
                ->get();

            foreach (QuizGrading::forQuizzes($quizzes, $studentId) as $quizId => $grade) {
                if ($grade->passed()) {
                    $completed[(int) $quizzes->firstWhere('id', $quizId)->lesson_id] = true;
                }
            }
        }

        return new self($lessons, $completed);
    }

    public function isCompleted(Lesson|int $lesson): bool
    {
        return isset($this->completed[$this->id($lesson)]);
    }

    /** The first earlier lesson that is not completed, or null when unlocked. */
    public function blockingLesson(Lesson|int $lesson): ?Lesson
    {
        $id = $this->id($lesson);

        if ($this->isCompleted($id)) {
            return null;
        }

        foreach ($this->lessons as $earlier) {
            if ((int) $earlier->id === $id) {
                return null;
            }

            if (! $this->isCompleted($earlier)) {
                return $earlier;
            }
        }

        // Not a published lesson of this course: other guards decide.
        return null;
    }

    public function isLocked(Lesson|int $lesson): bool
    {
        return $this->blockingLesson($lesson) !== null;
    }

    /** Why the lesson is locked, e.g. Complete "Lesson 2: Loops" first. */
    public function lockReason(Lesson|int $lesson): ?string
    {
        $blocking = $this->blockingLesson($lesson);

        return $blocking ? 'Complete "'.$blocking->title.'" first.' : null;
    }

    public function allCompleted(): bool
    {
        return $this->lessons->every(fn (Lesson $lesson) => $this->isCompleted($lesson));
    }

    public function completedCount(): int
    {
        return $this->lessons->filter(fn (Lesson $lesson) => $this->isCompleted($lesson))->count();
    }

    /** Locked lesson-quiz or locked final quiz. */
    public function quizLocked(Quiz $quiz): bool
    {
        return $this->quizLockReason($quiz) !== null;
    }

    public function quizLockReason(Quiz $quiz): ?string
    {
        if ($quiz->lesson_id) {
            return $this->lockReason((int) $quiz->lesson_id);
        }

        return $this->allCompleted() ? null : 'Complete all lessons first.';
    }

    private function id(Lesson|int $lesson): int
    {
        return $lesson instanceof Lesson ? (int) $lesson->id : $lesson;
    }
}
