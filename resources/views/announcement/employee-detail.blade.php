<x-office-layout>
    <x-slot name="menu_active">dashboard</x-slot>
    <x-slot name="head_slot">
        <link href="{{ asset('asset/css/announcement.css') }}?v={{ filemtime(public_path('asset/css/announcement.css')) }}" rel="stylesheet">
    </x-slot>
    <div class="modal fade announcement-modal" id="employeeAnnouncementModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content modal-content-custom"><div class="modal-header modal-header-custom"><h5 class="modal-title modal-title-custom">Detail Announcement</h5><a href="{{ url('/dashboard') }}" class="btn-close" data-announcement-return aria-label="Tutup"></a></div><div class="modal-body modal-body-custom"><h2>{{ $announcement->title }}</h2><div class="text-muted mb-4">{{ $announcement->published_at?->format('d M Y H:i') }}</div><div class="announcement-detail-description">{{ $announcement->description }}</div><hr><h6>Lampiran</h6>@forelse($announcement->files as $file)<a class="file-chip text-decoration-none" href="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($file->file_path) }}" target="_blank" rel="noopener"><i class="bi bi-paperclip"></i>{{ $file->original_name }}</a>@empty<span class="text-muted">Tidak ada file.</span>@endforelse</div><div class="modal-footer announcement-modal-footer"><a href="{{ url('/dashboard') }}" class="btn btn-submit-black" data-announcement-return>Tutup</a></div></div></div></div>
    <x-slot name="script_slot">
        <script src="{{ asset('asset/js/announcement.js') }}?v={{ filemtime(public_path('asset/js/announcement.js')) }}"></script>
    </x-slot>
</x-office-layout>
