<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('household_profiles', function (Blueprint $table) {
            // The BHW (user) who registered this profile. Set on sync push for new
            // records; NULL for profiles uploaded before this column existed.
            $table->unsignedBigInteger('registered_by_user_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('household_profiles', function (Blueprint $table) {
            $table->dropIndex(['registered_by_user_id']);
            $table->dropColumn('registered_by_user_id');
        });
    }
};
