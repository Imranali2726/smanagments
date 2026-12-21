<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AI report-card comments.
 * result_comments: the class teacher's comment for a student in an exam (written by AI or by hand).
 * ai_usages: every AI request, for the monthly limit per school.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A half-finished earlier run can leave a table behind (MySQL cannot roll back CREATE TABLE).
        // An empty leftover is rebuilt; one that already holds data is kept as it is.
        foreach (['ai_usages', 'result_comments'] as $t) {
            if (Schema::hasTable($t) && ! DB::table($t)->exists()) {
                Schema::drop($t);
            }
        }

        if (! Schema::hasTable('result_comments')) Schema::create('result_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->text('comment');
            $table->string('language', 5)->default('en');      // en | ru (Roman Urdu)
            $table->string('source', 10)->default('manual');   // ai | edited | manual
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['exam_id', 'student_id']);
        });

        if (! Schema::hasTable('ai_usages')) Schema::create('ai_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('feature', 40);                       // result_comments
            $table->unsignedInteger('items')->default(1);        // e.g. comments written
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->string('model', 60)->nullable();
            $table->boolean('ok')->default(true);
            $table->timestamps();
            $table->index(['school_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usages');
        Schema::dropIfExists('result_comments');
    }
};
