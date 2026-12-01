<?php

use App\Domains\TrainingLms\Models\Course;
use App\Domains\TrainingLms\Models\Enrollment;
use App\Domains\TrainingLms\Models\Quiz;
use App\Domains\TrainingLms\Models\QuizAttempt;
use App\Domains\TrainingLms\Models\QuizQuestion;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Filament\Resources\Courses\CourseResource;
use App\Filament\Resources\Courses\Pages\EditCourse;
use App\Filament\Resources\Courses\Pages\ListCourses;
use App\Models\Tenant;
use App\Support\FilamentTenant;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Stancl\Tenancy\Facades\Tenancy;

/**
 * Creates a course with one quiz and one enrollment for the seeded learner user. An attempt is
 * added when given.
 *
 * @param  array{score: int, passed: bool}|null  $attempt
 * @return array{course: int, quiz: int, enrollment: int}
 */
function quizPassStateFixture(bool $required, ?array $attempt = null): array
{
    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));

    $course = Course::query()->create([
        'title' => 'Quiz state '.Str::lower(Str::random(8)),
        'description' => 'Quiz pass state',
        'duration_minutes' => 5,
        'is_sample' => false,
    ]);
    $quiz = Quiz::query()->create([
        'course_id' => $course->id,
        'title' => 'Video check',
        'pass_score' => 70,
        'is_required' => $required,
    ]);
    QuizQuestion::query()->create([
        'quiz_id' => $quiz->id,
        'type' => QuizQuestion::TYPE_MCQ,
        'prompt' => 'Ok?',
        'options' => ['Yes', 'No'],
        'correct_index' => 0,
    ]);
    $orgUser = OrgUser::query()->firstOrFail();
    $enrollment = Enrollment::query()->create([
        'course_id' => $course->id,
        'org_user_id' => $orgUser->id,
        'status' => 'assigned',
        'progress' => 0,
        'source' => 'manual',
    ]);
    if ($attempt !== null) {
        QuizAttempt::query()->create([
            'quiz_id' => $quiz->id,
            'org_user_id' => $orgUser->id,
            'score' => $attempt['score'],
            'passed' => $attempt['passed'],
            'answers' => [1],
        ]);
    }

    $fixture = [
        'course' => $course->id,
        'quiz' => $quiz->id,
        'enrollment' => $enrollment->id,
    ];
    Tenancy::end();

    return $fixture;
}

/**
 * @return array<string, mixed>
 */
function quizPassStateHubRow(object $test, int $courseId, int $enrollmentId): array
{
    $rows = $test->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->getJson("/api/v1/org/training/enrollments?course_id={$courseId}")
        ->assertOk()
        ->json('data');

    return collect($rows)->firstWhere('id', $enrollmentId);
}

/**
 * Opens the Filament edit page for a course in the tenant, as a platform admin. Tenancy stays
 * initialized until the test calls Tenancy::end().
 */
function quizPassStateEditPage(object $test, int $courseId): mixed
{
    $test->actingAs(platformAdmin());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    FilamentTenant::set('itneck');
    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));

    return Livewire::test(EditCourse::class, ['record' => $courseId]);
}

test('an optional-only quiz shows its latest attempt and is not reported as passed', function () {
    $fixture = quizPassStateFixture(required: false, attempt: ['score' => 0, 'passed' => false]);

    $row = quizPassStateHubRow($this, $fixture['course'], $fixture['enrollment']);

    expect($row['quiz_required'])->toBeFalse()
        ->and($row['quiz_passed'])->toBeFalse()
        ->and($row['quiz_score'])->toBe(0);
});

test('an optional-only quiz with a passing attempt is reported as passed', function () {
    $fixture = quizPassStateFixture(required: false, attempt: ['score' => 90, 'passed' => true]);

    $row = quizPassStateHubRow($this, $fixture['course'], $fixture['enrollment']);

    expect($row['quiz_required'])->toBeFalse()
        ->and($row['quiz_passed'])->toBeTrue()
        ->and($row['quiz_score'])->toBe(90);
});

test('an optional-only quiz without an attempt has no pass state', function () {
    $fixture = quizPassStateFixture(required: false);

    $row = quizPassStateHubRow($this, $fixture['course'], $fixture['enrollment']);

    expect($row['quiz_passed'])->toBeNull()
        ->and($row['quiz_score'])->toBeNull();
});

