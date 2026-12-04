<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

use App\Helpers\EmployeeHelper;
use App\Http\Controllers\NotificationController;


use App\Models\Attendance;
use App\Models\Department;
use App\Models\Division;
use App\Models\Document;
use App\Models\DocumentFolders;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\EmployeePayslip;
use App\Models\EmployeeLeaveRequest;
use App\Models\User;

use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;



class SalaryPayslipController extends Controller
{
    private const EXCLUDED_SALARY_PAYSLIP_DEPARTMENT_IDS = [1];
    private const EXCLUDED_SALARY_PAYSLIP_USER_ROLES = ['ADMINISTRATOR', 'SUPERADMIN', 'ADMIN'];
    private const EXCLUDED_SALARY_PAYSLIP_USER_TYPES = ['ADMINISTRATOR', 'SUPERADMIN', 'ADMIN'];

    /** Numeric form fields must never remain NULL on a payslip that is sent. */
    private const PAYSLIP_NUMERIC_FIELDS = [
        'total_day_active',
        'total_working_day',
        'total_working_day_meal',
        'attendance_incomplete',
        'take_home_pay',
        'basic_salary',
        'positional_allowance',
        'transportation_allowance',
        'attendance_allowance',
        'overtime_allowance',
        'bpjs_allowance',
        'bpjs_tenaga_kerja_allowance',
        'pension_allowance',
        'prorate_basic_salary',
        'prorate_positional_allowance',
        'prorate_transportation_allowance',
        'prorate_bpjs_allowance',
        'prorate_bpjs_tenaga_kerja_allowance',
        'prorate_pension_allowance',
        'thr',
        'kompensasi_pkwt',
        'deduction',
        'deduction_absent',
        'deduction_late',
        'deduction_bpjs_kesehatan',
        'deduction_bpjs_tenaga_kerja',
        'deduction_bpjs_dana_pensiun',
        'deduction_pph21',
        'deduction_cooperative',
        'deduction_other',
    ];

    private function fillBlankPayslipValuesWithZero(EmployeePayslip $payslip): void
    {
        foreach (self::PAYSLIP_NUMERIC_FIELDS as $field) {
            if ($payslip->getAttribute($field) === null || $payslip->getAttribute($field) === '') {
                $payslip->setAttribute($field, 0);
            }
        }
    }

    private function getSalaryPayslipEmployeeIds()
    {
        $employeeActiveIds = EmployeeHelper::EmployeeActiveIds();
        $user = auth()->user();
        $currentEmployee = $user?->employee;
        $isSuperadmin = strtoupper((string) ($user?->user_type ?? '')) === 'SUPERADMIN';

        return Employee::select('employees.id')
            ->join('users', 'employees.user_id', '=', 'users.id')
            ->whereIn('employees.id', $employeeActiveIds)
            ->whereNotIn('users.user_role', self::EXCLUDED_SALARY_PAYSLIP_USER_ROLES)
            ->whereNotIn('users.user_type', self::EXCLUDED_SALARY_PAYSLIP_USER_TYPES)
            ->whereNotIn('department_id', self::EXCLUDED_SALARY_PAYSLIP_DEPARTMENT_IDS)
            ->when(!$isSuperadmin, fn ($query) => $query->where('employees.department_id', $currentEmployee?->department_id ?? 0))
            ->pluck('employees.id');
    }

    private function findSalaryPayslipEmployee(int $employeeId)
    {
        $user = auth()->user();
        $currentEmployee = $user?->employee;
        $isSuperadmin = strtoupper((string) ($user?->user_type ?? '')) === 'SUPERADMIN';

        return Employee::with('department', 'division', 'job', 'grade')
            ->where('id', $employeeId)
            ->whereNotIn('department_id', self::EXCLUDED_SALARY_PAYSLIP_DEPARTMENT_IDS)
            ->when(!$isSuperadmin, fn ($query) => $query->where('department_id', $currentEmployee?->department_id ?? 0))
            ->first();
    }

    private function canManagePayslips(): bool
    {
        $user = auth()->user();
        $roles = [
            strtoupper((string) ($user?->user_type ?? '')),
            strtoupper((string) ($user?->user_role ?? '')),
        ];

        return count(array_intersect($roles, ['SUPERADMIN', 'ADMIN', 'ADMINISTRATOR'])) > 0;
    }

    public function generatePDFPayslipEX()
    {
        $users = User::get();

        $data = [
            'title' => 'Welcome to ItSolutionStuff.com',
            'date' => date('m/d/Y'),
            'users' => $users
        ]; 
                
        $pdf = Pdf::loadView('myPDF', $data);
        $pdf->setPaper('A4', 'portrait');

        return $pdf->download('itsolutionstuff.pdf');
    }

