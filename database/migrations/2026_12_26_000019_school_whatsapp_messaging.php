<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every school can connect its own WhatsApp account and write its own message texts.
 * Messages are delivered by queue jobs, so the queue tables are created here too.
 * Only adds tables and columns; nothing that exists is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->unique()->constrained()->cascadeOnDelete();   // one account per school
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

        Schema::create('message_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('event', 30);                         // see App\Services\MessageTemplates::EVENTS
            $table->text('body');
            $table->string('meta_template', 100)->nullable();    // approved template name (Meta Cloud API only)
            $table->timestamps();
            $table->unique(['school_id', 'event']);
        });

        Schema::table('sms_logs', function (Blueprint $table) {
            $table->string('event', 30)->nullable()->after('channel');
            $table->string('ref', 100)->nullable();              // e.g. absent:12:2026-12-26, stops double messages
            $table->string('account', 10)->default('platform');  // platform | school (the school's own WhatsApp)
            $table->unsignedSmallInteger('credits')->default(0); // SMS quota reserved for this message
            $table->json('meta')->nullable();                    // approved template and its values
            $table->index(['school_id', 'ref']);
            $table->index(['school_id', 'status']);
        });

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
