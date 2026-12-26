<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Room extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'rooms';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = ['id', 'name', 'type', 'capacity'];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
        ];
    }

    public function scheduleRules(): HasMany
    {
        return $this->hasMany(ScheduleRule::class, 'room_id');
    }
}
