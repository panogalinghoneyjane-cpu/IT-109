<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Delete" a recommendation from one person's own list (also from their Archived tab).
 * The other side (faculty member or librarian) still has it, and its history is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recommendations', function (Blueprint $table) {
            $table->timestamp('deleted_by_faculty_at')->nullable();
            $table->timestamp('deleted_by_librarian_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recommendations', function (Blueprint $table) {
            $table->dropColumn(['deleted_by_faculty_at', 'deleted_by_librarian_at']);
        });
    }
};
