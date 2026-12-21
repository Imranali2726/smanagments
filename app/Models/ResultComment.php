<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The class teacher's comment on a student's report card for one exam. */
class ResultComment extends Model
{
    use Concerns\BelongsToSchool;

    protected $guarded = ['id'];
}
