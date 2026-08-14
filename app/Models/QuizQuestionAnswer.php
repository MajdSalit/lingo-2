<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuizQuestionAnswer extends Model
{
    // No branch_id — scoping happens through the parent question
    use HasFactory;

    protected $fillable = [
        'quiz_question_id',
        'answer',
        'is_correct_answer',
    ];

    protected $casts = [
        'is_correct_answer' => 'boolean',
    ];

    public function question(): BelongsTo
    {
        return $this->belongsTo(QuizQuestion::class, 'quiz_question_id');
    }
}