test('a required quiz that was not passed is reported as not passed', function () {
    $fixture = quizPassStateFixture(required: true, attempt: ['score' => 40, 'passed' => false]);

    $row = quizPassStateHubRow($this, $fixture['course'], $fixture['enrollment']);

    expect($row['quiz_required'])->toBeTrue()
        ->and($row['quiz_passed'])->toBeFalse()
        ->and($row['quiz_score'])->toBe(40);
});

test('syncing a quiz by id keeps its attempts and applies the new settings', function () {
    $fixture = quizPassStateFixture(required: true, attempt: ['score' => 40, 'passed' => false]);

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    ListCourses::syncQuizzes(Course::query()->findOrFail($fixture['course']), [[
        'id' => $fixture['quiz'],
        'title' => 'Video check renamed',
        'pass_score' => 80,
        'is_required' => true,
        'time_limit_seconds' => null,
        'questions' => [[
            'type' => 'mcq',
            'prompt' => 'Ok?',
            'options_text' => "Yes\nNo",
            'correct_index' => 0,
        ]],
    ]]);

    $quiz = Quiz::query()->findOrFail($fixture['quiz']);
    expect($quiz->title)->toBe('Video check renamed')
        ->and($quiz->pass_score)->toBe(80)
        ->and(QuizAttempt::query()->where('quiz_id', $fixture['quiz'])->count())->toBe(1);
    Tenancy::end();
});

test('a quiz missing from the saved list is removed with its questions', function () {
    $fixture = quizPassStateFixture(required: true);

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    ListCourses::syncQuizzes(Course::query()->findOrFail($fixture['course']), []);

    expect(Quiz::query()->where('course_id', $fixture['course'])->count())->toBe(0)
        ->and(QuizQuestion::query()->where('quiz_id', $fixture['quiz'])->count())->toBe(0);
    Tenancy::end();
});

test('pass scores outside one to one hundred fall back to seventy', function () {
    expect(ListCourses::normalizePassScore(0))->toBe(70)
        ->and(ListCourses::normalizePassScore(101))->toBe(70)
        ->and(ListCourses::normalizePassScore(null))->toBe(70)
        ->and(ListCourses::normalizePassScore('85'))->toBe(85)
        ->and(ListCourses::normalizePassScore(100))->toBe(100);
});

test('option lines ignore blank lines and surrounding spaces', function () {
    expect(CourseResource::optionLines("  Yes \n\n No\n"))->toBe(['Yes', 'No']);
});

test('saving a course in Filament keeps its quizzes and their attempts', function () {
    $fixture = quizPassStateFixture(required: true, attempt: ['score' => 40, 'passed' => false]);

    quizPassStateEditPage($this, $fixture['course'])
        ->call('save')
        ->assertHasNoErrors();

    expect(Quiz::query()->where('course_id', $fixture['course'])->pluck('id')->all())->toBe([$fixture['quiz']])
        ->and(QuizAttempt::query()->where('quiz_id', $fixture['quiz'])->count())->toBe(1);
    Tenancy::end();
    FilamentTenant::set(null);
});

test('Filament refuses a pass score of zero and a correct index outside the options', function () {
    $fixture = quizPassStateFixture(required: true);

    $page = quizPassStateEditPage($this, $fixture['course']);
    $quizKey = array_key_first($page->get('data.course_quizzes'));

    $page->set("data.course_quizzes.{$quizKey}.pass_score", 0)
        ->call('save')
        ->assertHasErrors(["data.course_quizzes.{$quizKey}.pass_score"]);

    $questionKey = array_key_first($page->get("data.course_quizzes.{$quizKey}.questions"));
    $page->set("data.course_quizzes.{$quizKey}.pass_score", 70)
        ->set("data.course_quizzes.{$quizKey}.questions.{$questionKey}.correct_index", 5)
        ->call('save')
        ->assertHasErrors(["data.course_quizzes.{$quizKey}.questions.{$questionKey}.correct_index"]);

    expect(Quiz::query()->findOrFail($fixture['quiz'])->pass_score)->toBe(70);
    Tenancy::end();
    FilamentTenant::set(null);
});