    public function downloadPDFPayslip($employeeId,$year,$month){
    
        
        $firstDayOfMonth = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $lastDayOfMonth = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $employee = $this->findSalaryPayslipEmployee((int) $employeeId);

        if(!$employee){
            return '<h4>Employee not found</h4>';
        }
        
        $employeePayslip = EmployeePayslip::with('employee')
            ->where('date_salary','>=',$firstDayOfMonth)
            ->where('date_salary','<=',$lastDayOfMonth)
            ->where('status','ACTIVE')
        ->where('employee_id',$employeeId)->first();

        if(!$employeePayslip){
            return '<h4>Payslip not generate</h4>';
        }

        $employeeSalary = EmployeeSalary::with('employee')->where('employee_id',$employeeId)->first();
        
        $employeeAttendanceAll = Attendance::select('employee_id', DB::raw('count(*) as total_attendance'))
            ->where('date_attendance', '<=', $lastDayOfMonth)
            ->where('date_attendance', '>=', $firstDayOfMonth)
            ->where('status','<>', 'ABSENT')
            ->where('employee_id', $employeeId)
            ->groupBy('employee_id')
        ->get();

        $employeeAttendanceAbsent = Attendance::select('employee_id', DB::raw('count(*) as total_attendance'))
            ->where('date_attendance', '<=', $lastDayOfMonth)
            ->where('date_attendance', '>=', $firstDayOfMonth)
            ->where('status','ABSENT')
            ->where('employee_id', $employeeId)
            ->groupBy('employee_id')
        ->get();

        $totalActiveDay = $this->getActiveDay($firstDayOfMonth,$lastDayOfMonth);

        $dateSalary = Carbon::create($year, $month, 1)->format('F Y');
        
        $workPeriod = '';

        if($employee->hire_date != null){
            $hireDate = Carbon::parse($employee->hire_date);
            $toSalaryDate = Carbon::create($year, $month, 1);

            $monthBetween = $hireDate->diffInMonths($toSalaryDate);

            $workPeriod = intval($monthBetween/12).' Tahun '.intval($monthBetween % 12).' Bulan';
        }

        


        $data = [
            'workPeriod'       => $workPeriod,
            'downloadPayslip'  => 1,
            'yearSalary'       => $year,
            'dateSalary'       => $dateSalary,
            'totalActiveDay'    => $totalActiveDay,
            'employee'          => $employee,
            'employeeSalary'    => $employeeSalary,
            'employeePayslip'   => $employeePayslip,
            'employeeAttendanceAll'     => $employeeAttendanceAll,
            'employeeAttendanceAbsent'  => $employeeAttendanceAbsent
        ];

        $pdf = Pdf::loadView('employee.view_payslip', $data)->setPaper('A4', 'portrait');
        
        return $pdf->download('payslipEmployee.pdf');            
    }

    public function viewPDFPayslip($employeeId,$year,$month){
    
        
        $firstDayOfMonth = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $lastDayOfMonth = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $employee = $this->findSalaryPayslipEmployee((int) $employeeId);

        if(!$employee){
            return '<h4>Employee not found</h4>';
        }
        
        $employeePayslip = EmployeePayslip::with('employee')
            ->where('date_salary','>=',$firstDayOfMonth)
            ->where('date_salary','<=',$lastDayOfMonth)
            ->where('status','<>','DELETED')
        ->where('employee_id',$employeeId)->first();

        if(!$employeePayslip){
            return '<h4>Payslip not generate</h4>';
        }

        $employeeSalary = EmployeeSalary::with('employee')->where('employee_id',$employeeId)->first();
        
        $employeeAttendanceAll = Attendance::select('employee_id', DB::raw('count(*) as total_attendance'))
            ->where('date_attendance', '<=', $lastDayOfMonth)
            ->where('date_attendance', '>=', $firstDayOfMonth)
            ->where('status','<>', 'ABSENT')
            ->where('employee_id', $employeeId)
            ->groupBy('employee_id')
        ->get();


        $employeeAttendanceAbsent = Attendance::select('employee_id', DB::raw('count(*) as total_attendance'))
            ->where('date_attendance', '<=', $lastDayOfMonth)
            ->where('date_attendance', '>=', $firstDayOfMonth)
            ->where('status','ABSENT')
            ->where('employee_id', $employeeId)
            ->groupBy('employee_id')
        ->get();

        $employeeAttendanceNotComplete = $employeePayslip->attendance_incomplete ?? 0;

        $totalActiveDay = $this->getActiveDay($firstDayOfMonth,$lastDayOfMonth);

        $dateSalary = Carbon::create($year, $month, 1)->format('F Y');
        
        $workPeriod = '';
        
        if($employee->hire_date != null){
            $hireDate = Carbon::parse($employee->hire_date);
            $toSalaryDate = Carbon::create($year, $month, 1);

            $monthBetween = $hireDate->diffInMonths($toSalaryDate);

            $workPeriod = intval($monthBetween/12).' Tahun '.intval($monthBetween % 12).' Bulan';
        }

        $employeeLeaveSick = EmployeeLeaveRequest::select('employee_id', DB::raw('sum(day_amount) as total_leave'))
            ->where('start_date', '<=', $lastDayOfMonth)
            ->where('start_date', '>=', $firstDayOfMonth)
            ->where('employee_id', $employeeId)
            ->where('leave_type', 'SICK')
            ->where('status','APPROVED')
            ->groupBy('employee_id')
        ->get()->pluck('total_leave');

        $employeeLeaveSick = $employeeLeaveSick[0] ?? 0;
        
        $employeeAnnualLeave = EmployeeLeaveRequest::select('employee_id', DB::raw('sum(day_amount) as total_leave'))
            ->where('start_date', '<=', $lastDayOfMonth)
            ->where('start_date', '>=', $firstDayOfMonth)
            ->where('employee_id', $employeeId)
            ->where('leave_type', 'ANNUAL_LEAVE')
            ->where('status','APPROVED')
            ->groupBy('employee_id')
        ->get()->pluck('total_leave');

        $employeeAnnualLeave = $employeeAnnualLeave[0] ?? 0;

        $data = [
            'workPeriod'       => $workPeriod, 
            'downloadPayslip'  => 1,
            'yearSalary'       => $year,
            'dateSalary'       => $dateSalary,
            'totalActiveDay'    => $totalActiveDay,
            'employee'          => $employee,
            'employeeSalary'    => $employeeSalary,
            'employeePayslip'   => $employeePayslip,
            'employeeAttendanceAll'     => $employeeAttendanceAll,
            'employeeAttendanceAbsent'  => $employeeAttendanceAbsent,
            'employeeAttendanceNotComplete'  => $employeeAttendanceNotComplete,
            'employeeLeaveSick' => $employeeLeaveSick,
            'employeeAnnualLeave' => $employeeAnnualLeave
        ];

        $pdf = Pdf::loadView('employee.view_payslip', $data)->setPaper('A4', 'portrait');
        
        return $pdf->stream('payslipEmployee.pdf');            
    }


