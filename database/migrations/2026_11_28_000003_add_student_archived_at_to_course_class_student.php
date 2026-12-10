<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A student can archive a class for themself (⋮ menu on My Classes): it moves to their own Archived tab.
 * It only affects that student, not the teacher or the other students.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('course_class_student', function (Blueprint $table) {
            $table->timestamp('student_archived_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('course_class_student', function (Blueprint $table) {
            $table->dropColumn('student_archived_at');
        });
    }
};
