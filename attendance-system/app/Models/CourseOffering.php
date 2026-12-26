<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CourseOffering extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'offerings_course';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = ['id', 'course_id', 'term_id'];

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class, 'course_id');
    }

    public function term(): BelongsTo
    {
        return $this->belongsTo(AcademicTerm::class, 'term_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(OfferingEnrollment::class, 'offering_id');
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class, 'enrollments_offering', 'offering_id', 'student_id')
            ->withPivot(['id', 'status', 'source', 'created_at', 'updated_at', 'deleted_at'])
            ->whereNull('enrollments_offering.deleted_at');
    }

    public function scheduleRules(): HasMany
    {
        return $this->hasMany(ScheduleRule::class, 'offering_id');
    }
}
