<?php

namespace App\Filament\Resources\Courses\Pages;

use App\Domains\TrainingLms\Models\Course;
use App\Domains\TrainingLms\Models\Quiz;
use App\Domains\TrainingLms\Models\QuizQuestion;
use App\Filament\Concerns\InteractsWithFilamentTenantTable;
use App\Filament\Resources\Courses\CourseResource;
use App\Support\FilamentTenant;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCourses extends ListRecords
{
    use InteractsWithFilamentTenantTable;

    protected static string $resource = CourseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->visible(fn (): bool => FilamentTenant::has())
                ->using(function (array $data): Course {
                    $quizzes = $data['course_quizzes'] ?? [];
                    unset($data['course_quizzes']);
                    $course = Course::query()->create($data);
                    // Filament repeater state is keyed by item id; the sync expects a positional list.
                    self::syncQuizzes($course, array_values($quizzes));

                    return $course;
                })
                ->successRedirectUrl(fn (Course $record): string => CourseResource::getUrl('edit', ['record' => $record])),
        ];
    }

    public function getHeading(): string
    {
        return FilamentTenant::has() ? 'Training courses' : 'Training courses — select an organization';
    }

    /**
     * Saves the quizzes of a course from the Filament form. A quiz that carries an existing id is updated
     * in place, so its attempts survive. Quizzes missing from the list are deleted.
     *
     * @param  list<array<string, mixed>>  $quizzes
     */
    public static function syncQuizzes(Course $course, array $quizzes): void
    {
        $existingQuizzes = Quiz::query()->where('course_id', $course->id)->get()->keyBy('id');
        $keptQuizIds = [];

        foreach ($quizzes as $index => $quizData) {
            $quizId = isset($quizData['id']) && $quizData['id'] !== '' ? (int) $quizData['id'] : null;
            $attributes = [
                'title' => $quizData['title'] ?? 'Quiz',
                'pass_score' => self::normalizePassScore($quizData['pass_score'] ?? null),
                'is_required' => (bool) ($quizData['is_required'] ?? true),
                'time_limit_seconds' => isset($quizData['time_limit_seconds']) && $quizData['time_limit_seconds'] !== ''
                    ? (int) $quizData['time_limit_seconds']
                    : null,
                'sort_order' => $index,
            ];

            $quiz = $quizId !== null ? $existingQuizzes->get($quizId) : null;
            if ($quiz === null) {
                $quiz = Quiz::query()->create(['course_id' => $course->id] + $attributes);
            } else {
                $quiz->update($attributes);
            }
            $keptQuizIds[] = $quiz->id;

            // Attempts store answers by question position, so questions can be rebuilt without losing results.
            $quiz->questions()->delete();
            foreach ($quizData['questions'] ?? [] as $question) {
                $type = ($question['type'] ?? 'mcq') === 'essay' ? QuizQuestion::TYPE_ESSAY : QuizQuestion::TYPE_MCQ;
                $options = null;
                $correctIndex = null;
                if ($type === QuizQuestion::TYPE_MCQ) {
                    $options = CourseResource::optionLines($question['options_text'] ?? '');
                    $correctIndex = (int) ($question['correct_index'] ?? 0);
                }
                QuizQuestion::query()->create([
                    'quiz_id' => $quiz->id,
                    'type' => $type,
                    'prompt' => $question['prompt'],
                    'options' => $options,
                    'correct_index' => $correctIndex,
                ]);
            }
        }

        Quiz::query()
            ->where('course_id', $course->id)
            ->whereNotIn('id', $keptQuizIds)
            ->get()
            ->each(function (Quiz $quiz): void {
                $quiz->questions()->delete();
                $quiz->delete();
            });
    }

    /**
     * Pass scores outside 1-100 fall back to 70, the same default the web quiz editor uses.
     */
    public static function normalizePassScore(mixed $value): int
    {
        $score = (int) $value;

        return $score >= 1 && $score <= 100 ? $score : 70;
    }
}
