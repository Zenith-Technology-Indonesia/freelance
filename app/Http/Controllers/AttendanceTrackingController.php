<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

use App\Helpers\ActivityHelper;
use App\Models\User;
use App\Models\Attendance;
use App\Models\AttendanceTracking;
use App\Models\Employee;
use App\Models\EmployeeShift;
use App\Models\EmployeeLeaveRequest;
use App\Models\EmployeeOvertimeRequest;
use App\Models\Department;
use App\Models\Division;


class AttendanceTrackingController extends Controller
{
    public function showAttendanceTrackingPage()
    {
        $user = auth()->user();
        $userId = auth()->user()->id;
        
        $currentEmployee = Employee::where('user_id', $userId)->first();
        
        $userType = strtoupper((string) ($user->user_type ?? ''));
        $userRole = strtoupper((string) ($user->user_role ?? ''));
        $isAdmin = in_array($userType, ['ADMIN', 'ADMINISTRATOR'], true)
            || in_array($userRole, ['ADMIN', 'ADMINISTRATOR'], true);

        $exportEmployees = Employee::query()
            ->select('employees.id', 'employees.name', 'employees.partner_id', 'employees.department_id', 'employees.division_id')
            ->join('users', 'employees.user_id', '=', 'users.id')
            ->where('employees.status', 'ACTIVE')
            ->whereNotIn('users.user_role', ['GENERAL_MANAGER', 'CEO'])
            ->where(function ($query) {
                $query->whereNull('users.user_type')
                    ->orWhereNotIn(DB::raw('UPPER(TRIM(users.user_type))'), ['ADMIN', 'ADMINISTRATOR', 'SUPERADMIN']);
            })
            ->when(
                $userType !== 'SUPERADMIN' && !$isAdmin,
                fn ($query) => $query->where('employees.partner_id', $currentEmployee?->partner_id ?? 0)
            )
            ->when(
                $isAdmin && $currentEmployee?->division_id,
                fn ($query) => $query->where('employees.division_id', '!=', $currentEmployee->division_id)
            )
            ->when(
                $isAdmin && $currentEmployee?->department_id,
                fn ($query) => $query->where('employees.department_id', $currentEmployee->department_id)
            )
            ->orderBy('employees.name')
            ->get();

        $departmentQuery = Department::where('status', '!=', 'DELETED');
        $departments = $userType === 'SUPERADMIN'
            ? (clone $departmentQuery)
                ->whereRaw("UPPER(TRIM(name_department)) <> 'SUPERADMIN DEPARTMENT'")
                ->orderBy('name_department')
                ->get(['id', 'name_department'])
            : collect();
        $departmentNames = (clone $departmentQuery)->pluck('name_department', 'id');
        $divisionQuery = Division::with('partner:id,partner_name')
            ->where('status', '!=', 'DELETED');
        if ($userType !== 'SUPERADMIN' && !$isAdmin) {
            $divisionQuery->where('partner_id', $currentEmployee?->partner_id ?? 0);
        }
        $divisions = $divisionQuery
            ->when(
                $isAdmin && $currentEmployee?->department_id,
                fn ($query) => $query->where('divisions.department_id', $currentEmployee->department_id)
            )
            ->when(
                $isAdmin && $currentEmployee?->division_id,
                fn ($query) => $query->where('divisions.id', '!=', $currentEmployee->division_id)
            )
            ->orderBy('name_division')
            ->get(['id', 'name_division', 'partner_id', 'department_id'])
            ->map(fn ($division) => [
                'id' => $division->id,
                'name' => $division->name_division,
                'partner_name' => $division->partner?->partner_name,
                'department_id' => $division->department_id,
                'department_name' => $departmentNames->get($division->department_id),
            ]);
        
        $employee = Employee::select('employees.id','employees.user_id','employees.weekday_off','employees.department_id','employees.division_id','employees.name','employees.status','employees.photo',
            'job_list.job_name'
        )
        ->join('job_list','employees.job_id','=','job_list.id')
        ->join('users','employees.user_id','=','users.id')
        ->where('employees.status',"ACTIVE");


        if ($userType !== 'SUPERADMIN') {
            $employee->where('employees.department_id', $currentEmployee?->department_id ?? 0);
        }

        $employee = $employee
            ->whereNotIn('users.user_role', ["GENERAL_MANAGER", "CEO"])
            ->where(function ($query) {
                $query->whereNull('users.user_type')
                    ->orWhereNotIn(DB::raw('UPPER(TRIM(users.user_type))'), ["ADMIN", "ADMINISTRATOR", "SUPERADMIN"]);
            })
            ->get();

        return view('attendance_tracking.attendance_tracking',[
            'employee' => $employee,
            'exportEmployees' => $exportEmployees,
            'exportDepartments' => $departments,
            'exportDivisions' => $divisions,
            'exportIsSuperadmin' => $userType === 'SUPERADMIN',
            'exportIsAdmin' => $isAdmin,
            'exportPartnerName' => $currentEmployee?->partner?->partner_name,
        ]);
    }

