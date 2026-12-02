<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AnnouncementController extends Controller
{
    private function authorizeAdmin(): void
    {
        abort_unless(in_array(strtoupper((string) auth()->user()->user_type), ['ADMIN', 'ADMINISTRATOR', 'SUPERADMIN'], true), 403);
    }

    private function visibleAnnouncements()
    {
        $query = Announcement::with('files')->latest();
        if (strtoupper((string) auth()->user()->user_type) !== 'SUPERADMIN') {
            $query->where('created_by', auth()->id());
        }
        return $query;
    }

    public function index()
    {
        $this->authorizeAdmin();
        $announcements = $this->visibleAnnouncements()->get();
        $announcementData = $announcements->mapWithKeys(function (Announcement $announcement) {
            return [$announcement->id => [
                'id' => $announcement->id,
                'title' => $announcement->title,
                'description' => $announcement->description,
                'created_at' => $announcement->created_at,
                'published_at' => $announcement->published_at,
                'files' => $announcement->files->map(function ($file) {
                    return [
                        'id' => $file->id,
                        'name' => $file->original_name,
                        'url' => Storage::disk('public')->url($file->file_path),
                    ];
                })->values(),
            ]];
        });

        return view('announcement.index', compact('announcements', 'announcementData'));
    }

    public function store(Request $request)
    {
        $this->authorizeAdmin();
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'files.*' => 'nullable|file|max:20480',
        ]);
        $announcement = DB::transaction(function () use ($request, $data) {
            $announcement = Announcement::create(['title' => $data['title'], 'description' => $data['description'], 'created_by' => auth()->id()]);
            $this->saveFiles($announcement, $request->file('files', []));
            return $announcement;
        });
        return response()->json(['message' => 'Announcement berhasil dibuat.', 'data' => $announcement->load('files')], 201);
    }

    public function update(Request $request, Announcement $announcement)
    {
        $this->authorizeAdmin();
        $this->authorizeAnnouncement($announcement);
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'files.*' => 'nullable|file|max:20480',
            'remove_files' => 'nullable|array',
            'remove_files.*' => 'integer|exists:announcement_files,id',
        ]);
        DB::transaction(function () use ($request, $announcement, $data) {
            $announcement->update(['title' => $data['title'], 'description' => $data['description']]);
            foreach ($data['remove_files'] ?? [] as $fileId) {
                $file = $announcement->files()->find($fileId);
                if ($file) { Storage::disk('public')->delete($file->file_path); $file->delete(); }
            }
            $this->saveFiles($announcement, $request->file('files', []));
        });
        return response()->json(['message' => 'Announcement berhasil diperbarui.', 'data' => $announcement->fresh('files')]);
    }

    public function destroy(Announcement $announcement)
    {
        $this->authorizeAdmin();
        $this->authorizeAnnouncement($announcement);
        foreach ($announcement->files as $file) Storage::disk('public')->delete($file->file_path);
        $announcement->delete();
        return response()->json(['message' => 'Announcement berhasil dihapus.']);
    }

    public function publish(Announcement $announcement)
    {
        $this->authorizeAdmin();
        $this->authorizeAnnouncement($announcement);
        abort_if($announcement->published_at !== null, 422, 'Announcement sudah diumumkan.');
        $query = Employee::query()->where('status', 'ACTIVE')->whereHas('user');
        $senderEmployeeId = auth()->user()->employee?->id;
        if ($senderEmployeeId) {
            $query->where('id', '<>', $senderEmployeeId);
        }
        if (strtoupper((string) auth()->user()->user_type) !== 'SUPERADMIN') {
            $query->where('department_id', auth()->user()->employee?->department_id ?? 0);
        }
        $ids = $query->pluck('id');
        DB::transaction(function () use ($announcement, $ids, $senderEmployeeId) {
            $announcement->update(['published_at' => now()]);
            foreach ($ids->chunk(500) as $chunk) {
                DB::table('notifications')->insert($chunk->map(fn ($id) => [
                    'employee_id' => $id,
                    'type' => 'announcement',
                    'title' => $announcement->title,
                    'message' => '[Announcement ID: '.$announcement->id.'] '.$announcement->description,
                    'sent_at' => now(),
                    'is_read' => false,
                    'created_by' => $senderEmployeeId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])->all());
            }
        });
        return response()->json(['message' => 'Announcement dikirim ke '.$ids->count().' karyawan.', 'count' => $ids->count()]);
    }

    public function employeeView(Request $request, Announcement $announcement)
    {
        abort_unless($announcement->published_at !== null, 404);
        $employeeId = auth()->user()->employee?->id;
        abort_unless($employeeId !== null, 403);

        $notificationId = $request->query('notification_id');
        abort_if($notificationId !== null && !ctype_digit((string) $notificationId), 403);

        $notificationQuery = DB::table('notifications')
            ->where('employee_id', $employeeId)
            ->where('type', 'announcement')
            ->where('message', 'like', '[Announcement ID: '.$announcement->id.']%');
        if ($notificationId !== null) {
            $notificationQuery->where('id', $notificationId);
        }

        $notification = $notificationQuery->first();
        abort_if($notification === null, 403);
        if (!$notification->is_read) {
            DB::table('notifications')->where('id', $notification->id)->update([
                'is_read' => true,
                'updated_at' => now(),
            ]);
        }

        return view('announcement.employee-detail', ['announcement' => $announcement->load('files')]);
    }

    private function authorizeAnnouncement(Announcement $announcement): void
    {
        if (strtoupper((string) auth()->user()->user_type) !== 'SUPERADMIN') {
            abort_unless((int) $announcement->created_by === (int) auth()->id(), 403);
        }
    }

    private function saveFiles(Announcement $announcement, array $files): void
    {
        foreach ($files as $file) {
            if (!$file) continue;
            $path = $file->store('announcements', 'public');
            $announcement->files()->create(['file_path' => $path, 'original_name' => $file->getClientOriginalName(), 'mime_type' => $file->getMimeType(), 'file_size' => $file->getSize()]);
        }
    }
}
