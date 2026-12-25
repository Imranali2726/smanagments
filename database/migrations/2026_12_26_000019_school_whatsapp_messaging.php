<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Every school can connect its own WhatsApp account and write its own message texts.
 * Messages are delivered by queue jobs, so the queue tables are created here too.
 * Only adds tables and columns; nothing that exists is changed.
 *
 * Safe to run again after a run that stopped half-way (MySQL cannot roll back CREATE TABLE):
 * every step checks what is already there. Foreign keys are added last, one by one; if the
 * database refuses one (some hosts' older tables can't take new foreign keys), the column keeps
 * its index and the app itself keeps every school's data apart.
 */
return new class extends Migration
{
    public function up(): void
    {
        // An empty leftover of a stopped run is rebuilt; a table that already holds data is kept.
        foreach (['whatsapp_accounts', 'message_templates'] as $t) {
            if (Schema::hasTable($t) && ! DB::table($t)->exists()) {
                Schema::drop($t);
            }
        }

        if (! Schema::hasTable('whatsapp_accounts')) {
            Schema::create('whatsapp_accounts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('school_id')->unique();   // one account per school
                $table->boolean('is_active')->default(false);
                $table->string('driver', 10)->default('http');       // cloud (Meta) | http (any other gateway)
                $table->string('api_url', 500)->nullable();          // http only; may contain {instance_id}
                $table->string('instance_id', 100)->nullable();      // http: instance / device ID, cloud: phone number ID
                $table->text('token')->nullable();                   // encrypted with APP_KEY
                $table->string('sender', 30)->nullable();            // sender number
                $table->json('options')->nullable();                 // parameter names, template name, API version…
                $table->timestamp('last_test_at')->nullable();
                $table->boolean('last_test_ok')->nullable();
                $table->timestamps();
            });
            $this->schoolForeignKey('whatsapp_accounts');
        }

        if (! Schema::hasTable('message_templates')) {
            Schema::create('message_templates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('school_id');
                $table->string('event', 30);                         // see App\Services\MessageTemplates::EVENTS
                $table->text('body');
                $table->string('meta_template', 100)->nullable();    // approved template name (Meta Cloud API only)
                $table->timestamps();
                $table->unique(['school_id', 'event']);
            });
            $this->schoolForeignKey('message_templates');
        }

        $columns = [
            'event' => fn (Blueprint $table) => $table->string('event', 30)->nullable()->after('channel'),
            'ref' => fn (Blueprint $table) => $table->string('ref', 100)->nullable(),                  // e.g. absent:12:2026-12-26, stops double messages
            'account' => fn (Blueprint $table) => $table->string('account', 10)->default('platform'),  // platform | school (the school's own WhatsApp)
            'credits' => fn (Blueprint $table) => $table->unsignedSmallInteger('credits')->default(0), // SMS quota reserved for this message
            'meta' => fn (Blueprint $table) => $table->json('meta')->nullable(),                       // approved template and its values
        ];
        foreach ($columns as $name => $add) {
            if (! Schema::hasColumn('sms_logs', $name)) {
                Schema::table('sms_logs', $add);
            }
        }
        foreach (['ref', 'status'] as $name) {
            if (! Schema::hasIndex('sms_logs', ['school_id', $name])) {
                Schema::table('sms_logs', fn (Blueprint $table) => $table->index(['school_id', $name]));
            }
        }

        if (! Schema::hasTable('jobs')) {
            Schema::create('jobs', function (Blueprint $table) {
                $table->id();
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        }
        if (! Schema::hasTable('failed_jobs')) {
            Schema::create('failed_jobs', function (Blueprint $table) {
                $table->id();
                $table->string('uuid')->unique();
                $table->text('connection');
                $table->text('queue');
                $table->longText('payload');
                $table->longText('exception');
                $table->timestamp('failed_at')->useCurrent();
            });
        }
    }

    protected function schoolForeignKey(string $table): void
    {
        try {
            Schema::table($table, fn (Blueprint $t) => $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete());
        } catch (QueryException $e) {
            Log::warning("Migration: foreign key {$table}.school_id → schools skipped: ".$e->getMessage());
            echo "  (note: foreign key {$table}.school_id → schools skipped by the database; the column is indexed instead)\n";
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('failed_jobs');
        Schema::dropIfExists('jobs');
        // MySQL uses the new indexes for the school_id foreign key, so give it a plain one first.
        Schema::table('sms_logs', fn (Blueprint $table) => $table->index('school_id', 'sms_logs_school_id_plain_index'));
        Schema::table('sms_logs', function (Blueprint $table) {
            $table->dropIndex(['school_id', 'ref']);
            $table->dropIndex(['school_id', 'status']);
        });
        Schema::table('sms_logs', fn (Blueprint $table) => $table->dropColumn(['event', 'ref', 'account', 'credits', 'meta']));
        Schema::dropIfExists('message_templates');
        Schema::dropIfExists('whatsapp_accounts');
    }
};
