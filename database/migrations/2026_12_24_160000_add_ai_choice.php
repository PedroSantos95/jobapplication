<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Empty until the person chooses.
            $table->string('ai_provider', 32)->nullable();
        });

        Schema::table('helpers', function (Blueprint $table) {
            $table->json('ai_status')->nullable();
        });

        // Until now there was only Claude.
        DB::table('helper_tasks')
            ->where('capability', 'ai')
            ->whereNull('ai_provider')
            ->update(['ai_provider' => 'claude']);
    }

    public function down(): void
    {
        Schema::table('helpers', function (Blueprint $table) {
            $table->dropColumn('ai_status');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('ai_provider');
        });
    }
};
