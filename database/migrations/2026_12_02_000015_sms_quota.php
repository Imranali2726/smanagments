<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SMS quota per school, given by the super admin.
 * sms_limit NULL = no limit. Each SMS part / WhatsApp message uses 1 credit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->unsignedInteger('sms_limit')->nullable()->after('student_limit');
            $table->unsignedInteger('sms_used')->default(0)->after('sms_limit');
            $table->timestamp('sms_low_notified_at')->nullable();
            $table->timestamp('sms_out_notified_at')->nullable();
        });

        Schema::create('sms_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->integer('amount');                       // + added, or the new limit when "set"
            $table->string('type', 10)->default('add');      // add | set | reset
            $table->string('note')->nullable();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_credits');
        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn(['sms_limit', 'sms_used', 'sms_low_notified_at', 'sms_out_notified_at']);
        });
    }
};
