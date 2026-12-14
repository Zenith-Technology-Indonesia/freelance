<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\EmployeeShift;
use App\Models\Shift;

class AttendanceCheckoutShiftResolver
{
    /**
     * @return array{start: string|null, end: string|null}
     */
    public static function resolve(
        Attendance $attendance,
        ?EmployeeShift $attendanceEmployeeShift,
        ?Shift $employeeBaseShift
    ): array {
        $attendanceShiftStart = $attendance->getAttribute('shift_time_start');
        $attendanceShiftEnd = $attendance->getAttribute('shift_time_end');
        $employeeBaseShiftStart = $employeeBaseShift?->getAttribute('time_start');
        $employeeBaseShiftEnd = $employeeBaseShift?->getAttribute('time_end');

        return [
            'start' => $attendanceEmployeeShift?->shift?->time_start
                ?: $attendanceShiftStart
                ?: $employeeBaseShiftStart,
            'end' => $attendanceEmployeeShift?->shift?->time_end
                ?: $attendanceShiftEnd
                ?: $employeeBaseShiftEnd,
        ];
    }
}
