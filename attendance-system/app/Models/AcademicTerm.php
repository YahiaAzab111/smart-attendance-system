<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AcademicTerm extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'terms_academic';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'year',
        'term_name',
        'start_date',
        'end_date',
        'is_current',
    ];

    protected function casts(): array
    {
        return [
            'year'       => 'integer',
            'is_current' => 'boolean',
        ];
    }

    public function offerings(): HasMany
    {
        return $this->hasMany(CourseOffering::class, 'term_id');
    }

    /** Returns the one current term or null. */
    public static function current(): ?self
    {
        return static::where('is_current', 1)->first();
    }
}