    public function getAttendanceTrackingData(Request $request){
        $user = auth()->user();
        $currentEmployee = $user?->employee;
        $userType = strtoupper((string) ($user?->user_type ?? ''));

        $month = Carbon::today()->format('n');
        $year = Carbon::today()->format('Y');

        if(isset($request->MONTH)){
            $month = $request->MONTH;
        }

        if(isset($request->YEAR)){
            $year = $request->YEAR;
        }

        $firstDayOfMonth = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $lastDayOfMonth = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $employee = Employee::select('employees.id')
            ->join('users','employees.user_id','=','users.id')
            ->where('employees.status',"ACTIVE")
            ->whereNotIn('users.user_role', ["GENERAL_MANAGER", "CEO"])
            ->where(function ($query) {
                $query->whereNull('users.user_type')
                    ->orWhereNotIn(DB::raw('UPPER(TRIM(users.user_type))'), ["ADMIN", "ADMINISTRATOR", "SUPERADMIN"]);
            })
            ->when(
                $userType !== 'SUPERADMIN',
                fn ($query) => $query->where('employees.department_id', $currentEmployee?->department_id ?? 0)
            )
            ->get();

        $employeeIds = $employee->pluck('id');

        $attendance = Attendance::where('date_attendance','>=',$firstDayOfMonth)
            ->whereIn('employee_id',$employeeIds)
            ->where('date_attendance','<=',$lastDayOfMonth)
            ->get();
        
        $employeeLeave = EmployeeLeaveRequest::whereIn('employee_id',$employeeIds)
            ->where('status','APPROVED')
            ->where('start_date','>=',$firstDayOfMonth)
            ->where('start_date','<=',$lastDayOfMonth)
            ->where('end_date','>=',$firstDayOfMonth)
            ->where('end_date','<=',$lastDayOfMonth)
        ->get();

            //dd($month,$year, $firstDayOfMonth,$lastDayOfMonth,$attendance);
        return response()->json([
                'code' => 200,
                'status' => 'success',
                'data' => [
                    'attendance' => $attendance,
                    'employeeLeave' => $employeeLeave,
                ],
                'message' => __('attendance_tracking.messages.data_loaded')
        ]);

    }
    
    public function getAttendanceDetail(Request $request){

        try{
            $user = auth()->user();
            $currentEmployee = $user?->employee;
            $userType = strtoupper((string) ($user?->user_type ?? ''));
            
            $employeeId = 0;
            $dateAttendance = Carbon::now()->toDateString();

            if(isset($request->EMPLOYEE_ID)){
                $employeeId = $request->EMPLOYEE_ID;
            }

            if(isset($request->DATE_ATTENDANCE)){
                $dateAttendance = Carbon::parse($request->DATE_ATTENDANCE)->toDateString();
            }

            $attendance = Attendance::where('employee_id', $employeeId)
                ->where('date_attendance', $dateAttendance)
            ->first();

            $leave = EmployeeLeaveRequest::with('employee')
                ->where('employee_id', $employeeId)
                ->where('status', 'APPROVED')
                ->where('start_date','<=', $dateAttendance)
                ->where('end_date','>=', $dateAttendance)
            ->first();
 

            $employee = Employee::with('department', 'division', 'job', 'grade', 'shift')
                ->select('employees.*')
                ->join('users', 'employees.user_id', '=', 'users.id')
                ->where('employees.id', $employeeId)
                ->when(
                    $userType !== 'SUPERADMIN',
                    fn ($query) => $query->where('employees.department_id', $currentEmployee?->department_id ?? 0)
                )
                ->where(function ($query) {
                    $query->whereNull('users.user_type')
                        ->orWhereNotIn(DB::raw('UPPER(TRIM(users.user_type))'), ['ADMIN', 'ADMINISTRATOR', 'SUPERADMIN']);
                })
                ->first();

            if(!$employee){
                throw new \Exception(__('attendance_tracking.messages.employee_not_found'));
            }

            $attendanceTracking = [];

            if($attendance){
                $attendanceTracking = AttendanceTracking::where('attendance_id', $attendance->id)
                ->get();
            }
            

            return response()->json([
                    'code' => 200,
                    'status' => 'success',
                    'data' => [
                        'employee'  => $employee,
                        'leave'  => $leave,
                        'attendance' => $attendance,
                        'attendance_tracking' => $attendanceTracking
                    ],
                    'message' => __('attendance_tracking.messages.detail_loaded')
            ]);

        }catch (\Exception $e){

            return response()->json([
                'code' => 500,
                'status' => 'error',
                'data' => [],
                'message' => $e->getMessage()
            ], 500);

        }
    }

