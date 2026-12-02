<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('division_shift', function (Blueprint $table) {
            $table->id();
            $table->foreignId('division_id')->constrained('divisions')->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['division_id', 'shift_id']);
        });

        $assignments = DB::table('employees')
            ->whereNotNull('division_id')
            ->whereNotNull('shift_id')
            ->select('division_id', 'shift_id')
            ->union(
                DB::table('employee_shifts')
                    ->join('employees', 'employees.id', '=', 'employee_shifts.employee_id')
                    ->whereNotNull('employees.division_id')
                    ->whereNotNull('employee_shifts.shift_id')
                    ->select('employees.division_id', 'employee_shifts.shift_id')
            )
            ->get();

        $now = now();
        $assignments->each(function ($assignment) use ($now) {
            DB::table('division_shift')->insertOrIgnore([
                'division_id' => $assignment->division_id,
                'shift_id' => $assignment->shift_id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('division_shift');
    }
};
