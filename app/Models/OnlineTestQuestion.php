<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnlineTestQuestion extends Model
{
    use Concerns\BelongsToSchool;

    protected $guarded = ['id'];

    protected $casts = ['options' => 'array', 'answer' => 'array', 'marks' => 'float'];
}
