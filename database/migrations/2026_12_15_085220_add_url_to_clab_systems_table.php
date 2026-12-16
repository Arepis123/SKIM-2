<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each system's web address, for its "Go to" button on the sign-in page carousel. Left blank: Super Admin fill
     * them in (Configuration > Sign-in page > CLAB systems), and a system without one shows no button.
     */
    public function up(): void
    {
        Schema::table('clab_systems', function (Blueprint $table) {
            $table->string('url')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('clab_systems', function (Blueprint $table) {
            $table->dropColumn('url');
        });
    }
};
