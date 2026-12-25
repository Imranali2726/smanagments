<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A school's own text for an automatic message. Events and default texts: App\Services\MessageTemplates. */
class MessageTemplate extends Model
{
    use Concerns\BelongsToSchool;

    protected $guarded = ['id'];
}
