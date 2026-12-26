<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The platform's common WhatsApp number is optional and paid: the super admin switches it on
 * per school (off for everyone at first) and may set a monthly message limit.
 * A school may be charged a monthly fee and / or a rate per message; whatsapp_bills keeps what it owes.
 * Only adds columns and one table; safe to run again after a run that stopped half-way.
 */
return new class extends Migration
{
    private const COLUMNS = ['wa_common', 'wa_limit', 'wa_used', 'wa_month', 'wa_out_month', 'wa_since', 'wa_fee', 'wa_rate'];

    public function up(): void
    {
        $add = [
            'wa_common' => fn (Blueprint $t) => $t->boolean('wa_common')->default(false),       // may use the common number
            'wa_limit' => fn (Blueprint $t) => $t->unsignedInteger('wa_limit')->nullable(),     // messages per month, NULL = no limit
            'wa_used' => fn (Blueprint $t) => $t->unsignedInteger('wa_used')->default(0),       // used in wa_month
            'wa_month' => fn (Blueprint $t) => $t->string('wa_month', 7)->nullable(),           // e.g. 2026-12
            'wa_out_month' => fn (Blueprint $t) => $t->string('wa_out_month', 7)->nullable(),   // month in which "limit reached" was told
            'wa_since' => fn (Blueprint $t) => $t->date('wa_since')->nullable(),                // switched on since
            'wa_fee' => fn (Blueprint $t) => $t->decimal('wa_fee', 10, 2)->default(0),          // charged per month
            'wa_rate' => fn (Blueprint $t) => $t->decimal('wa_rate', 8, 2)->default(0),         // charged per sent message
        ];
        foreach ($add as $name => $column) {
            if (! Schema::hasColumn('schools', $name)) {
                Schema::table('schools', $column);
            }
        }
        if (! Schema::hasTable('whatsapp_bills')) {
            Schema::create('whatsapp_bills', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('school_id');    // no foreign key: the live schools table (MyISAM) refuses it
                $t->string('month', 7);
                $t->unsignedInteger('sent')->default(0);
                $t->decimal('fee', 10, 2)->default(0);
                $t->decimal('rate', 8, 2)->default(0);
                $t->decimal('amount', 12, 2)->default(0);
                $t->date('paid_at')->nullable();        // NULL = not paid
                $t->string('note')->nullable();
                $t->timestamps();
                $t->unique(['school_id', 'month']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_bills');
        $have = array_values(array_filter(self::COLUMNS, fn ($c) => Schema::hasColumn('schools', $c)));
        if ($have) {
            Schema::table('schools', fn (Blueprint $t) => $t->dropColumn($have));
        }
    }
};
