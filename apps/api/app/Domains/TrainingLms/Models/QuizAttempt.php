<?php

namespace App\Domains\TrainingLms\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $quiz_id
 * @property int $org_user_id
 * @property int|null $score
 * @property bool $passed
 * @property Carbon|null $started_at
 * @property string|null $quiz_title
 * @property string|null $email
 * @property string|null $first_name
 * @property string|null $last_name
 */
class QuizAttempt extends Model
{
    protected $fillable = [
        'quiz_id', 'org_user_id', 'score', 'passed', 'answers', 'started_at',
    ];

    protected function casts(): array
    {
        return [
            'passed' => 'boolean',
            'answers' => 'array',
            'started_at' => 'datetime',
        ];
    }
}
