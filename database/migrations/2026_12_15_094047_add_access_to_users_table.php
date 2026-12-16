<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The modules staff open, as SKIM had them: every one, so no one loses access (User::MODULES). */
    private const EVERY_MODULE = ['contractor', 'labour', 'local-transfer', 'vdr', 'g1g3', 'renewal', 'finance'];

    /**
     * Super Admin > Users: the user's rank in CLAB (CEO, General Manager, ...: User::RANKS, a label apart from access),
     * which modules a staff user opens, and a user turned off (they can no longer sign in, and their name stays on what
     * they did).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('rank', 30)->nullable()->after('role');
            $table->json('modules')->nullable()->after('position');
            $table->timestamp('deactivated_at')->nullable()->after('modules');
        });

        DB::table('users')->where('role', 'staff')->update(['modules' => json_encode(self::EVERY_MODULE)]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['rank', 'modules', 'deactivated_at']);
        });
    }
};
