<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1. Academy mode: a school can be a "school" or an "academy" (courses & batches, several courses per student).
 * 2. Online tests: quizzes (auto-checked) and assignments, for schools and academies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->string('type', 20)->default('school')->after('name'); // school | academy
        });

        // Course details (academy) on classes, batch details on sections
        Schema::table('school_classes', function (Blueprint $table) {
            $table->decimal('course_fee', 12, 2)->nullable();
            $table->string('fee_frequency', 20)->nullable();   // monthly | one_time
            $table->string('duration', 60)->nullable();        // e.g. 3 months
        });
        Schema::table('sections', function (Blueprint $table) {
            $table->string('name', 60)->change();
            $table->string('timing', 120)->nullable();         // e.g. Mon–Fri 5:00–7:00 PM
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
        });

        // A student can join several courses / batches (academy)
        Schema::create('enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->constrained()->cascadeOnDelete();
            $table->decimal('fee', 12, 2)->nullable();          // own fee for this student; empty = course fee
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('status', 20)->default('active');   // active | completed | dropped
            $table->timestamps();
            $table->unique(['student_id', 'section_id']);
            $table->index(['section_id', 'status']);
        });

        // One attendance per student per batch per day (a student can sit in two batches the same day)
        Schema::table('attendances', function (Blueprint $table) {
            $table->unique(['student_id', 'section_id', 'date'], 'attendances_student_section_date_unique');
        });
        Schema::table('attendances', function (Blueprint $table) {
            $table->dropUnique('attendances_student_id_date_unique');
        });

        Schema::create('online_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 20)->default('quiz');        // quiz | assignment
            $table->string('title');
            $table->text('instructions')->nullable();
            $table->foreignId('school_class_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->cascadeOnDelete(); // empty = whole class / course
            $table->foreignId('subject_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();           // quiz closes / assignment due
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->decimal('total_marks', 8, 2)->default(0);
            $table->decimal('pass_marks', 8, 2)->nullable();
            $table->boolean('shuffle')->default(false);
            $table->string('show_answers', 20)->default('after_close'); // never | after_submit | after_close
            $table->boolean('allow_late')->default(false);
            $table->string('attachment')->nullable();
            $table->string('status', 20)->default('draft');    // draft | published
            $table->timestamps();
            $table->index(['school_id', 'status', 'starts_at']);
        });

        Schema::create('online_test_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('online_test_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20)->default('mcq');         // mcq | true_false | short
            $table->text('question');
            $table->json('options')->nullable();                // ["A", "B", ...]
            $table->json('answer')->nullable();                 // mcq: index; true_false: true/false; short: accepted answers
            $table->decimal('marks', 6, 2)->default(1);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('online_test_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('online_test_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who submitted (student or parent)
            $table->timestamp('started_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->json('answers')->nullable();
            $table->json('question_order')->nullable();
            $table->text('text_answer')->nullable();            // assignment
            $table->string('file')->nullable();                 // assignment upload
            $table->decimal('score', 8, 2)->nullable();
            $table->string('status', 20)->default('in_progress'); // in_progress | submitted | graded
            $table->boolean('is_late')->default(false);
            $table->text('feedback')->nullable();
            $table->foreignId('graded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['online_test_id', 'student_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_test_attempts');
        Schema::dropIfExists('online_test_questions');
        Schema::dropIfExists('online_tests');
        Schema::table('attendances', function (Blueprint $table) {
            $table->unique(['student_id', 'date']);
        });
        Schema::table('attendances', function (Blueprint $table) {
            $table->dropUnique('attendances_student_section_date_unique');
        });
        Schema::dropIfExists('enrollments');
        Schema::table('sections', fn (Blueprint $t) => $t->dropColumn(['timing', 'start_date', 'end_date']));
        Schema::table('school_classes', fn (Blueprint $t) => $t->dropColumn(['course_fee', 'fee_frequency', 'duration']));
        Schema::table('schools', fn (Blueprint $t) => $t->dropColumn('type'));
    }
};