    public function exportAttendanceMonthly(Request $request, $year, $month){

        $user = auth()->user();
        $userId = auth()->user()->id;
        
        $currentEmployee = Employee::where('user_id', $userId)->first();
        
        $userType = strtoupper((string) ($user->user_type ?? ''));
        $userRole = strtoupper((string) ($user->user_role ?? ''));
        $isAdmin = in_array($userType, ['ADMIN', 'ADMINISTRATOR'], true)
            || in_array($userRole, ['ADMIN', 'ADMINISTRATOR'], true);

        $filters = $request->validate([
            'department_id' => 'nullable|integer|exists:departments,id',
            'division_id' => 'nullable|integer|exists:divisions,id',
            'employee_id' => 'nullable|integer|exists:employees,id',
        ]);

        $monthFull = $month;
        $month = Carbon::parse($month)->format('n');
        $year = (int) $year;


        $firstDayOfMonth = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $lastDayOfMonth = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $daysInMonth = Carbon::parse($firstDayOfMonth)->daysInMonth;

        $employee = Employee::select('employees.id')
            ->join('users','employees.user_id','=','users.id')
            ->where('employees.status',"ACTIVE");
            
        if ($userType === 'SUPERADMIN') {
            if (!empty($filters['department_id'])) {
                $employee->where('employees.department_id', $filters['department_id']);
            }
        } elseif (!$isAdmin) {
            $employee->where('employees.partner_id', $currentEmployee?->partner_id ?? 0);
        }

        if ($isAdmin && $currentEmployee?->division_id) {
            $employee->where('employees.division_id', '!=', $currentEmployee->division_id);
        }
        if ($isAdmin && $currentEmployee?->department_id) {
            $employee->where('employees.department_id', $currentEmployee->department_id);
        }

        if (!empty($filters['division_id'])) {
            $employee->where('employees.division_id', $filters['division_id']);
        }
        if (!empty($filters['employee_id'])) {
            $employee->where('employees.id', $filters['employee_id']);
        }

        $employee = $employee
            ->whereNotIn('users.user_role', ["GENERAL_MANAGER", "CEO"])
            ->where(function ($query) {
                $query->whereNull('users.user_type')
                    ->orWhereNotIn(DB::raw('UPPER(TRIM(users.user_type))'), ["ADMIN", "ADMINISTRATOR", "SUPERADMIN"]);
            })
            ->get();

        $employeeIds = $employee->pluck('id');

        $allEmployeeActive = Employee::with('department','division','job','grade','officeModel')
            ->whereIn('employees.id',$employeeIds)
            ->orderBy('employees.division_id','asc')
        ->get();

        $monthlyAttendances = Attendance::whereIn('employee_id', $employeeIds)
            ->whereBetween('date_attendance', [$firstDayOfMonth, $lastDayOfMonth])
            ->get()
            ->groupBy('employee_id')
            ->map(fn ($attendances) => $attendances->keyBy(
                fn ($attendance) => Carbon::parse($attendance->date_attendance)->toDateString()
            ));

        $approvedLeaves = EmployeeLeaveRequest::whereIn('employee_id', $employeeIds)
            ->where('status', 'APPROVED')
            ->where('start_date', '<=', $lastDayOfMonth)
            ->where('end_date', '>=', $firstDayOfMonth)
            ->get()
            ->groupBy('employee_id');

        $monthDates = collect(range(0, $daysInMonth - 1))
            ->map(fn ($dayOffset) => Carbon::parse($firstDayOfMonth)->addDays($dayOffset));

        $spreadsheet = new Spreadsheet();
        $activeWorksheet = $spreadsheet->getActiveSheet();
    
        $activeWorksheet->mergeCells('A1:J1');
        
        $activeWorksheet->mergeCells('K1:R1');
        $activeWorksheet->setCellValue('K1', __('attendance_tracking.export.off_and_lateness'));
        $activeWorksheet->getStyle('K1')->getFont()->setBold(true)->setSize(44);
        $activeWorksheet->getStyle('K1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        
        $activeWorksheet->mergeCells('S1:BB1');
        $activeWorksheet->setCellValue('S1', __('attendance_tracking.export.present_list'));

        $activeWorksheet->getStyle('S1')->getFont()->setBold(true)->setSize(44);
        $activeWorksheet->getStyle('S1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        //No	NAMA KARYAWAN	EMPLOYEE ID	Department	Division	Job Position	Grade/Rank	Join Date	Periode Kerja	Penempatan	Time Lateness 1 Hour	Time Lateness 1 > Hour	Overtime off work day	Overtime on Work day	Sick	Permit	Absen	Leave	Shift 2	Total Work half Day This Month	Amount Work half Day This Month	Total Work Day This Month (23 Days)	Total Day Off This Month
        
        $activeWorksheet->setCellValue('A2', __('attendance_tracking.export.number'));
        $activeWorksheet->setCellValue('B2', __('attendance_tracking.export.employee_name'));
        $activeWorksheet->setCellValue('C2', 'EMPLOYEEID');
        $activeWorksheet->setCellValue('D2', __('attendance_tracking.export.department'));
        $activeWorksheet->setCellValue('E2', __('attendance_tracking.export.division'));
        $activeWorksheet->setCellValue('F2', __('attendance_tracking.export.job_position'));
        $activeWorksheet->setCellValue('G2', __('attendance_tracking.export.grade_rank'));
        $activeWorksheet->setCellValue('H2', __('attendance_tracking.export.join_date'));
        $activeWorksheet->setCellValue('I2', __('attendance_tracking.export.work_period'));
        $activeWorksheet->setCellValue('J2', __('attendance_tracking.export.placement'));
        $activeWorksheet->setCellValue('K2', __('attendance_tracking.export.late_under_one_hour'));
        $activeWorksheet->setCellValue('L2', __('attendance_tracking.export.late_over_one_hour'));
        $activeWorksheet->setCellValue('M2', __('attendance_tracking.export.overtime_off_day'));
        $activeWorksheet->setCellValue('N2', __('attendance_tracking.export.overtime_work_day'));
        $activeWorksheet->setCellValue('O2', __('attendance_tracking.sick'));
        $activeWorksheet->setCellValue('P2', __('attendance_tracking.export.permit'));
        $activeWorksheet->setCellValue('Q2', __('attendance_tracking.absent'));
        $activeWorksheet->setCellValue('R2', __('attendance_tracking.leave'));
        $activeWorksheet->setCellValue('S2', __('attendance_tracking.export.shift_two'));
        $activeWorksheet->setCellValue('T2', __('attendance_tracking.export.total_half_days'));
        $activeWorksheet->setCellValue('U2', __('attendance_tracking.export.half_day_amount'));
        $activeWorksheet->setCellValue('V2', __('attendance_tracking.export.total_work_days'));
        $activeWorksheet->setCellValue('W2', __('attendance_tracking.export.total_days_off'));

        // add border 
        $headerStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                ],
            ],
        ];
        

