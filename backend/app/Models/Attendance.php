<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Attendance extends Model
{
    protected $fillable = ['employee_id', 'date', 'clock_in', 'clock_out', 'source', 'latitude', 'longitude'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'clock_in' => 'datetime',
            'clock_out' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** Minutes travaillées sur cette plage (jusqu'à maintenant si elle est ouverte). */
    public function minutes(): int
    {
        $end = $this->clock_out ?? now();

        return max(0, (int) $this->clock_in->diffInMinutes($end));
    }
}
