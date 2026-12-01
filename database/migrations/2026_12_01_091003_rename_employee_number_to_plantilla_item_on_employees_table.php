<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The employee number becomes the plantilla item (HR, 2026-12-01), and may be
 * blank: job order and contract of service staff hold no plantilla item. The
 * values already there stay until HR types the plantilla items over them.
 * Still unique where it is filled; MySQL lets several rows leave it blank.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->renameColumn('employee_number', 'plantilla_item');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->string('plantilla_item', 50)->nullable()->change();
            $table->renameIndex('employees_employee_number_unique', 'employees_plantilla_item_unique');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->renameIndex('employees_plantilla_item_unique', 'employees_employee_number_unique');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->renameColumn('plantilla_item', 'employee_number');
        });
    }
};