        $activeWorksheet->getStyle('A2:W2')->applyFromArray($headerStyle)->getFont()->setBold(true)->setSize(10);

        $activeWorksheet->getStyle('A2:W2')
            ->getAlignment()
            ->setWrapText(true)
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
        ->setVertical(Alignment::VERTICAL_CENTER);
        
        $localizedWeekdays = __('attendance_tracking.export.weekdays');

        

        foreach ($monthDates as $i => $newAddDate) {
            $column = Coordinate::stringFromColumnIndex($i + 24); // Mengubah indeks menjadi huruf kolom (1=A, 2=B, ...)
            
            $activeWorksheet->setCellValue(
                $column.'2',
                $newAddDate->copy()->locale(app()->getLocale())->translatedFormat('d-M')
            );
            $activeWorksheet->setCellValue($column.'3', $localizedWeekdays[$newAddDate->format('w')]);

            if($newAddDate->isSunday()) {
                $activeWorksheet->getStyle($column.'3')
                    ->getFont()
                    ->getColor()
                ->setARGB('ffffffff');

                $activeWorksheet->getStyle($column.'3')
                    ->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()
                ->setARGB('ffd74e51');
            }

        }

        $activeWorksheet->getStyle('X2:BC3')
            ->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
        ->setVertical(Alignment::VERTICAL_CENTER);

        

        // Menulis data dari database ke sheet
        $row = 4; // Mulai dari baris kedua
        $no = 1;

