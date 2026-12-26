<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A school (tenant) using AAS School Manager. */
class School extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'date:Y-m-d',
            'disabled_modules' => 'array',
            'student_limit' => 'integer',
            'wa_common' => 'boolean',
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->endOfDay()->isPast();
    }

    public const TYPES = ['school', 'academy'];

    /** Modules an academy usually does not need (switched off when the academy is created). */
    public const ACADEMY_OFF = ['transport', 'hostel'];

    public function isAcademy(): bool
    {
        return $this->type === 'academy';
    }

    public function moduleEnabled(string $module): bool
    {
        return ! in_array($module, $this->disabled_modules ?? [], true);
    }

    public function group(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(SchoolGroup::class, 'group_id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function students(): HasMany
    {
        return $this->hasMany(Student::class);
    }

    public function teachers(): HasMany
    {
        return $this->hasMany(Teacher::class);
    }

    /** Public summary returned to the apps. */
    public function summary(): array
    {
        return $this->only('id', 'group_id', 'name', 'type', 'campus_name', 'subdomain', 'status', 'plan', 'student_limit', 'disabled_modules') + [
            'expires_at' => $this->expires_at?->toDateString(),
        ];
    }
}
