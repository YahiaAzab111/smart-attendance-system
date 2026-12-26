<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    use HasUuids;

    protected $table = 'holidays';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = ['id', 'from_date', 'to_date', 'reason'];

    /**
     * Check if a given date string (Y-m-d) falls within any holiday range.
     */
    public static function isHoliday(string $date): bool
    {
        return static::where('from_date', '<=', $date)
            ->where('to_date', '>=', $date)
            ->exists();
    }
}
