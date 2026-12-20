<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Adds the "principal" role: runs the school like the admin, but cannot change settings or user accounts. */
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE users MODIFY role ENUM('super_admin','owner','admin','principal','teacher','student','parent','accountant','librarian','receptionist') NOT NULL");
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::table('users')->where('role', 'principal')->update(['role' => 'admin']);
            DB::statement("ALTER TABLE users MODIFY role ENUM('super_admin','owner','admin','teacher','student','parent','accountant','librarian','receptionist') NOT NULL");
        }
    }
};
