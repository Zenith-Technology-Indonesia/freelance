<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_photographic_evidences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('attendance_date');
            $table->string('image_path');
            $table->timestamps();

            $table->unique(['employee_id', 'attendance_date'], 'att_photo_emp_date_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_photographic_evidences');
    }
};
