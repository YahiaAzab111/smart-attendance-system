<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Student extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'students';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'university_id',
        'name',
        'email',
        'department_id',
        'academic_level',
        'enrollment_status',
        'photo_path',
    ];

    protected $appends = ['photo_url'];

    protected $hidden = ['photo_path'];

    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo_path ? '/students/' . $this->id . '/photo' : null;
    }

    protected function casts(): array
    {
        return [
            'academic_level' => 'integer',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(OfferingEnrollment::class, 'student_id');
    }

    public function offerings(): BelongsToMany
    {
        return $this->belongsToMany(CourseOffering::class, 'enrollments_offering', 'student_id', 'offering_id')
            ->withPivot(['id', 'status', 'source', 'created_at', 'updated_at', 'deleted_at'])
            ->whereNull('enrollments_offering.deleted_at');
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class, 'student_id');
    }
}
