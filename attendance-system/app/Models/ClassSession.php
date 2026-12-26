<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ClassSession extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'sessions_class';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'schedule_id',
        'date',
        'status',
        'opened_at',
        'closed_at',
        'late_after_minutes',
    ];

    protected function casts(): array
    {
        return [
            'opened_at'          => 'datetime',
            'closed_at'          => 'datetime',
            'late_after_minutes' => 'integer',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ScheduleRule::class, 'schedule_id');
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class, 'session_id');
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }
}
