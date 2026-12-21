<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * AI report-card comments.
 * result_comments: the class teacher's comment for a student in an exam (written by AI or by hand).
 * ai_usages: every AI request, for the monthly limit per school.
 *
 * Foreign keys are added one by one after the tables exist. If the database refuses one
 * (some hosts' older tables can't take new foreign keys), the column keeps a normal index
 * and the migration still finishes; the app itself keeps every school's data apart.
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

        if (! Schema::hasTable('result_comments')) {
            Schema::create('result_comments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('school_id')->index();
                $table->unsignedBigInteger('exam_id')->index();
                $table->unsignedBigInteger('student_id')->index();
                $table->text('comment');
                $table->string('language', 5)->default('en');      // en | ru (Roman Urdu)
                $table->string('source', 10)->default('manual');   // ai | edited | manual
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['exam_id', 'student_id']);
            });
            $this->foreign('result_comments', 'school_id', 'schools', 'cascade');
            $this->foreign('result_comments', 'exam_id', 'exams', 'cascade');
            $this->foreign('result_comments', 'student_id', 'students', 'cascade');
            $this->foreign('result_comments', 'updated_by', 'users', 'set null');
        }

        if (! Schema::hasTable('ai_usages')) {
            Schema::create('ai_usages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('school_id')->nullable();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('feature', 40);                       // result_comments
                $table->unsignedInteger('items')->default(1);        // e.g. comments written
                $table->unsignedInteger('input_tokens')->default(0);
                $table->unsignedInteger('output_tokens')->default(0);
                $table->string('model', 60)->nullable();
                $table->boolean('ok')->default(true);
                $table->timestamps();
                $table->index(['school_id', 'created_at']);
            });
            $this->foreign('ai_usages', 'school_id', 'schools', 'cascade');
            $this->foreign('ai_usages', 'user_id', 'users', 'set null');
        }
    }

    /** Adds one foreign key; if the database refuses it, the column keeps its plain index. */
    protected function foreign(string $table, string $column, string $on, string $onDelete): void
    {
        try {
            Schema::table($table, function (Blueprint $t) use ($column, $on, $onDelete) {
                $t->foreign($column)->references('id')->on($on)->onDelete($onDelete);
            });
        } catch (QueryException $e) {
            Log::warning("Migration: foreign key {$table}.{$column} → {$on} skipped: ".$e->getMessage());
            echo "  (note: foreign key {$table}.{$column} → {$on} skipped by the database; the column is indexed instead)\n";
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usages');
        Schema::dropIfExists('result_comments');
    }
};
