<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendancePhotographicEvidence extends Model
{
    protected $table = 'attendance_photographic_evidences';

    protected $fillable = [
        'employee_id',
        'attendance_date',
        'image_path',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