    public function showSalaryPayslipPage()
    {
        $user = auth()->user();
        $userId = auth()->user()->id;
        $selectedDepartmentId = request()->query('department', 'all');
        $selectedDivisionId = request()->query('division', 'all');
        $searchQuery = trim((string) request()->query('query', ''));
        
        $employeeActiveIds = $this->getSalaryPayslipEmployeeIds();
        
        $employeeQuery = Employee::select('employees.id','employees.user_id','employees.name','employees.status','employees.photo',
                'employees.department_id','employees.division_id',
                'job_list.job_name'
            )
            ->join('job_list','employees.job_id','=','job_list.id')
            ->join('users','employees.user_id','=','users.id')
            ->where('employees.status',"ACTIVE")
            ->whereNotIn('users.user_role', self::EXCLUDED_SALARY_PAYSLIP_USER_ROLES)
            ->whereNotIn('users.user_type', self::EXCLUDED_SALARY_PAYSLIP_USER_TYPES)
            ->whereIn('employees.id',$employeeActiveIds);

        if ($selectedDepartmentId !== 'all' && $selectedDepartmentId !== '0' && $selectedDepartmentId !== 0) {
            $employeeQuery->where('employees.department_id', $selectedDepartmentId);
        }

        if ($selectedDivisionId !== 'all' && $selectedDivisionId !== '0' && $selectedDivisionId !== 0) {
            $employeeQuery->where('employees.division_id', $selectedDivisionId);
        }

        if ($searchQuery !== '') {
            $employeeQuery->where('employees.name', 'like', '%' . $searchQuery . '%');
        }

        $employee = $employeeQuery
            ->orderBy('employees.division_id', 'asc')
            ->orderBy('employees.name', 'asc')
            ->paginate(15)
            ->withQueryString();

        $department = Department::where('status','ACTIVE')
            ->whereNotIn('id', self::EXCLUDED_SALARY_PAYSLIP_DEPARTMENT_IDS)
            ->get();
        $division = Division::where('status','ACTIVE')->get();
        
        return view('employee.salary_payslip',[
            'employee' => $employee,
            'department'    => $department,
            'division'      => $division,
            'selectedDepartmentId' => $selectedDepartmentId,
            'selectedDivisionId' => $selectedDivisionId,
            'searchQuery' => $searchQuery,
        ]);
    }

    public function getEmployeeSalaryData(Request $request)
    {
        $month = Carbon::today()->format('n');
        $year = Carbon::today()->format('Y');

        if ($request->filled('MONTH')) {
            $month = $request->MONTH;
        }

        if ($request->filled('YEAR')) {
            $year = $request->YEAR;
        }

        $firstDayOfMonth = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $lastDayOfMonth = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $employeeActiveIds = $this->getSalaryPayslipEmployeeIds();   

        $employeeSalary = EmployeeSalary::with('employee')
            ->whereIn('employee_id', $employeeActiveIds)
            ->get();

        $employeePayslip = EmployeePayslip::with('employee')
            ->whereBetween('date_salary', [$firstDayOfMonth, $lastDayOfMonth])
            ->where('status', '<>', 'DELETED')
            ->whereIn('employee_id', $employeeActiveIds)
            ->get();

        $employeeIdsWithPayslip = $employeePayslip->pluck('employee_id');
        $employeeIdsMissingPayslip = $employeeActiveIds->diff($employeeIdsWithPayslip)->values();

        $employeePayslipPrevious = EmployeePayslip::whereIn('employee_id', $employeeIdsMissingPayslip)
            ->where('date_salary', '<', $firstDayOfMonth)
            ->where('status', '<>', 'DELETED')
            ->orderByDesc('date_salary')
            ->get()
            ->unique('employee_id')
            ->values();

        $employeeAttendance = Attendance::select(
                'employee_id',
                DB::raw('count(*) as total_attendance')
            )
            ->whereBetween('date_attendance', [$firstDayOfMonth, $lastDayOfMonth])
            ->where('status', '<>', 'ABSENT')
            ->whereIn('employee_id', $employeeActiveIds)
            ->groupBy('employee_id')
            ->get();

        $employeeAttendanceAbsent = Attendance::select(
                'employee_id',
                DB::raw('count(*) as total_attendance')
            )
            ->whereBetween('date_attendance', [$firstDayOfMonth, $lastDayOfMonth])
            ->where('status', 'ABSENT')
            ->whereIn('employee_id', $employeeActiveIds)
            ->groupBy('employee_id')
            ->get();

        $totalActiveDay = $this->getActiveDay($firstDayOfMonth, $lastDayOfMonth);

        // dd($employeeSalary->first());
        // dd(
        //     DB::table('employee_salaries')
        //         ->select('bpjs_tenaga_kerja_allowance')
        //         ->first()
        // );

        return response()->json([
            'code' => 200,
            'status' => 'success',
            'data' => [
                'totalActiveDay' => $totalActiveDay,
                'employeeSalary' => $employeeSalary,
                'employeePayslip' => $employeePayslip,
                'employeePayslipPrevious' => $employeePayslipPrevious,
                'employeeAttendance' => $employeeAttendance,
                'employeeAttendanceAbsent' => $employeeAttendanceAbsent,
            ],
            'message' => 'Get employee salary data successfully'
        ]);
    }

