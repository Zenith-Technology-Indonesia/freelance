<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->double('attendance_allowance')->default(0)->after('transportation_allowance');
            $table->double('overtime_allowance')->default(0)->after('attendance_allowance');
        });

        Schema::table('employee_salaries', function (Blueprint $table) {
            $table->double('attendance_allowance')->default(0)->after('transportation_allowance');
            $table->double('overtime_allowance')->default(0)->after('attendance_allowance');
        });

        Schema::table('employee_payslips', function (Blueprint $table) {
            $table->double('attendance_allowance')->default(0)->after('transportation_allowance');
            $table->double('overtime_allowance')->default(0)->after('attendance_allowance');
        });
    }

    public function down(): void
    {
        Schema::table('employee_payslips', function (Blueprint $table) {
            $table->dropColumn(['attendance_allowance', 'overtime_allowance']);
        });

        Schema::table('employee_salaries', function (Blueprint $table) {
            $table->dropColumn(['attendance_allowance', 'overtime_allowance']);
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['attendance_allowance', 'overtime_allowance']);
        });
    }
};
