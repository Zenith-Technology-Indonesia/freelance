<?php

namespace App\Http\Controllers;

use App\Models\AttendancePhotographicEvidence;
use App\Models\AttendanceTracking;
use App\Models\Employee;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class AttendanceListController extends Controller
{
    private function ensureAccess(): void
    {
        $user = auth()->user();
        $employee = $user?->employee;
        $userType = strtoupper((string) ($user?->user_type ?? ''));
        $isManagementHr = $employee
            && (int) $employee->department_id === 1
            && (int) $employee->division_id === 1;

        abort_unless(
            $isManagementHr || in_array($userType, ['SUPERADMIN', 'ADMINISTRATOR', 'ADMIN'], true),
            403
        );
    }

    private function scopedEmployees(): Builder
    {
        $user = auth()->user();
        $userType = strtoupper((string) ($user?->user_type ?? ''));

        $query = Employee::query()
            ->where('status', 'ACTIVE')
            ->whereHas('user', function (Builder $query) {
                $query->whereNotIn('user_role', ['GENERAL_MANAGER', 'CEO'])
                    ->where(function ($query) {
                        $query->whereNull('user_type')
                            ->orWhereNotIn(
                                \Illuminate\Support\Facades\DB::raw('UPPER(TRIM(user_type))'),
                                ['ADMIN', 'ADMINISTRATOR', 'SUPERADMIN']
                            );
                    });
            });

        if ($userType !== 'SUPERADMIN') {
            $query->where('department_id', $user?->employee?->department_id ?? 0);
        }

        return $query;
    }

    private function employeeListQuery(Carbon $date, string $search = ''): Builder
    {
        $query = $this->scopedEmployees()->with([
            'department',
            'partner',
            'division',
            'officeModel',
            'shift',
            'shifts' => function ($query) use ($date) {
                $query->whereDate('date_shift', $date->toDateString())->with('shift');
            },
            'attendances' => function ($query) use ($date) {
                $query->whereDate('date_attendance', $date->toDateString())
                    ->with(['attendanceTrackings' => function ($trackingQuery) {
                        $trackingQuery->orderBy('date_time')->orderBy('id');
                    }]);
            },
            'photographicEvidences' => function ($query) use ($date) {
                $query->whereDate('attendance_date', $date->toDateString());
            },
        ])->whereHas('attendances', function (Builder $attendanceQuery) use ($date) {
            $attendanceQuery->whereDate('date_attendance', $date->toDateString());
        });

        if ($search !== '') {
            $query->where(function ($query) use ($search) {
                $query->where('name', 'like', '%' . $search . '%')
                    ->orWhere('email', 'like', '%' . $search . '%')
                    ->orWhereHas('department', function (Builder $relation) use ($search) {
                        $relation->where('name_department', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('partner', function (Builder $relation) use ($search) {
                        $relation->where('partner_name', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('division', function (Builder $relation) use ($search) {
                        $relation->where('name_division', 'like', '%' . $search . '%');
                    });
            });
        }

        return $query->orderBy('name');
    }

    private function dateFromRequest(Request $request): Carbon
    {
        $request->validate([
            'date' => 'sometimes|date',
        ]);

        return Carbon::parse($request->input('date', Carbon::today()->toDateString()))->startOfDay();
    }

    private function imageUrl(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        if (preg_match('/^https?:\/\//i', $path)) {
            return $path;
        }

        return asset(ltrim($path, '/'));
    }

    private function trackingImage(?AttendanceTracking $tracking): ?string
    {
        $images = $tracking?->image;
        $path = is_array($images) ? ($images[0] ?? null) : $images;

        return is_string($path) && $path !== '' ? $this->imageUrl($path) : null;
    }

    private function localImagePath(?string $imageUrl): ?string
    {
        if (!$imageUrl) {
            return null;
        }

        $path = preg_match('/^https?:\/\//i', $imageUrl)
            ? parse_url($imageUrl, PHP_URL_PATH)
            : $imageUrl;
        if (!is_string($path) || $path === '') {
            return null;
        }

        $publicRoot = realpath(public_path());
        $filePath = realpath(public_path(ltrim(rawurldecode($path), '/')));
        if (!$publicRoot || !$filePath || !is_file($filePath)) {
            return null;
        }

        $rootPrefix = rtrim($publicRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strncasecmp($filePath, $rootPrefix, strlen($rootPrefix)) !== 0) {
            return null;
        }

        $imageInfo = @getimagesize($filePath);
        if (!$imageInfo || !in_array($imageInfo['mime'] ?? '', ['image/jpeg', 'image/png', 'image/gif'], true)) {
            return null;
        }

        return $filePath;
    }

    private function rowForEmployee(Employee $employee): array
    {
        $attendance = $employee->attendances->first();
        $trackings = $attendance?->attendanceTrackings ?? collect();
        $checkInTracking = $trackings->firstWhere('type', 'check_in');
        $checkOutTracking = $trackings->where('type', 'check_out')->last();
        $employeeShift = $employee->shifts->first()?->shift ?? $employee->shift;

        $shiftTitle = $employeeShift?->title;
        $shiftStart = $attendance?->shift_time_start ?: $employeeShift?->time_start;
        $shiftEnd = $attendance?->shift_time_end ?: $employeeShift?->time_end;
        $shiftTime = $shiftStart && $shiftEnd
            ? substr((string) $shiftStart, 0, 5) . ' - ' . substr((string) $shiftEnd, 0, 5)
            : null;

        return [
            'id' => $employee->id,
            'name' => $employee->name,
            'email' => $employee->email,
            'photo_url' => $this->imageUrl($employee->photo) ?? asset('asset/img/avatar.png'),
            'check_in_time' => $attendance?->time_in,
            'check_out_time' => $attendance?->time_out,
            'shift' => trim(implode(' - ', array_filter([$shiftTitle, $shiftTime]))),
            'department' => $employee->department?->name_department,
            'partner' => $employee->partner?->partner_name,
            'check_in_photo' => $this->trackingImage($checkInTracking),
            'check_out_photo' => $this->trackingImage($checkOutTracking),
            'division' => $employee->division?->name_division,
            'office' => $employee->officeModel?->name,
            'marital_status' => $employee->status_kawin,
            'status' => $employee->status,
            'evidence_url' => $this->imageUrl($employee->photographicEvidences->first()?->image_path),
            'employee_id' => $employee->id,
        ];
    }

    public function showPage()
    {
        $this->ensureAccess();

        return view('attendance_list.attendance_list');
    }

    public function getData(Request $request)
    {
        $this->ensureAccess();
        $date = $this->dateFromRequest($request);
        $search = trim((string) $request->input('search', ''));
        $perPage = (int) $request->input('per_page', 10);
        if (!in_array($perPage, [10, 20, 50, 100], true)) {
            $perPage = 10;
        }

        $employees = $this->employeeListQuery($date, $search)
            ->paginate($perPage, ['*'], 'page', max((int) $request->input('page', 1), 1));

        return response()->json([
            'data' => $employees->getCollection()
                ->map(fn (Employee $employee) => $this->rowForEmployee($employee))
                ->values(),
            'pagination' => [
                'current_page' => $employees->currentPage(),
                'last_page' => $employees->lastPage(),
                'from' => $employees->firstItem(),
                'to' => $employees->lastItem(),
                'total' => $employees->total(),
            ],
        ]);
    }

    public function savePhotographicEvidence(Request $request)
    {
        $this->ensureAccess();
        $validated = $request->validate([
            'employee_id' => 'required|integer',
            'date' => 'required|date',
            'photographic_evidence' => 'required|image|mimes:jpeg,png,jpg,webp|max:10240',
        ]);

        $employee = $this->scopedEmployees()->whereKey($validated['employee_id'])->firstOrFail();
        $date = Carbon::parse($validated['date'])->toDateString();

        $destinationPath = public_path('file/attendance/evidence');
        if (!is_dir($destinationPath) && !mkdir($destinationPath, 0755, true) && !is_dir($destinationPath)) {
            throw new \RuntimeException('Unable to create the attendance evidence directory.');
        }

        $image = $request->file('photographic_evidence');
        $fileName = 'ATTENDANCE_EVIDENCE_' . $employee->id . '_' . Str::uuid() . '.' . $image->extension();
        $image->move($destinationPath, $fileName);

        $evidence = AttendancePhotographicEvidence::updateOrCreate(
            [
                'employee_id' => $employee->id,
                'attendance_date' => $date,
            ],
            [
                'image_path' => 'file/attendance/evidence/' . $fileName,
            ]
        );

        return response()->json([
            'message' => __('attendance_list.photo_saved'),
            'evidence_url' => $this->imageUrl($evidence->image_path),
        ]);
    }

    public function export(Request $request)
    {
        $this->ensureAccess();
        $date = $this->dateFromRequest($request);
        $search = trim((string) $request->input('search', ''));
        $employees = $this->employeeListQuery($date, $search)->get();

        $headers = [
            __('attendance_list.employee'),
            __('attendance_list.check_in'),
            __('attendance_list.check_out'),
            __('attendance_list.shift'),
            __('attendance_list.department'),
            __('attendance_list.partner'),
            __('attendance_list.check_in_photo'),
            __('attendance_list.check_out_photo'),
            __('attendance_list.site'),
            __('attendance_list.office'),
            __('attendance_list.marital_status'),
            __('attendance_list.status'),
            __('attendance_list.photographic_evidence'),
        ];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($headers as $index => $header) {
            $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);
            $sheet->setCellValueExplicit($column . '1', $header, DataType::TYPE_STRING);
            if (in_array($column, ['G', 'H', 'M'], true)) {
                $sheet->getColumnDimension($column)->setWidth(20);
            } else {
                $sheet->getColumnDimension($column)->setAutoSize(true);
            }
        }

        $sheet->getStyle('A1:M1')->getFont()->setBold(true);
        $sheet->getStyle('A1:M1')->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFE8F4E9');
        $sheet->getStyle('A1:M1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $rowNumber = 2;
        foreach ($employees as $employee) {
            $row = $this->rowForEmployee($employee);
            $sheet->getRowDimension($rowNumber)->setRowHeight(60);
            $values = [
                $row['name'] . ($row['email'] ? ' (' . $row['email'] . ')' : ''),
                $row['check_in_time'] ? substr((string) $row['check_in_time'], 0, 5) : '',
                $row['check_out_time'] ? substr((string) $row['check_out_time'], 0, 5) : '',
                $row['shift'],
                $row['department'] ?? '',
                $row['partner'] ?? '',
                '',
                '',
                $row['division'] ?? '',
                $row['office'] ?? '',
                $row['marital_status'] ?? '',
                $row['status'] ?? '',
                '',
            ];

            foreach ($values as $index => $value) {
                $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);
                $sheet->setCellValueExplicit($column . $rowNumber, (string) $value, DataType::TYPE_STRING);
            }
            foreach ([7 => $row['check_in_photo'], 8 => $row['check_out_photo'], 13 => $row['evidence_url']] as $columnIndex => $url) {
                $imagePath = $this->localImagePath($url);
                if ($imagePath) {
                    $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex);
                    $drawing = new Drawing();
                    $drawing->setName('Attendance photo');
                    $drawing->setDescription('Attendance photo for ' . $row['name']);
                    $drawing->setPath($imagePath);
                    $drawing->setCoordinates($column . $rowNumber);
                    $drawing->setResizeProportional(true);
                    $drawing->setWidthAndHeight(105, 70);
                    $drawing->setOffsetX(4);
                    $drawing->setOffsetY(3);
                    $drawing->setWorksheet($sheet);
                }
            }
            $rowNumber++;
        }

        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:M1');
        $fileName = 'attendance-list-' . $date->format('Y-m-d') . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        }, $fileName);
    }
}