    public function getEmployeeSalaryDetail(Request $request){

        $user = auth()->user();
        $userId = auth()->user()->id;
        
        $employeeId = 0;
        $month = Carbon::today()->format('n');
        $year = Carbon::today()->format('Y');

        if(isset($request->MONTH)){
            $month = $request->MONTH;
        }

        if(isset($request->YEAR)){
            $year = $request->YEAR;
        }

        if(isset($request->EMPLOYEE_ID)){
            $employeeId = $request->EMPLOYEE_ID;
        }

        $firstDayOfMonth = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $lastDayOfMonth = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $employee = $this->findSalaryPayslipEmployee($employeeId);

        if(!$employee){
            throw new \Exception('Employee not found');
        }

        $employeeSalary = EmployeeSalary::with('employee')->where('employee_id',$employeeId)->first();

        $employeePayslip = EmployeePayslip::with('employee')
            ->where('date_salary','>=',$firstDayOfMonth)
            ->where('date_salary','<=',$lastDayOfMonth)
            ->where('status','<>','DELETED')
        ->where('employee_id',$employeeId)->first();

        $employeePayslipPrevious = null;

        if (!$employeePayslip) {
            $employeePayslipPrevious = EmployeePayslip::where('employee_id', $employeeId)
                ->where('date_salary', '<', $firstDayOfMonth)
                ->where('status', '<>', 'DELETED')
                ->orderByDesc('date_salary')
                ->first();
        }

        $employeeAttendanceAll = Attendance::select('employee_id', DB::raw('count(*) as total_attendance'))
            ->where('date_attendance', '<=', $lastDayOfMonth)
            ->where('date_attendance', '>=', $firstDayOfMonth)
            ->where('status','<>', 'ABSENT')
            ->where('employee_id', $employeeId)
            ->groupBy('employee_id')
        ->get()->pluck('total_attendance');
        
        $employeeAttendanceAll = $employeeAttendanceAll[0] ?? 0;

        $employeeAttendanceAbsent = Attendance::select('employee_id', DB::raw('count(*) as total_attendance'))
            ->where('date_attendance', '<=', $lastDayOfMonth)
            ->where('date_attendance', '>=', $firstDayOfMonth)
            ->where('status','ABSENT')
            ->where('employee_id', $employeeId)
            ->groupBy('employee_id')
        ->get()->pluck('total_attendance');

        $employeeAttendanceAbsent = $employeeAttendanceAbsent[0] ?? 0;

        $employeeAttendanceNotComplete = $employeePayslip?->attendance_incomplete ?? 0;

        $totalActiveDay = $this->getActiveDay($firstDayOfMonth,$lastDayOfMonth);

        return response()->json([
                'code' => 200,
                'status' => 'success',
                'data' => [
                    'totalActiveDay'    => $totalActiveDay,
                    'employee'          => $employee,
                    'employeeSalary'    => $employeeSalary,
                    'employeePayslip'   => $employeePayslip,
                    'employeePayslipPrevious'   => $employeePayslipPrevious,
                    'employeeAttendanceAll'     => $employeeAttendanceAll,
                    'employeeAttendanceAbsent'  => $employeeAttendanceAbsent,
                    'employeeAttendanceNotComplete'  => $employeeAttendanceNotComplete
                ],
                'message' => 'Get employee salary detail successfully'
        ]);

    }
    
