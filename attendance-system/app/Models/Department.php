<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Department extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'departments';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = ['id', 'name'];

    public function students(): HasMany
    {
        return $this->hasMany(Student::class, 'department_id');
    }

    public function courses(): HasMany
    {
        return $this->hasMany(Course::class, 'department_id');
    }

    public function scheduleRules(): BelongsToMany
    {
        return $this->belongsToMany(ScheduleRule::class, 'schedule_departments', 'department_id', 'schedule_id');
    }
}
