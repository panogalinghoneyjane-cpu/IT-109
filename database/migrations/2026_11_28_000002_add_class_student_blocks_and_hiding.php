<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Teacher options for a student in a class (⋮ menu on the Students tab):
 *  - Hide: the student stays in the class, but the class is hidden from them until the teacher shows it again (paused_at).
 *  - Remove and block: the student is removed and cannot join again with the link or code (course_class_blocks).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('course_class_student', function (Blueprint $table) {
            $table->timestamp('paused_at')->nullable();
        });

        Schema::create('course_class_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['course_class_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_class_blocks');
        Schema::table('course_class_student', function (Blueprint $table) {
            $table->dropColumn('paused_at');
        });
    }
};
