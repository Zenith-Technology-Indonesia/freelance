<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_trackings', function (Blueprint $table) {
            $table->string('work_form')->default('WFO');
            $table->text('notes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_trackings', function (Blueprint $table) {
            $table->dropColumn(['work_form', 'notes']);
        });
    }
};