    public function saveEmployeeSalaryByYearMonth(Request $request){
        try {
            DB::beginTransaction();

            $request->validate([
                'employee_id' => 'required|integer',
                'year' => 'required|integer',
                'month' => 'required|integer',

                'basic_salary' => 'required|integer',
                'positional_allowance' => 'required|integer',
                'transportation_allowance' => 'required|integer',
                'attendance_allowance' => 'required|integer|min:0',
                'overtime_allowance' => 'required|integer|min:0',
                'bpjs_allowance' => 'required|integer',
                'bpjs_tenaga_kerja_allowance' => 'required|integer',
                'pension_allowance' => 'required|integer',

                'kompensasi_pkwt' => 'required|integer',
                'thr' => 'required|integer',

                'deduction_absent' => 'required|integer',
                'deduction_late' => 'required|integer',
                'deduction_bpjs_kesehatan' => 'required|integer',
                'deduction_bpjs_tenaga_kerja' => 'required|integer',
                'deduction_bpjs_dana_pensiun' => 'required|integer',
                'deduction_pph21' => 'required|integer',
                'deduction_cooperative' => 'required|integer',
                'deduction_other' => 'nullable|integer',

                'active_day' => 'required|integer',
                'working_day' => 'required|integer',
                'meal_day' => 'required|integer',
                'attendance_not_complete' => 'nullable|integer|min:0',
            ]);

            $employee = $this->findSalaryPayslipEmployee((int) $request->employee_id);

            if(!$employee){
                throw new \Exception('Employee not found');
            }
            
            $employeeSalary = EmployeeSalary::with('employee')->where('employee_id',$employee->id)->first();

            if(!$employeeSalary){
                throw new \Exception('Employee salary not setup');
            }

            
        
            
            $month = $request->month;
            $year = $request->year;
            
            $dateSalary = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

            $firstDayOfMonth = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
            $lastDayOfMonth = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
            
            $employeeAttendanceNotComplete = $request->filled('attendance_not_complete')
                ? (int) $request->attendance_not_complete
                : 0;

            
            $salaryData['employee_id'] = $employee->id;
            $salaryData['date_salary'] = $dateSalary;
            $salaryData['total_day_active'] = $request->active_day;
            $salaryData['total_working_day'] = $request->working_day;
            $salaryData['total_working_day_meal'] = $request->meal_day;
            $salaryData['attendance_incomplete'] = $employeeAttendanceNotComplete;

            $salaryData['basic_salary'] = $request->basic_salary;
            $salaryData['positional_allowance'] = $request->positional_allowance;
            $salaryData['transportation_allowance'] = $request->transportation_allowance;
            $salaryData['attendance_allowance'] = $request->attendance_allowance;
            $salaryData['overtime_allowance'] = $request->overtime_allowance;
            $salaryData['bpjs_allowance'] = $request->bpjs_allowance;
            $salaryData['bpjs_tenaga_kerja_allowance'] = $request->bpjs_tenaga_kerja_allowance;
            $salaryData['pension_allowance'] = $request->pension_allowance;

            $salaryData['thr'] = $request->thr;
            $salaryData['kompensasi_pkwt'] = $request->kompensasi_pkwt;

            $salaryData['deduction_absent'] = $request->deduction_absent;
            $salaryData['deduction_late'] = $request->deduction_late;
            $salaryData['deduction_bpjs_kesehatan'] = $request->deduction_bpjs_kesehatan;
            $salaryData['deduction_bpjs_tenaga_kerja'] = $request->deduction_bpjs_tenaga_kerja;
            $salaryData['deduction_bpjs_dana_pensiun'] = $request->deduction_bpjs_dana_pensiun;
            $salaryData['deduction_pph21'] = $request->deduction_pph21;
            $salaryData['deduction_cooperative'] = $request->deduction_cooperative;
            $salaryData['deduction_other'] = $request->deduction_other;

            $totalDeduction = intVal($request->deduction_absent)
                + intVal($request->deduction_late)
                + intVal($request->deduction_bpjs_kesehatan)
                + intVal($request->deduction_bpjs_tenaga_kerja)
                + intVal($request->deduction_bpjs_dana_pensiun)
                + intVal($request->deduction_pph21)
                + intVal($request->deduction_cooperative)
                + intVal($request->deduction_other);

            $salaryData['deduction'] = $totalDeduction;

            $salaryData['take_home_pay'] = $request->basic_salary
                - intVal($employeeAttendanceNotComplete)
                - $totalDeduction
                + $request->positional_allowance
                + $request->transportation_allowance
                + $request->attendance_allowance
                + $request->overtime_allowance
                + $request->bpjs_allowance
                + $request->bpjs_tenaga_kerja_allowance
                + $request->pension_allowance
                + $request->kompensasi_pkwt
                + $request->thr;

            $salaryData['prorate_basic_salary'] = $request->basic_salary;
            $salaryData['prorate_positional_allowance'] = $request->positional_allowance;
            $salaryData['prorate_transportation_allowance'] = $request->transportation_allowance;
            $salaryData['prorate_bpjs_allowance'] = $request->bpjs_allowance;
            $salaryData['prorate_bpjs_tenaga_kerja_allowance'] = $request->bpjs_tenaga_kerja_allowance;
            $salaryData['prorate_pension_allowance'] = $request->pension_allowance;
           
            $salaryData['note'] = $request->note;

            $salaryData['status'] = 'ACTIVE';

            $salaryData['bank_name'] = $employeeSalary->bank_name;
            $salaryData['bank_account_number'] = $employeeSalary->bank_account_number;

            $salaryData['updated_by'] = auth()->id();

            EmployeePayslip::updateOrCreate(
                [
                    'employee_id' => $employee->id,
                    'date_salary' => $dateSalary,
                ],
                $salaryData
            );

            DB::commit();

            return response()->json([
                'code' => 200,
                'status' => 'success',
                'data' => [],
                'message' => 'Update employee salary detail successfully'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            
            return response()->json([
                'code' => 500,
                'status' => 'error',
                'data' => [],
                'message' => $e->getMessage()
            ], 500);
        }
    }
    
    public function recallEmployeePayslipByYearMonth(Request $request){
        try {
            DB::beginTransaction();

            $request->validate([
                'employee_id' => 'required|integer',
                'year' => 'required|integer',
                'month' => 'required|integer'
            ]);

            $userId = auth()->user()->id;
            $employee = $this->findSalaryPayslipEmployee((int) $request->employee_id);

            if(!$employee){
                throw new \Exception('Employee not found');
            }
            
            $employeeSalary = EmployeeSalary::with('employee')->where('employee_id',$employee->id)->first();

            if(!$employeeSalary){
                throw new \Exception('Employee sala ry not setup');
            }          
        
            
            $month = $request->month;
            $year = $request->year;
            
            $dateSalary = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

            $firstDayOfMonth = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
            $lastDayOfMonth = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
            
            $employeePayslip = EmployeePayslip::where('employee_id',$employee->id)
            ->where('date_salary',$dateSalary)
            ->first();

            if(!$employeePayslip){
                throw new \Exception('Employee Payslip not generate');
            }

            $employeePayslip->date_payslip_send = DB::raw('null');
            $employeePayslip->status = 'PAYSLIP_RECALLED';
            $employeePayslip->updated_by = $userId;
            $employeePayslip->save();

            DB::commit();

            return response()->json([
                'code' => 200,
                'status' => 'success',
                'data' => [],
                'message' => 'Employee payslip succesfully recalled'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            
            return response()->json([
                'code' => 500,
                'status' => 'error',
                'data' => [],
                'message' => $e->getMessage()
            ], 500);
        }
    }
    public function sendEmployeePayslipByYearMonth(Request $request){
        try {
            DB::beginTransaction();

            $request->validate([
                'employee_id' => 'required|integer',
                'year' => 'required|integer',
                'month' => 'required|integer'
            ]);

            $userId = auth()->user()->id;
            $employee = $this->findSalaryPayslipEmployee((int) $request->employee_id);

            if(!$employee){
                throw new \Exception('Employee not found');
            }
            
            $employeeSalary = EmployeeSalary::with('employee')->where('employee_id',$employee->id)->first();

            if(!$employeeSalary){
                throw new \Exception('Employee salary not setup');
            }          
        
            
            $month = $request->month;
            $year = $request->year;
            
            $dateSalary = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

            $firstDayOfMonth = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
            $lastDayOfMonth = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
            
            $employeePayslip = EmployeePayslip::where('employee_id',$employee->id)
            ->where('date_salary',$dateSalary)
            ->first();

            if(!$employeePayslip){
                throw new \Exception('Employee Payslip not generate');
            }

            $this->fillBlankPayslipValuesWithZero($employeePayslip);
            $employeePayslip->date_payslip_send = DB::raw('now()');
            $employeePayslip->status = 'PAYSLIP_SENT';
            $employeePayslip->updated_by = $userId;
            $employeePayslip->save();

            // Notify employee that payslip has been sent
            try {
                NotificationController::createUserNotification(
                    employeeId: $employee->id,
                    type: 'payslip_sent',
                    title: 'Salary Payslip',
                    message: 'Your salary payslip for ' . $dateSalary . ' is now available for review.',
                    createdBy: $userId
                );
            } catch (\Throwable $e) {
                // Do not block sending payslip if notification fails
            }

            DB::commit();

            return response()->json([
                'code' => 200,
                'status' => 'success',
                'data' => [],
                'message' => 'Employee payslip succesfully sent'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            
            return response()->json([
                'code' => 500,
                'status' => 'error',
                'data' => [],
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function sendAllEmployeePayslipsByYearMonth(Request $request)
    {
        if (!$this->canManagePayslips()) {
            abort(403);
        }

        $validated = $request->validate([
            'year' => 'required|integer|min:2000|max:2100',
            'month' => 'required|integer|min:1|max:12',
        ]);

        $dateSalary = Carbon::create($validated['year'], $validated['month'], 1)
            ->endOfMonth()
            ->toDateString();
        $employeeIds = $this->getSalaryPayslipEmployeeIds();
        $eligibleCount = $employeeIds->count();
        $userId = auth()->id();

        $payslips = EmployeePayslip::with([
                'employee.department', 'employee.partner', 'employee.division',
            ])
            ->whereIn('employee_id', $employeeIds)
            ->where('date_salary', $dateSalary)
            ->where('status', '<>', 'DELETED')
            ->get();

        if ($payslips->isEmpty()) {
            return response()->json([
                'code' => 422,
                'status' => 'error',
                'data' => [
                    'sent_count' => 0,
                    'skipped_count' => $eligibleCount,
                ],
                'message' => __('salary.no_calculated_payslips'),
            ], 422);
        }

        $savedCount = 0;
        $archiveOwnerId = auth()->user()?->employee?->id;

        DB::transaction(function () use ($payslips, $dateSalary, $userId, $archiveOwnerId, $validated, &$savedCount) {
            foreach ($payslips as $payslip) {
                $this->fillBlankPayslipValuesWithZero($payslip);
                $payslip->date_payslip_send = now();
                $payslip->status = 'PAYSLIP_SENT';
                $payslip->updated_by = $userId;
                $payslip->save();

                try {
                    NotificationController::createUserNotification(
                        employeeId: $payslip->employee_id,
                        type: 'payslip_sent',
                        title: 'Salary Payslip',
                        message: 'Your salary payslip for ' . $dateSalary . ' is now available for review.',
                        createdBy: $userId
                    );
                } catch (\Throwable $e) {
                    // A notification failure must not block payslip delivery.
                }
            }

            // Each payslip belongs in the employee's own Documents folder so it
            // is available to that employee after it has been sent.
            $savedCount = $this->savePayslipsToEmployeeDocuments(
                $payslips,
                (int) $validated['year'],
                (int) $validated['month'],
                $userId,
                $archiveOwnerId ? (int) $archiveOwnerId : null
            );
        });

        $sentCount = $payslips->count();
        $skippedCount = max(0, $eligibleCount - $sentCount);

        return response()->json([
            'code' => 200,
            'status' => 'success',
            'data' => [
                'sent_count' => $sentCount,
                'skipped_count' => $skippedCount,
                'saved_count' => $savedCount,
            ],
            'message' => __('salary.bulk_send_result', [
                'sent' => $sentCount,
                'skipped' => $skippedCount,
            ]),
        ]);
    }
    
    public function saveAllPayslipsToDocuments(Request $request)
    {
        if (!$this->canManagePayslips()) {
            abort(403);
        }

        $validated = $request->validate([
            'year' => 'required|integer|min:2000|max:2100',
            'month' => 'required|integer|min:1|max:12',
        ]);
        $year = (int) $validated['year'];
        $month = (int) $validated['month'];
        $period = Carbon::create($year, $month, 1);
        $firstDay = $period->copy()->startOfMonth()->toDateString();
        $lastDay = $period->copy()->endOfMonth()->toDateString();

        $eligibleEmployeeIds = $this->getSalaryPayslipEmployeeIds();
        $payslips = EmployeePayslip::with([
                'employee.department', 'employee.partner', 'employee.division',
                'employee.job', 'employee.grade',
            ])
            ->whereIn('employee_id', $eligibleEmployeeIds)
            ->whereYear('date_salary', $year)
            ->whereMonth('date_salary', $month)
            ->where(function ($query) {
                $query->whereNull('status')->orWhere('status', '<>', 'DELETED');
            })
            ->get();

        if ($payslips->isEmpty()) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'saved_count' => 0,
                    'skipped_count' => $eligibleEmployeeIds->count(),
                ],
                'message' => __('salary.payslips_saved_to_documents_result', [
                    'saved' => 0,
                    'skipped' => $eligibleEmployeeIds->count(),
                ]),
            ]);
        }

        $actorId = (int) auth()->id();
        $savedCount = 0;

        DB::transaction(function () use ($payslips, $actorId, $year, $month, &$savedCount) {
            $savedCount = $this->savePayslipsToEmployeeDocuments($payslips, $year, $month, $actorId);
        });

        return response()->json([
            'status' => 'success',
            'data' => [
                'saved_count' => $savedCount,
                'skipped_count' => max(0, $eligibleEmployeeIds->count() - $savedCount),
            ],
            'message' => __('salary.payslips_saved_to_documents_result', [
                'saved' => $savedCount,
                'skipped' => max(0, $eligibleEmployeeIds->count() - $savedCount),
            ]),
        ]);
    }

    /** Store a copy below each employee: employee / Payslip / year / month / file. */
    private function savePayslipsToEmployeeDocuments($payslips, int $year, int $month, int $actorId, ?int $archiveOwnerId = null): int
    {
        $firstDay = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $lastDay = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
        $monthName = Carbon::create($year, $month, 1)->locale('id')->translatedFormat('F');
        $savedCount = 0;

        foreach ($payslips as $employeePayslip) {
            $employee = $employeePayslip->employee;
            if (!$employee) {
                continue;
            }

            // Employee documents are rooted at the employee's existing folder
            // (which already contains CV and other documents), not beside it.
            $employeeRootFolder = $this->findOrCreatePayslipFolder($employee->id, null, $employee->name, $actorId);
            $legacyPayslipRoot = DocumentFolders::where('employee_id', $employee->id)
                ->whereNull('parent_folder_id')
                ->whereRaw('LOWER(folder_name) = ?', ['payslip'])
                ->first();
            if ($legacyPayslipRoot) {
                $legacyPayslipRoot->update([
                    'parent_folder_id' => $employeeRootFolder->id,
                    'updated_by' => $actorId,
                ]);
            }

            $payslipFolder = $this->findOrCreatePayslipFolder($employee->id, $employeeRootFolder->id, 'Payslip', $actorId);
            $yearFolder = $this->findOrCreatePayslipFolder($employee->id, $payslipFolder->id, (string) $year, $actorId);
            $monthFolder = $this->findOrCreatePayslipFolder($employee->id, $yearFolder->id, $monthName, $actorId, [str_pad((string) $month, 2, '0', STR_PAD_LEFT), (string) $month]);

            $pdfContent = Pdf::loadView('employee.view_payslip', $this->payslipPdfData($employee, $employeePayslip, $year, $month, $firstDay, $lastDay))
                ->setPaper('A4', 'portrait')
                ->output();
            $directory = public_path('file/documents/' . $monthFolder->id);
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new \RuntimeException('Unable to create payslip document directory.');
            }

            $storedName = "payslip_{$employee->id}_{$year}_" . str_pad((string) $month, 2, '0', STR_PAD_LEFT) . '.pdf';
            $relativePath = 'file/documents/' . $monthFolder->id . '/' . $storedName;
            if (file_put_contents(public_path($relativePath), $pdfContent) === false) {
                throw new \RuntimeException('Unable to save payslip PDF.');
            }

            Document::updateOrCreate(
                ['employee_id' => $employee->id, 'folder_id' => $monthFolder->id, 'file_name' => 'Payslip - ' . $this->safeDocumentName($employee->name, (string) $employee->id) . '.pdf'],
                ['file_path' => $relativePath, 'file_type' => 'application/pdf', 'file_size' => strlen($pdfContent), 'created_by' => $actorId, 'updated_by' => $actorId]
            );
            $employeePayslip->payslip_path = $relativePath;
            $employeePayslip->save();

            if ($archiveOwnerId !== null) {
                $this->savePayslipToAdminArchive(
                    $employee,
                    $pdfContent,
                    $year,
                    $month,
                    $monthName,
                    $actorId,
                    $archiveOwnerId
                );
            }
            $savedCount++;
        }

        return $savedCount;
    }

    /** Store the admin-facing copy: Payslip / Department / Partner / Site / Employee / year / month. */
    private function savePayslipToAdminArchive(
        Employee $employee,
        string $pdfContent,
        int $year,
        int $month,
        string $monthName,
        int $actorId,
        int $archiveOwnerId
    ): void {
        $departmentName = $this->safeDocumentName($employee->department?->name_department, 'Tanpa Department');
        $partnerName = $this->safeDocumentName($employee->partner?->partner_name, 'Tanpa Partner');
        $siteName = $this->safeDocumentName($employee->division?->name_division, 'Tanpa Site');
        $employeeName = $this->safeDocumentName($employee->name, (string) $employee->id);

        $payslipFolder = $this->findOrCreatePayslipFolder($archiveOwnerId, null, 'Payslip', $actorId);
        $departmentFolder = $this->findOrCreatePayslipFolder($archiveOwnerId, $payslipFolder->id, $departmentName, $actorId);
        $partnerFolder = $this->findOrCreatePayslipFolder($archiveOwnerId, $departmentFolder->id, $partnerName, $actorId);
        $siteFolder = $this->findOrCreatePayslipFolder($archiveOwnerId, $partnerFolder->id, $siteName, $actorId);
        $employeeFolder = $this->findOrCreatePayslipFolder($archiveOwnerId, $siteFolder->id, $employeeName, $actorId);
        $yearFolder = $this->findOrCreatePayslipFolder($archiveOwnerId, $employeeFolder->id, (string) $year, $actorId);
        $monthFolder = $this->findOrCreatePayslipFolder($archiveOwnerId, $yearFolder->id, $monthName, $actorId, [str_pad((string) $month, 2, '0', STR_PAD_LEFT), (string) $month]);

        $directory = public_path('file/documents/' . $monthFolder->id);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create admin payslip archive directory.');
        }

        $storedName = "payslip_{$employee->id}_{$year}_" . str_pad((string) $month, 2, '0', STR_PAD_LEFT) . '.pdf';
        $relativePath = 'file/documents/' . $monthFolder->id . '/' . $storedName;
        if (file_put_contents(public_path($relativePath), $pdfContent) === false) {
            throw new \RuntimeException('Unable to save admin payslip archive PDF.');
        }

        Document::updateOrCreate(
            ['employee_id' => $archiveOwnerId, 'folder_id' => $monthFolder->id, 'file_name' => 'Payslip - ' . $employeeName . '.pdf'],
            ['file_path' => $relativePath, 'file_type' => 'application/pdf', 'file_size' => strlen($pdfContent), 'created_by' => $actorId, 'updated_by' => $actorId]
        );
    }

    public function exportPayslipsExcel(Request $request)
    {
        if (!$this->canManagePayslips()) {
            abort(403);
        }
        $validated = $request->validate(['year' => 'required|integer|min:2000|max:2100', 'month' => 'required|integer|min:1|max:12']);
        $year = (int) $validated['year'];
        $month = (int) $validated['month'];
        $payslips = EmployeePayslip::with(['employee.department', 'employee.division', 'employee.job'])
            ->whereIn('employee_id', $this->getSalaryPayslipEmployeeIds())
            ->whereYear('date_salary', $year)->whereMonth('date_salary', $month)
            ->where('status', '<>', 'DELETED')->orderBy('employee_id')->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Payslip');
        $headers = ['No', 'Employee ID', 'Nama Karyawan', 'Department', 'Site', 'Jabatan', 'Periode', 'Gaji Pokok', 'Tunjangan Jabatan', 'Tunjangan Kehadiran', 'Lembur', 'Tunjangan BPJS', 'Tunjangan BPJS TK', 'Tunjangan Pensiun', 'THR', 'Kompensasi PKWT', 'Total Potongan', 'Take Home Pay', 'Status'];
        $sheet->fromArray($headers, null, 'A1');
        $sheet->getStyle('A1:S1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        foreach ($payslips as $index => $payslip) {
            $employee = $payslip->employee;
            $sheet->fromArray([[$index + 1, $employee?->employee_niks ?? $employee?->id, $employee?->name, $employee?->department?->name_department, $employee?->division?->name_division, $employee?->job?->job_name, Carbon::create($year, $month, 1)->translatedFormat('F Y'), $payslip->basic_salary, $payslip->positional_allowance, $payslip->attendance_allowance, $payslip->overtime_allowance, $payslip->bpjs_allowance, $payslip->bpjs_tenaga_kerja_allowance, $payslip->pension_allowance, $payslip->thr, $payslip->kompensasi_pkwt, $payslip->deduction, $payslip->take_home_pay, $payslip->status]], null, 'A' . ($index + 2));
        }
        foreach (range('A', 'S') as $column) { $sheet->getColumnDimension($column)->setAutoSize(true); }
        $sheet->getStyle('H2:R' . max(2, $payslips->count() + 1))->getNumberFormat()->setFormatCode('#,##0');
        $fileName = 'payslip_' . $year . '_' . str_pad((string) $month, 2, '0', STR_PAD_LEFT) . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) { (new Xlsx($spreadsheet))->save('php://output'); }, $fileName, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function findOrCreatePayslipFolder(
        int $employeeId,
        ?int $parentId,
        string $name,
        int $actorId,
        array $legacyNames = []
    ): DocumentFolders
    {
        $folder = DocumentFolders::where('employee_id', $employeeId)
            ->where('parent_folder_id', $parentId)
            ->whereIn('folder_name', array_values(array_unique(array_merge([$name], $legacyNames))))
            ->first();

        if ($folder) {
            $folder->update([
                'folder_name' => $name,
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]);

            return $folder;
        }

        return DocumentFolders::create([
            'employee_id' => $employeeId,
            'parent_folder_id' => $parentId,
            'folder_name' => $name,
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ]);
    }

    private function safeDocumentName(?string $value, string $fallback): string
    {
        $value = preg_replace('/[\\\\\/:*?"<>|]+/u', '-', trim((string) $value)) ?? '';
        $value = trim($value, ". \t\n\r\0\x0B");
        return $value !== '' ? $value : $fallback;
    }

    private function payslipPdfData(Employee $employee, EmployeePayslip $payslip, int $year, int $month, string $firstDay, string $lastDay): array
    {
        $attendance = Attendance::whereBetween('date_attendance', [$firstDay, $lastDay])
            ->where('employee_id', $employee->id);
        $workPeriod = '';
        if ($employee->hire_date) {
            $months = Carbon::parse($employee->hire_date)->diffInMonths(Carbon::create($year, $month, 1));
            $workPeriod = intval($months / 12) . ' Tahun ' . intval($months % 12) . ' Bulan';
        }
        $leave = fn (string $type) => EmployeeLeaveRequest::whereBetween('start_date', [$firstDay, $lastDay])
            ->where('employee_id', $employee->id)
            ->where('leave_type', $type)
            ->where('status', 'APPROVED')
            ->sum('day_amount');

        return [
            'workPeriod' => $workPeriod,
            'downloadPayslip' => 1,
            'yearSalary' => $year,
            'dateSalary' => Carbon::create($year, $month, 1)->format('F Y'),
            'totalActiveDay' => $this->getActiveDay($firstDay, $lastDay),
            'employee' => $employee,
            'employeeSalary' => EmployeeSalary::with('employee')->where('employee_id', $employee->id)->first(),
            'employeePayslip' => $payslip,
            'employeeAttendanceAll' => collect([(clone $attendance)->where('status', '<>', 'ABSENT')->count()]),
            'employeeAttendanceAbsent' => collect([(clone $attendance)->where('status', 'ABSENT')->count()]),
            'employeeAttendanceNotComplete' => $payslip->attendance_incomplete ?? 0,
            'employeeLeaveSick' => $leave('SICK'),
            'employeeAnnualLeave' => $leave('ANNUAL_LEAVE'),
        ];
    }

    public function viewPayslip($employeeId,$year,$month){
    
        
        $firstDayOfMonth = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $lastDayOfMonth = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $employee = Employee::with('department','division','job','grade')->where('id',$employeeId)->first();

        if(!$employee){
            return '<h4>Employee not found</h4>';
        }


        $employeePayslip = EmployeePayslip::with('employee')
            ->where('date_salary','>=',$firstDayOfMonth)
            ->where('date_salary','<=',$lastDayOfMonth)
            ->where('status','ACTIVE')
        ->where('employee_id',$employeeId)->first();

        if(!$employeePayslip){
            return '<h4>Payslip not generate</h4>';
        }

        $employeeSalary = EmployeeSalary::with('employee')->where('employee_id',$employeeId)->first();


        $employeeAttendanceAll = Attendance::select('employee_id', DB::raw('count(*) as total_attendance'))
            ->where('date_attendance', '<=', $lastDayOfMonth)
            ->where('date_attendance', '>=', $firstDayOfMonth)
            ->where('status','<>', 'ABSENT')
            ->where('employee_id', $employeeId)
            ->groupBy('employee_id')
        ->get();

        $employeeAttendanceAbsent = Attendance::select('employee_id', DB::raw('count(*) as total_attendance'))
            ->where('date_attendance', '<=', $lastDayOfMonth)
            ->where('date_attendance', '>=', $firstDayOfMonth)
            ->where('status','ABSENT')
            ->where('employee_id', $employeeId)
            ->groupBy('employee_id')
        ->get();

        $totalActiveDay = $this->getActiveDay($firstDayOfMonth,$lastDayOfMonth);

        $dateSalary = Carbon::create($year, $month, 1)->format('F Y');
        
        return view('employee.view_payslip',[
            'downloadPayslip'   => 0,
            'yearSalary'       => $year,
            'dateSalary'       => $dateSalary,
            'totalActiveDay'    => $totalActiveDay,
            'employee'          => $employee,
            'employeeSalary'    => $employeeSalary,
            'employeePayslip'   => $employeePayslip,
            'employeeAttendanceAll'     => $employeeAttendanceAll,
            'employeeAttendanceAbsent'  => $employeeAttendanceAbsent
        ]);
            
    }
    
    public function getActiveDay(string $startDateString, string $endDateString): int {
        $startDate = Carbon::parse($startDateString);
        $endDate = Carbon::parse($endDateString);

        if ($startDate->greaterThan($endDate)) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $count = 0;

        $currentDate = $startDate->copy();

        while ($currentDate->lessThanOrEqualTo($endDate)) {
            
            if ($currentDate->isWeekday()) {
                $count++;
            }

            $currentDate->addDay();
        }

        return $count;
        
    }
    
}
