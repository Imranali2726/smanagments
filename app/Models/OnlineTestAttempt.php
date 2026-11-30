<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnlineTestAttempt extends Model
{
    use Concerns\BelongsToSchool;

    protected $guarded = ['id'];

    protected $casts = ['answers' => 'array', 'question_order' => 'array', 'started_at' => 'datetime', 'submitted_at' => 'datetime', 'score' => 'float', 'is_late' => 'boolean'];

    public function test() { return $this->belongsTo(OnlineTest::class, 'online_test_id'); }
    public function student() { return $this->belongsTo(Student::class); }
}
