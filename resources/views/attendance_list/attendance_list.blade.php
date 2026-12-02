<x-office-layout>
    <x-slot name="menu_active">
        {{ 'attendance-list' }}
    </x-slot>
    <x-slot name="head_stitle_slot">
        {{ __('attendance_list.title') }}
    </x-slot>
    <x-slot name="head_slot">
        <link href="{{ asset('asset/css/employee.css') }}?v={{ filemtime(public_path('asset/css/employee.css')) }}" rel="stylesheet">
        <link href="{{ asset('asset/css/attendance_list.css') }}?v={{ filemtime(public_path('asset/css/attendance_list.css')) }}" rel="stylesheet">
    </x-slot>

    <div class="title-content d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="d-flex align-items-center gap-2">
            <a href="{{ route('attendance') }}" class="text-decoration-none text-dark d-flex align-items-center" aria-label="{{ __('general.back') }}">
                <span class="material-symbols-outlined">arrow_back</span>
            </a>
            <h2 class="m-0">{{ __('attendance_list.title') }}</h2>
        </div>
        <a href="{{ route('attendance-list.export') }}" id="attendanceListExport"
            class="btn btn-icon-toggle border-dddd add-btn">
            <span class="material-symbols-outlined icon">download</span>
            <span class="text-btn">{{ __('attendance_list.export_excel') }}</span>
        </a>
    </div>

    <div class="body-content scrollable-container rounded-4 px-3 py-3">
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
            <h5 class="mb-0 table-title">{{ __('attendance_list.list') }}</h5>
            <div class="attendance-list-filters">
                <input type="date" id="attendanceListDate" class="form-control border-dddd height-38"
                    value="{{ now()->toDateString() }}" aria-label="{{ __('attendance_list.date') }}">
                <input type="search" id="attendanceListSearch" class="form-control border-dddd height-38"
                    placeholder="{{ __('attendance_list.search') }}" aria-label="{{ __('attendance_list.search') }}">
            </div>
        </div>

        <div class="table-responsive">
            <div class="table-scroll-wrapper">
                <table class="table table-borderless align-middle table-transparent attendance-list-table">
                    <colgroup>
                        <col class="column-employee">
                        <col class="column-time">
                        <col class="column-time">
                        <col class="column-shift">
                        <col class="column-department">
                        <col class="column-partner">
                        <col class="column-photo">
                        <col class="column-photo">
                        <col class="column-office">
                        <col class="column-office">
                        <col class="column-marital">
                        <col class="column-status">
                        <col class="column-evidence">
                    </colgroup>
                    <thead>
                        <tr>
                            <th>{{ __('attendance_list.employee') }}</th>
                            <th>{{ __('attendance_list.check_in') }}</th>
                            <th>{{ __('attendance_list.check_out') }}</th>
                            <th>{{ __('attendance_list.shift') }}</th>
                            <th>{{ __('attendance_list.department') }}</th>
                            <th>{{ __('attendance_list.partner') }}</th>
                            <th>{{ __('attendance_list.check_in_photo') }}</th>
                            <th>{{ __('attendance_list.check_out_photo') }}</th>
                            <th>{{ __('attendance_list.site') }}</th>
                            <th>{{ __('attendance_list.office') }}</th>
                            <th>{{ __('attendance_list.marital_status') }}</th>
                            <th>{{ __('attendance_list.status') }}</th>
                            <th>{{ __('attendance_list.photographic_evidence') }}</th>
                        </tr>
                    </thead>
                    <tbody id="attendanceListTableBody">
                        <tr>
                            <td colspan="13" class="text-center text-muted py-4">{{ __('general.loading') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-center mt-3 flex-wrap gap-2"
            id="attendanceListPaginationWrap">
            <div class="employee-pagination-info" id="attendanceListPaginationInfo"></div>
            <div class="employee-pagination" id="attendanceListPagination"></div>
        </div>
    </div>

    <div class="modal fade" id="photographicEvidenceModal" tabindex="-1"
        aria-labelledby="photographicEvidenceModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form id="photographicEvidenceForm" class="modal-content position-relative" enctype="multipart/form-data">
                <div class="modal-header modal-header-custom">
                    <h5 class="modal-title" id="photographicEvidenceModalLabel">
                        {{ __('attendance_list.upload_evidence') }}
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('attendance_list.cancel') }}"></button>
                </div>
                <div class="modal-body px-3">
                    <label class="evidence-upload-frame" for="photographicEvidenceFile">
                        <input type="file" id="photographicEvidenceFile" name="photographic_evidence"
                            accept="image/jpeg,image/png,image/webp" class="visually-hidden">
                        <img id="photographicEvidencePreview" class="d-none" src="" alt="{{ __('attendance_list.preview') }}">
                        <span id="photographicEvidencePlaceholder" class="text-center">
                            <span class="material-symbols-outlined d-block">add_photo_alternate</span>
                            {{ __('attendance_list.choose_photo') }}
                        </span>
                    </label>
                    <div class="alert alert-danger d-none mt-3 mb-0" id="photographicEvidenceError" role="alert"></div>
                </div>
                <div class="modal-footer modal-footer-custom">
                    <button type="button" class="btn btn-custom-close" data-bs-dismiss="modal">
                        {{ __('attendance_list.cancel') }}
                    </button>
                    <button type="submit" class="btn btn-submit-black" id="photographicEvidenceSubmit">
                        {{ __('attendance_list.save') }}
                    </button>
                </div>
            </form>
        </div>
    </div>

    <x-slot name="script_slot">
        @php
            $attendanceListI18n = [
                'dataUrl' => route('attendance-list.data'),
                'exportUrl' => route('attendance-list.export'),
                'uploadUrl' => route('attendance-list.photographic-evidence'),
                'csrfToken' => csrf_token(),
                'text' => [
                    'noEmployees' => __('attendance_list.no_employees'),
                    'loadFailed' => __('attendance_list.load_failed'),
                    'uploadFailed' => __('attendance_list.upload_failed'),
                    'photoSaved' => __('attendance_list.photo_saved'),
                    'uploadEvidence' => __('attendance_list.upload_evidence'),
                    'editEvidence' => __('attendance_list.edit_evidence'),
                    'preview' => __('attendance_list.preview'),
                    'choosePhoto' => __('attendance_list.choose_photo'),
                    'checkInPhoto' => __('attendance_list.check_in_photo'),
                    'checkOutPhoto' => __('attendance_list.check_out_photo'),
                ],
            ];
        @endphp
        <script>
            window.attendanceListConfig = @js($attendanceListI18n);
        </script>
        <script src="{{ asset('asset/js/attendance_list.js') }}?v={{ filemtime(public_path('asset/js/attendance_list.js')) }}"></script>
    </x-slot>
</x-office-layout>
