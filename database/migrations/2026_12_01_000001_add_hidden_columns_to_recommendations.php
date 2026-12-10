<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Remove from my list" for finished recommendations (rejected, or the resource was removed / is gone).
 * The faculty member and the librarian each hide it from their own list only; the record and its history are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recommendations', function (Blueprint $table) {
            $table->timestamp('hidden_by_faculty_at')->nullable();
            $table->timestamp('hidden_by_librarian_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recommendations', function (Blueprint $table) {
            $table->dropColumn(['hidden_by_faculty_at', 'hidden_by_librarian_at']);
        });
    }
};
