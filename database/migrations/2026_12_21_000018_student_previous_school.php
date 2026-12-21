<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Previous school record of a student (all optional). "previous_school" (its name) already exists. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->string('previous_school_city', 100)->nullable()->after('previous_school');
            $table->string('previous_class', 50)->nullable()->after('previous_school_city');
            $table->string('previous_result', 50)->nullable()->after('previous_class');
            $table->string('slc_no', 50)->nullable()->after('previous_result');               // School Leaving Certificate no.
            $table->date('previous_leaving_date')->nullable()->after('slc_no');
            $table->string('previous_leaving_reason', 255)->nullable()->after('previous_leaving_date');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn(['previous_school_city', 'previous_class', 'previous_result', 'slc_no', 'previous_leaving_date', 'previous_leaving_reason']);
        });
    }
};
