<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One AI request, counted against the school's monthly AI limit. */
class AiUsage extends Model
{
    use Concerns\BelongsToSchool;

    protected $guarded = ['id'];

    protected $casts = ['ok' => 'boolean'];
}
