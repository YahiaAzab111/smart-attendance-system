<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ScheduleRule extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'rules_schedule';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'offering_id',
        'type',
        'instructor_id',
        'room_id',
        'weekday',
        'start_time',
        'end_time',
        'academic_levels',
    ];

    protected function casts(): array
    {
        return [
            'academic_levels' => 'array',
        ];
    }

    public function offering(): BelongsTo
    {
        return $this->belongsTo(CourseOffering::class, 'offering_id');
    }

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'room_id');
    }

    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class, 'schedule_departments', 'schedule_id', 'department_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(ClassSession::class, 'schedule_id');
    }
}
