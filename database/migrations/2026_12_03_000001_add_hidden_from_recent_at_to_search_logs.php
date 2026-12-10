<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A user can remove searches from "Your recent searches". The log is kept (reports and popular searches
// still count it); it is only hidden from that user's recent list.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('search_logs', function (Blueprint $table) {
            $table->timestamp('hidden_from_recent_at')->nullable()->after('searched_at');
        });
    }

    public function down(): void
    {
        Schema::table('search_logs', function (Blueprint $table) {
            $table->dropColumn('hidden_from_recent_at');
        });
    }
};