        foreach ($allEmployeeActive as $employeeItem) {

            $employeeAttendances = $monthlyAttendances->get($employeeItem->id, collect());
            $employeeLeaves = $approvedLeaves->get($employeeItem->id, collect());

            $lateAttendances = $employeeAttendances->filter(
                fn ($attendance) => !empty($attendance->time_late) && $attendance->time_late !== '00:00:00'
            );

            $lateUnderOneHour = $lateAttendances
                ->filter(fn ($attendance) => $attendance->time_late < '01:00:00')
                ->count();

            $lateOneHourOrMore = $lateAttendances
                ->filter(fn ($attendance) => $attendance->time_late >= '01:00:00')
                ->count();

            $attendanceTotalDays = $employeeAttendances->count();

            $monthlyEmployeeLeaves = $employeeLeaves->filter(
                fn ($leave) => $leave->start_date >= $firstDayOfMonth
                    && $leave->start_date <= $lastDayOfMonth
                    && $leave->end_date >= $firstDayOfMonth
                    && $leave->end_date <= $lastDayOfMonth
            );
            $employeeLeaveAmount = $monthlyEmployeeLeaves
                ->where('leave_type', 'ANNUAL_LEAVE')
                ->sum('day_amount');
            $employeeSickAmount = $monthlyEmployeeLeaves
                ->where('leave_type', 'SICK')
                ->sum('day_amount');

            $activeWorksheet->setCellValue('A'.$row, $no);
            $activeWorksheet->setCellValue('B'.$row, $employeeItem->name);
            $activeWorksheet->setCellValue('C'.$row, $employeeItem->employee_niks);
            $activeWorksheet->setCellValue('D'.$row, $employeeItem->department->name_department);//'Department'
            $activeWorksheet->setCellValue('E'.$row, $employeeItem->division->name_division);//'Division'
            $activeWorksheet->setCellValue('F'.$row, $employeeItem->job->job_name);//'Job Position'
            $activeWorksheet->setCellValue('G'.$row, $employeeItem->grade->title);//'Grade/Rank'
            $activeWorksheet->setCellValue('H'.$row, $employeeItem->hire_date);//'Join Date'
            $workPeriod = '';
            if ($employeeItem->hire_date) {
                $hireDate = Carbon::parse($employeeItem->hire_date)->startOfDay();
                if ($hireDate->lte(Carbon::parse($lastDayOfMonth)->startOfDay())) {
                    $period = $hireDate->diff(Carbon::parse($lastDayOfMonth)->startOfDay());
                    $workPeriod = $period->y.' Tahun '.$period->m.' Bulan';
                }
            }

            $activeWorksheet->setCellValue('I'.$row, $workPeriod);// Work period as of the exported month's end
            $activeWorksheet->setCellValue('J'.$row, $employeeItem->officeModel?->name ?? '');//'Placement'
            $activeWorksheet->setCellValue('K'.$row, $lateUnderOneHour);
            $activeWorksheet->setCellValue('L'.$row, $lateOneHourOrMore);
            $activeWorksheet->setCellValue('M'.$row, '');//'Overtime off work day'
            $activeWorksheet->setCellValue('N'.$row, '');//'Overtime on Work day'
            $activeWorksheet->setCellValue('O'.$row, $employeeSickAmount);//'Sick'
            $activeWorksheet->setCellValue('P'.$row, '');//'Permit'
            $activeWorksheet->setCellValue('Q'.$row, '');//'Absen'
            $activeWorksheet->setCellValue('R'.$row, $employeeLeaveAmount);//'Leave'
            $activeWorksheet->setCellValue('S'.$row, '');//'Shift'
            $activeWorksheet->setCellValue('T'.$row, '');//'Total Work half Day This Month'
            $activeWorksheet->setCellValue('U'.$row, '');//'Amount Work half Day This Month'
            $activeWorksheet->setCellValue('V'.$row, $attendanceTotalDays);//Total Work Day This Month (23 Days)
            $activeWorksheet->setCellValue('W'.$row, '');//'Total Day Off This Month'
            
            $hireDate = Carbon::parse($employeeItem->hire_date);
            $yearHireDate = $hireDate->format('Y');
            $monthHireDate = $hireDate->format('n');
            $dayHireDate = $hireDate->day;

            foreach ($monthDates as $i => $newAddDate) {

                $column = Coordinate::stringFromColumnIndex($i + 24); // Mengubah indeks menjadi huruf kolom (1=A, 2=B, ...)

                $weekdayIndex = $newAddDate->format('N');

                if($employeeItem->weekday_off){
                    if(str_contains($employeeItem->weekday_off,$weekdayIndex)){

                        $activeWorksheet->setCellValue($column.$row, '#');

                        $activeWorksheet->getStyle($column.$row)
                            ->getFill()
                            ->setFillType(Fill::FILL_SOLID)
                            ->getStartColor()
                        ->setARGB('ffd74e51');
                    }
                }
                
                $attendance = $employeeAttendances->get($newAddDate->toDateString());
                
                if($attendance){
                    $presentValue = '1';

                    $activeWorksheet->setCellValue($column.$row, 1);

                    if($attendance->status == 'ABSENT'){
                        $activeWorksheet->setCellValue($column.$row, 'A');

                        $activeWorksheet->getStyle($column.$row)
                            ->getFont()
                            ->getColor()
                        ->setARGB('ffff0000');

                        $activeWorksheet->getStyle($column.$row)
                        ->getFill()->setFillType(Fill::FILL_NONE);
                    }  
                    else{

                        
                        if($attendance->time_out == null || $attendance->time_out == '00:00:00' ){
                            $presentValue = '0,5';
                        }
                        

                        $activeWorksheet->setCellValue($column.$row, $presentValue);
                    }
                    //$activeWorksheet->setCellValue($column.$row, $timeIn.chr(10).$timeOut);// $timeIn." \n ".$timeOut
                    
                    
                    // if($attendance->time_late){
                    //     $activeWorksheet->getStyle($column.$row)
                    //         ->getFont()
                    //         ->getColor()
                    //     ->setARGB('ffd74e51');
                    // }
                    
                }else{

                    $activeWorksheet->setCellValue($column.$row, '');

                    // if($employeeItem->weekday_off){
                    //     if(str_contains($employeeItem->weekday_off,$weekdayIndex)){
                            
                    //     }else{
                    //         $activeWorksheet->setCellValue($column.$row, '!');
                            
                    //         $activeWorksheet->getStyle($column.$row)
                    //             ->getFill()
                    //             ->setFillType(Fill::FILL_SOLID)
                    //             ->getStartColor()
                    //         ->setARGB('ffffcb35');
                    //     }
                    // }
                    //$activeWorksheet->setCellValue($column.$row, $employeeItem->id.' '.$newAddDate->toDateString());
                    

                }
                
                $attendanceDate = $newAddDate->toDateString();
                $employeeLeave = $employeeLeaves->first(
                    fn ($leave) => $leave->start_date <= $attendanceDate && $leave->end_date >= $attendanceDate
                );

                if($employeeLeave){
                    $leaveType = '';

                    if($employeeLeave->leave_type == 'SICK'){
                        $leaveType = 'S';
                        
                        $activeWorksheet->getStyle($column.$row)
                            ->getFill()
                            ->setFillType(Fill::FILL_SOLID)
                            ->getStartColor()
                        ->setARGB('ffffcb35');
                    }

                    if($employeeLeave->leave_type == 'ANNUAL_LEAVE'){
                        $leaveType = 'C';

                        
                    }
                    
                    $activeWorksheet->setCellValue($column.$row, $leaveType);
                }


                if($i+1 == ($dayHireDate-1) && $month == $monthHireDate && $yearHireDate == date('Y') ){
                    $activeWorksheet->getStyle('X'.$row)
                        ->getFill()
                        ->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()
                    ->setARGB('ff00ff00');

                    $activeWorksheet->setCellValue('X'.$row, __('attendance_tracking.export.new_employee'));

                    $activeWorksheet->mergeCells('X'.$row.':'.$column.$row);
                }


                
            }
            
            
            
            $row++;
            $no++;
        }

