<x-office-layout>
    <x-slot name="menu_active">announcements</x-slot>
    <x-slot name="head_slot">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <link href="{{ asset('asset/css/announcement.css') }}?v={{ filemtime(public_path('asset/css/announcement.css')) }}" rel="stylesheet">
    </x-slot>

    <div class="title-content d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 py-3 announcement-page">
        <h2 class="m-0">{{ __('announcement.title') }}</h2>
        <div class="d-flex gap-2">
            <div class="search-input-container">
                <span class="material-symbols-outlined search-icon">search</span>
                <input class="form-control custom-form-filter" type="text" id="searchAnnouncement"
                    placeholder="{{ __('announcement.search_placeholder') }}" aria-label="{{ __('announcement.search_placeholder') }}">
            </div>
            <button class="btn btn-submit-black gap-2" id="createAnnouncement" type="button">
                <span class="material-symbols-outlined icon">add</span><span class="text-btn">{{ __('announcement.create') }}</span>
            </button>
        </div>
    </div>
    <div class="scrollable-container rounded-4 mb-3 px-4 py-2 announcement-container announcement-page">
        <div id="announcementAlert"></div>
        <div class="table-responsive">
            <div class="announcement-table-scroll">
            <table class="announcement-table">
                <thead><tr><th class="ps-3">{{ __('announcement.title_column') }}</th><th>{{ __('announcement.description_column') }}</th><th>{{ __('announcement.files_column') }}</th><th>{{ __('general.status') }}</th><th>{{ __('announcement.date_column') }}</th><th class="text-end pe-3">{{ __('general.actions') }}</th></tr></thead>
                <tbody>
                    @forelse($announcements as $announcement)
                        <tr class="announcement-row" data-announcement-row data-id="{{ $announcement->id }}">
                            <td class="ps-3 fw-semibold">{{ $announcement->title }}</td>
                            <td>{{ \Illuminate\Support\Str::limit($announcement->description, 85) }}</td>
                            <td>{{ $announcement->files->count() }} {{ __('announcement.files_count_label') }}</td>
                            <td>@if($announcement->published_at)<span class="badge text-bg-success">{{ __('announcement.published') }}</span>@else<span class="badge text-bg-secondary">{{ __('announcement.draft') }}</span>@endif</td>
                            <td>{{ $announcement->created_at?->format('d M Y') }}</td>
                            <td class="text-end pe-3 announcement-actions">
                                <button type="button" class="action-detail" title="{{ __('announcement.detail') }}" aria-label="{{ __('announcement.detail') }}"><span class="material-symbols-outlined" aria-hidden="true">visibility</span></button>
                                @if(!$announcement->published_at)<button type="button" class="action-publish" title="{{ __('announcement.publish') }}" aria-label="{{ __('announcement.publish') }}"><span class="material-symbols-outlined" aria-hidden="true">campaign</span></button>@endif
                                <button type="button" class="action-edit" title="{{ __('general.edit') }}" aria-label="{{ __('general.edit') }}"><span class="material-symbols-outlined" aria-hidden="true">edit</span></button>
                                <button type="button" class="action-delete text-danger" title="{{ __('general.delete') }}" aria-label="{{ __('general.delete') }}"><span class="material-symbols-outlined" aria-hidden="true">delete</span></button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-5">{{ __('announcement.empty') }}</td></tr>
                    @endforelse
                    @if($announcements->isNotEmpty())
                        <tr id="announcementNoResults" class="d-none"><td colspan="6" class="text-center text-muted py-4">{{ __('announcement.no_results') }}</td></tr>
                    @endif
                </tbody>
            </table>
            </div>
        </div>
        <div class="d-flex justify-content-between align-items-center mt-3 flex-wrap gap-2" id="announcementPaginationWrap">
            <div class="document-pagination-info" id="announcementPaginationInfo" aria-live="polite"></div>
            <div class="document-pagination" id="announcementPagination" aria-label="{{ __('announcement.pagination') }}"></div>
        </div>
    </div>

    <div class="modal fade announcement-modal" id="announcementFormModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content modal-content-custom">
        <form id="announcementForm" enctype="multipart/form-data"><div class="modal-header modal-header-custom"><h5 class="modal-title modal-title-custom">{{ __('announcement.create') }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('general.close') }}"></button></div>
            <div class="modal-body modal-body-custom"><input type="hidden" id="announcementId"><div class="mb-3"><label class="form-label">{{ __('announcement.title_column') }}</label><input class="form-control" name="title" required maxlength="255"></div>
                <div class="mb-3"><label class="form-label">{{ __('announcement.description_column') }}</label><textarea class="form-control" name="description" rows="5" required></textarea></div>
                <div class="mb-3">
                    <label class="form-label" for="announcementFiles">{{ __('announcement.files_column') }} <span class="text-muted">({{ __('announcement.multiple_files') }})</span></label>
                    <input class="form-control" type="file" id="announcementFiles" multiple>
                    <div id="selectedFilesPreview" class="d-flex flex-column gap-2 mt-2" aria-live="polite"></div>
                </div>
                <div class="small text-danger form-error"></div>
            </div><div class="modal-footer announcement-modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">{{ __('general.cancel') }}</button><button type="submit" class="btn btn-submit-black">{{ __('general.save') }}</button></div>
        </form>
    </div></div></div>

    <div class="modal fade announcement-modal" id="announcementDetailModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content modal-content-custom"><div class="modal-header modal-header-custom"><h5 class="modal-title modal-title-custom">{{ __('announcement.detail') }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('general.close') }}"></button></div><div class="modal-body modal-body-custom" id="announcementDetail"></div><div class="modal-footer announcement-modal-footer"><button type="button" class="btn btn-submit-black" data-bs-dismiss="modal">{{ __('general.close') }}</button></div></div></div></div>

    <div class="modal fade announcement-modal announcement-confirm-modal" id="announcementPublishModal" tabindex="-1" aria-labelledby="announcementPublishModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-md">
            <div class="modal-content modal-content-custom">
                <div class="modal-header modal-header-custom">
                    <h5 class="modal-title modal-title-custom" id="announcementPublishModalTitle">{{ __('announcement.publish_confirm_title') }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('general.close') }}"></button>
                </div>
                <div class="modal-body modal-body-custom">
                    <div class="announcement-publish-icon"><span class="material-symbols-outlined" aria-hidden="true">campaign</span></div>
                    <p class="announcement-publish-target" id="announcementPublishTarget"></p>
                    <p class="announcement-publish-message">{{ __('announcement.publish_confirmation') }}</p>
                    <div class="alert alert-danger announcement-confirm-error d-none" id="announcementPublishError" role="alert"></div>
                </div>
                <div class="modal-footer announcement-modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">{{ __('general.cancel') }}</button>
                    <button type="button" class="btn btn-submit-black" id="confirmAnnouncementPublish">
                        <span class="material-symbols-outlined" aria-hidden="true">campaign</span>
                        <span>{{ __('announcement.publish') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    @php
        $announcementPageData = [
            'records' => $announcementData,
            'labels' => [
                'published' => __('announcement.published'),
                'draft' => __('announcement.draft'),
                'detail' => __('announcement.detail'),
                'description' => __('announcement.description_column'),
                'attachments' => __('announcement.attachments'),
                'download' => __('general.download'),
                'createdOn' => __('announcement.created_on'),
                'publishedOn' => __('announcement.published_on'),
                'noFiles' => __('announcement.no_files'),
                'deleteConfirmation' => __('announcement.delete_confirmation'),
                'deleteFailed' => __('announcement.delete_failed'),
                'publishFailed' => __('announcement.publish_failed'),
                'saveFailed' => __('announcement.save_failed'),
                'noFilesSelected' => __('announcement.no_files_selected'),
                'removeFile' => __('announcement.remove_file'),
                'removeSelectedFile' => __('announcement.remove_selected_file'),
                'create' => __('announcement.create'),
                'edit' => __('announcement.edit'),
                'showing' => __('announcement.showing'),
                'of' => __('announcement.of'),
                'previous' => __('announcement.previous'),
                'next' => __('announcement.next'),
            ],
        ];
    @endphp
    <x-slot name="script_slot">
        <script type="application/json" id="announcementPageData">@json($announcementPageData)</script>
        <script src="{{ asset('asset/js/announcement.js') }}?v={{ filemtime(public_path('asset/js/announcement.js')) }}"></script>
    </x-slot>
</x-office-layout>
