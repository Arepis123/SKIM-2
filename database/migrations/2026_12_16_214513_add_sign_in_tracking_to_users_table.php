<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When each user last signed in (SignIn has every one), and when a Super Admin last signed them out everywhere:
     * every session that began before it is ended on its next request.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_signed_in_at')->nullable()->after('deactivated_at');
            $table->timestamp('signed_out_everywhere_at')->nullable()->after('last_signed_in_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['last_signed_in_at', 'signed_out_everywhere_at']);
        });
    }
};
