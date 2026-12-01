<?php

namespace App\Filament\Resources\Courses\Pages;

use App\Domains\TrainingLms\Models\Course;
use App\Domains\TrainingLms\Models\QuizQuestion;
use App\Filament\Resources\Courses\CourseResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use RuntimeException;

class EditCourse extends EditRecord
{
    protected static string $resource = CourseResource::class;

    /** @var list<array<string, mixed>> */
    private array $quizzesToSync = [];

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $course = $this->courseRecord();
        $quizzes = $course->quizzes()->with('questions')->get();
        $data['course_quizzes'] = $quizzes->map(fn ($quiz) => [
            'id' => $quiz->id,
            'title' => $quiz->title,
            'pass_score' => $quiz->pass_score,
            'is_required' => $quiz->is_required,
            'time_limit_seconds' => $quiz->time_limit_seconds,
            'questions' => $quiz->questions->map(fn (QuizQuestion $q) => [
                'type' => $q->type ?? QuizQuestion::TYPE_MCQ,
                'prompt' => $q->prompt,
                'options_text' => implode("\n", $q->options ?? []),
                'correct_index' => $q->correct_index ?? 0,
            ])->all(),
        ])->all();

        return $data;
    }

    /**
     * Quizzes are not columns on the course, so they are taken out of the saved data and synced after the save.
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Filament repeater state is keyed by item id; the sync expects a positional list.
        $this->quizzesToSync = array_values($data['course_quizzes'] ?? []);
        unset($data['course_quizzes']);

        return $data;
    }

    protected function afterSave(): void
    {
        ListCourses::syncQuizzes($this->courseRecord(), $this->quizzesToSync);
    }

    private function courseRecord(): Course
    {
        $record = $this->getRecord();
        if (! $record instanceof Course) {
            throw new RuntimeException('EditCourse expects a Course record.');
        }

        return $record;
    }
}
