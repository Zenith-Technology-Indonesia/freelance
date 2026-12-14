<?php

namespace Tests\Unit;

use App\Models\Attendance;
use App\Models\EmployeeShift;
use App\Models\Shift;
use App\Services\AttendanceCheckoutShiftResolver;
use Tests\TestCase;

class AttendanceCheckoutShiftResolverTest extends TestCase
{
    public function test_per_date_shift_takes_precedence_over_the_attendance_snapshot(): void
    {
        $attendance = new Attendance([
            'shift_time_start' => '08:30:00',
            'shift_time_end' => '17:00:00',
        ]);
        $employeeShift = new EmployeeShift();
        $employeeShift->setRelation('shift', new Shift([
            'time_start' => '08:30:00',
            'time_end' => '13:30:00',
        ]));
        $employeeBaseShift = new Shift([
            'time_start' => '08:30:00',
            'time_end' => '17:00:00',
        ]);

        $this->assertSame(
            ['start' => '08:30:00', 'end' => '13:30:00'],
            AttendanceCheckoutShiftResolver::resolve($attendance, $employeeShift, $employeeBaseShift)
        );
    }

    public function test_attendance_snapshot_is_used_when_no_per_date_shift_exists(): void
    {
        $attendance = new Attendance([
            'shift_time_start' => '08:30:00',
            'shift_time_end' => '17:00:00',
        ]);

        $this->assertSame(
            ['start' => '08:30:00', 'end' => '17:00:00'],
            AttendanceCheckoutShiftResolver::resolve($attendance, null, null)
        );
    }
}