        $dataStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                ],
            ],
        ];

        $lastColumn = Coordinate::stringFromColumnIndex(23 + $daysInMonth);
        $activeWorksheet->getStyle('A2:'.$lastColumn.($row-1))->applyFromArray($dataStyle);

        $activeWorksheet->getStyle('A2:'.$lastColumn.($row-1))
            ->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
        ->setVertical(Alignment::VERTICAL_CENTER);
        
        $activeWorksheet->getStyle('W4:'.$lastColumn.($row-1))
            ->getAlignment()
            ->setWrapText(true)
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
        ->setVertical(Alignment::VERTICAL_CENTER);

        // Mengatur lebar kolom agar otomatis
        foreach (range('A', 'J') as $column) {
            $activeWorksheet->getColumnDimension($column)->setAutoSize(true);
        }

        // Create one late detail sheet per department.
        $totalLateColumn = Coordinate::stringFromColumnIndex($daysInMonth + 4);
        $durationFormat = __('attendance_tracking.export.late_duration_format');
        $usedWorksheetTitles = [$activeWorksheet->getTitle()];
        $employeesByDepartment = $allEmployeeActive->groupBy('department_id');

        foreach ($employeesByDepartment as $departmentEmployees) {
            $departmentName = $departmentEmployees->first()->department->name_department;
            $baseTitle = __('attendance_tracking.export.late_sheet_prefix').' '.$departmentName;
            $baseTitle = trim(preg_replace('/[\\\\\/\?\*\[\]:]/', '-', $baseTitle));
            $baseTitle = mb_substr($baseTitle ?: __('attendance_tracking.export.late_detail'), 0, 31);
            $worksheetTitle = $baseTitle;
            $titleCounter = 2;

            while (in_array(mb_strtolower($worksheetTitle), array_map('mb_strtolower', $usedWorksheetTitles), true)) {
                $suffix = ' ('.$titleCounter.')';
                $worksheetTitle = mb_substr($baseTitle, 0, 31 - mb_strlen($suffix)).$suffix;
                $titleCounter++;
            }
            $usedWorksheetTitles[] = $worksheetTitle;

            $lateWorksheet = $spreadsheet->createSheet();
            $lateWorksheet->setTitle($worksheetTitle);
            $lateWorksheet->setCellValue('A1', __('attendance_tracking.export.number'));
            $lateWorksheet->setCellValue('B1', __('attendance_tracking.export.employee_name'));
            $lateWorksheet->setCellValue('C1', 'EMPLOYEEID');

            foreach ($monthDates as $i => $date) {
                $column = Coordinate::stringFromColumnIndex($i + 4);
                $lateWorksheet->getColumnDimension($column)->setWidth(16);
                $lateWorksheet->setCellValue(
                    $column.'1',
                    $date->copy()->locale(app()->getLocale())->translatedFormat('d M')."\n".
                    $localizedWeekdays[$date->format('w')]
                );

                if ($date->isSunday()) {
                    $lateWorksheet->getStyle($column.'1')->getFont()->getColor()->setARGB('ffffffff');
                    $lateWorksheet->getStyle($column.'1')->getFill()
                        ->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setARGB('ffd74e51');
                }
            }

            $lateWorksheet->setCellValue($totalLateColumn.'1', __('attendance_tracking.export.total_late_time'));

            $lateRow = 2;
            foreach ($departmentEmployees->values() as $index => $employeeItem) {
                $employeeAttendances = $monthlyAttendances->get($employeeItem->id, collect());
                $totalLateMinutes = 0;

                $lateWorksheet->setCellValue('A'.$lateRow, $index + 1);
                $lateWorksheet->setCellValue('B'.$lateRow, $employeeItem->name);
                $lateWorksheet->setCellValue('C'.$lateRow, $employeeItem->employee_niks);

                foreach ($monthDates as $i => $monthDate) {
                    $date = $monthDate->toDateString();
                    $column = Coordinate::stringFromColumnIndex($i + 4);
                    $timeLate = $employeeAttendances->get($date)?->time_late;
                    $lateMinutes = 0;

                    if (!empty($timeLate) && $timeLate !== '00:00:00') {
                        [$hours, $minutes, $seconds] = array_map('intval', explode(':', $timeLate));
                        $lateMinutes = (int) ceil(($hours * 3600 + $minutes * 60 + $seconds) / 60);
                    }

                    // Excel stores durations as a fraction of a day.
                    $lateWorksheet->setCellValue($column.$lateRow, $lateMinutes / 1440);
                    $totalLateMinutes += $lateMinutes;
                }

                $lateWorksheet->setCellValue($totalLateColumn.$lateRow, $totalLateMinutes / 1440);
                $lateRow++;
            }

            $lateLastRow = max(1, $lateRow - 1);
            $lateWorksheet->getStyle('A1:'.$totalLateColumn.$lateLastRow)->applyFromArray($dataStyle);
            $lateWorksheet->getStyle('A1:'.$totalLateColumn.$lateLastRow)
                ->getAlignment()
                ->setWrapText(true)
                ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                ->setVertical(Alignment::VERTICAL_CENTER);
            $lateWorksheet->getStyle('D2:'.$totalLateColumn.$lateLastRow)
                ->getNumberFormat()
                ->setFormatCode($durationFormat);
            $lateWorksheet->getStyle('A1:'.$totalLateColumn.'1')->getFont()->setBold(true);
            $lateWorksheet->getColumnDimension('B')->setAutoSize(true);
            $lateWorksheet->getColumnDimension('C')->setAutoSize(true);
            $lateWorksheet->getColumnDimension($totalLateColumn)->setWidth(22);
        }

        // Keep the original attendance sheet as the first sheet shown when opening the export.
        $spreadsheet->setActiveSheetIndex(0);
 
        $fileName = __('attendance_tracking.export.filename').' '.$monthFull.' '.$year.'.xlsx';
        $tempFileName = tempnam(sys_get_temp_dir(), $fileName);

        $writer = new Xlsx($spreadsheet);
        $writer->save($tempFileName);

        return response()->download($tempFileName,$fileName)->deleteFileAfterSend(true);

    }

    public function exportAttendanceTracking(Request $request, $year, $month)
    {
        $user = auth()->user();
        $currentEmployee = $user?->employee;
        $userType = strtoupper((string) ($user?->user_type ?? ''));
        $userRole = strtoupper((string) ($user?->user_role ?? ''));
        $isAdmin = in_array($userType, ['ADMIN', 'ADMINISTRATOR'], true)
            || in_array($userRole, ['ADMIN', 'ADMINISTRATOR'], true);

        $filters = $request->validate([
            'department_id' => 'nullable|integer|exists:departments,id',
            'division_id' => 'nullable|integer|exists:divisions,id',
            'employee_id' => 'nullable|integer|exists:employees,id',
        ]);

        $month = Carbon::parse($month)->format('n');
        $year = (int) $year;
        $firstDayOfMonth = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $lastDayOfMonth = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $employeeQuery = Employee::query()
            ->select('employees.id')
            ->join('users', 'employees.user_id', '=', 'users.id')
            ->where('employees.status', 'ACTIVE')
            ->whereNotIn('users.user_role', ['GENERAL_MANAGER', 'CEO'])
            ->where(function ($query) {
                $query->whereNull('users.user_type')
                    ->orWhereNotIn(DB::raw('UPPER(TRIM(users.user_type))'), ['ADMIN', 'ADMINISTRATOR', 'SUPERADMIN']);
            });

        if ($userType === 'SUPERADMIN') {
            if (!empty($filters['department_id'])) {
                $employeeQuery->where('employees.department_id', $filters['department_id']);
            }
        } elseif (!$isAdmin) {
            $employeeQuery->where('employees.partner_id', $currentEmployee?->partner_id ?? 0);
        }

        if ($isAdmin && $currentEmployee?->division_id) {
            $employeeQuery->where('employees.division_id', '!=', $currentEmployee->division_id);
        }
        if ($isAdmin && $currentEmployee?->department_id) {
            $employeeQuery->where('employees.department_id', $currentEmployee->department_id);
        }

        if (!empty($filters['division_id'])) {
            $employeeQuery->where('employees.division_id', $filters['division_id']);
        }
        if (!empty($filters['employee_id'])) {
            $employeeQuery->where('employees.id', $filters['employee_id']);
        }

        $employeeIds = $employeeQuery->pluck('employees.id');

        $attendances = Attendance::with([
            'employee.officeModel',
            'employee.division',
            'attendanceTrackings' => fn ($query) => $query->orderBy('date_time')->orderBy('id'),
        ])
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('date_attendance', [$firstDayOfMonth, $lastDayOfMonth])
            ->where('status', '!=', 'ABSENT')
            ->whereNotNull('time_in')
            ->orderBy('date_attendance')
            ->orderBy('employee_id')
            ->get();

        $spreadsheet = new Spreadsheet();
        $worksheet = $spreadsheet->getActiveSheet();
        $worksheet->setTitle('ABSENSI PUNCHLIST');

        $headers = [
            'index',
            'Date',
            'BULAN',
            'Work Location',
            'Punch Location',
            'ID Number',
            'Name',
            'Check In',
            'Check out',
            'Total Punches',
            'Duration',
            'TELAT',
            'KETERANGAN',
        ];

        foreach ($headers as $index => $header) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            $worksheet->setCellValue($column.'1', $header);
        }

        $worksheet->getStyle('A1:M1')->applyFromArray([
            'font' => ['bold' => true],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $worksheet->freezePane('A2');
        $worksheet->setAutoFilter('A1:M'.($attendances->count() + 1));

        $timeToSeconds = function (?string $time): int {
            if (!$time || !preg_match('/^(\d{1,3}):(\d{2}):(\d{2})(?:\.\d+)?$/', $time, $matches)) {
                return 0;
            }

            return ((int) $matches[1] * 3600) + ((int) $matches[2] * 60) + (int) $matches[3];
        };

        $row = 2;
        foreach ($attendances as $index => $attendance) {
            $employeeItem = $attendance->employee;
            $date = Carbon::parse($attendance->date_attendance);
            $trackings = $attendance->attendanceTrackings;
            $checkInTracking = $trackings->first(fn ($tracking) => $tracking->type === 'check_in');
            $punchLocation = $checkInTracking?->location
                ?? $trackings->first()?->location
                ?? '';
            $workLocation = $employeeItem?->officeModel?->name
                ?: $employeeItem?->division?->name_division
                ?: '';
            $totalPunches = $trackings->count();
            $checkOut = $attendance->time_out
                && $attendance->time_out !== '00:00:00'
                    ? $attendance->time_out
                    : '';
            if ($totalPunches === 0) {
                $totalPunches = $checkOut ? 2 : 1;
            }
            $lateSeconds = $timeToSeconds($attendance->time_late);
            $lateMinutes = $lateSeconds > 0 ? round($lateSeconds / 60, 2) : '';
            $duration = $attendance->total_work_duration;
            if (!$duration && $checkOut) {
                $durationSeconds = max(0, $timeToSeconds($attendance->time_out) - $timeToSeconds($attendance->time_in));
                $duration = sprintf('%02d:%02d:%02d', intdiv($durationSeconds, 3600), intdiv($durationSeconds % 3600, 60), $durationSeconds % 60);
            }
            $duration = $duration ?: '00:00:00';

            $worksheet->setCellValue('A'.$row, $index);
            $worksheet->setCellValue('B'.$row, $date->format('d/m/Y'));
            $worksheet->setCellValue('C'.$row, strtoupper($date->copy()->locale(app()->getLocale())->translatedFormat('F')));
            $worksheet->setCellValue('D'.$row, $workLocation);
            $worksheet->setCellValue('E'.$row, $punchLocation ?: $workLocation);
            $worksheet->setCellValue('F'.$row, $employeeItem?->employee_niks ?: '');
            $worksheet->setCellValue('G'.$row, $employeeItem?->name ?: '');
            $worksheet->setCellValue('H'.$row, substr((string) $attendance->time_in, 0, 5));
            $worksheet->setCellValue('I'.$row, substr((string) $checkOut, 0, 5));
            $worksheet->setCellValue('J'.$row, $totalPunches);
            $worksheet->setCellValue('K'.$row, $duration);
            $worksheet->setCellValue('L'.$row, $lateMinutes);
            $worksheet->setCellValue('M'.$row, $lateSeconds > 0 ? 'TELAT' : 'WORK');
            $row++;
        }

        $worksheet->getStyle('A2:M'.max(2, $row - 1))->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $worksheet->getStyle('A2:C'.max(2, $row - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $worksheet->getStyle('H2:M'.max(2, $row - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        foreach (range('A', 'M') as $column) {
            $worksheet->getColumnDimension($column)->setAutoSize(true);
        }
        $worksheet->getColumnDimension('G')->setWidth(24);
        $worksheet->getColumnDimension('D')->setWidth(18);
        $worksheet->getColumnDimension('E')->setWidth(20);

        $fileName = 'ATTENDANCE_TRACKING_'.$year.'_'.strtoupper(Carbon::create($year, $month, 1)->locale(app()->getLocale())->translatedFormat('F')).'.xlsx';
        $tempFileName = tempnam(sys_get_temp_dir(), 'attendance_tracking_');
        (new Xlsx($spreadsheet))->save($tempFileName);

        return response()->download($tempFileName, $fileName)->deleteFileAfterSend(true);
    }

    public function editEmployeeAttendance(Request $request){

        try{

            DB::beginTransaction();
            
            $request->validate([
                'employee_id' => 'required|integer',
                'attendance_date' => 'required',
                'attendance_date' => 'required|date'
            ]);

            $userRole = auth()->user()->user_role;

            if(!in_array($userRole,['ADMINISTRATOR','HR_MANAGER'])){
                throw new \Exception(__('attendance_tracking.messages.only_hr_manager'));
            }

            $userId = auth()->user()->id;
            $employeeId = $request->employee_id;
            $employee = Employee::with('shift')->where('id', $employeeId)->first();

            $statusAttendance = $request->attendance_status;
            $timeIn = '00:00:00';
            $timeOut = null;
            $timeLate = '00:00:00';

            if($employee){
                $shift = $employee->shift;

                if($shift){
                                      

                    if($request->attendance_time_in){
                        $shiftStartTime = Carbon::parse($shift->time_start);
                        $timeStart = Carbon::parse($request->attendance_time_in);

                        if($timeStart > $shiftStartTime){
                            $timeLate = $timeStart->diff($shiftStartTime)->format('%H:%I:%S');
                        }
                        
                    }
                    
                    

                }
            }

            if($request->attendance_time_in){
                $timeIn =Carbon::parse($request->attendance_time_in)->format('H:i');
            }
            
            if($request->attendance_time_out){
                $timeOut = Carbon::parse($request->attendance_time_out)->format('H:i');
            }
            

            if($statusAttendance =='ABSENT'){
                $timeIn = '00:00:00';
                $timeOut = '';
            }

            $note = $request->attendance_note;

            $dateAttendance = $request->attendance_date;
            

            $attendance = Attendance::where('employee_id', $employeeId)
                ->where('date_attendance', $dateAttendance)
            ->first();

            

            

            if($attendance){

                Attendance::where('employee_id', $employeeId)
                    ->where('date_attendance', $dateAttendance)
                    ->update([
                        'time_in' => $timeIn,
                        'time_out' => $timeOut,
                        'time_late' => $timeLate,
                        'note' => $note,
                        'status' => $statusAttendance,
                        'updated_by' => $userId
                ]);


            }else{
                

                $attendanceNew = Attendance::create([
                    'employee_id' => $employeeId,
                    'date_attendance' => $dateAttendance,
                    'time_in' => $timeIn,
                    'time_out' => $timeOut,
                    'type_attendance' => 'CHECK_IN',
                    'shift_time_start' => $employee->shift->time_start,
                    'shift_time_end' => $employee->shift->time_end,
                    'note' => $note,
                    'status' => $statusAttendance,
                    'image' => '',
                    'time_late' => $timeLate,
                    'created_by' => $userId,
                    'updated_by' => $userId
                ]);

            }
            

            $attendanceData = Attendance::where('employee_id', $employeeId)
                ->where('date_attendance', $dateAttendance)
            ->first();
            

            DB::commit();

            return response()->json([
                'code' => 200,
                'status' => 'success',
                'data' => [
                    'attendance' => $attendanceData
                ],
                'message' => __('attendance_tracking.messages.attendance_updated')
            ]);

        }catch (\Exception $e) {

            DB::rollBack();
            
            return response()->json([
                'code' => 500,
                'status' => 'error',
                'data' => [],
                'message' => $e->getMessage()
            ], 500);
        }
    }

}
