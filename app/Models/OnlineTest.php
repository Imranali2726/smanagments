<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnlineTest extends Model
{
    use Concerns\BelongsToSchool;

    protected $guarded = ['id'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'shuffle' => 'boolean', 'allow_late' => 'boolean', 'total_marks' => 'float', 'pass_marks' => 'float'];

    public function questions() { return $this->hasMany(OnlineTestQuestion::class)->orderBy('position')->orderBy('id'); }
    public function attempts() { return $this->hasMany(OnlineTestAttempt::class); }
    public function schoolClass() { return $this->belongsTo(SchoolClass::class); }
    public function section() { return $this->belongsTo(Section::class); }
    public function subject() { return $this->belongsTo(Subject::class); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }

    public function isOpen(): bool
    {
        return $this->status === 'published' && (! $this->starts_at || $this->starts_at->isPast()) && (! $this->ends_at || $this->ends_at->isFuture());
    }

    public function isClosed(): bool
    {
        return $this->ends_at !== null && $this->ends_at->isPast();
    }

    /** Active students this test is for. */
    public function studentsQuery()
    {
        $q = Student::active();

        return $this->section_id ? $q->inSection($this->section_id) : $q->inClass($this->school_class_id);
    }
}
