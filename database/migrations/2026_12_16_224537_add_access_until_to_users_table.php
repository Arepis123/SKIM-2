<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The last day a user may sign in, for auditors, interns or contract staff: the day after, the account deactivates
     * itself (User::endAccessIfDue). Null: no end.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->date('access_until')->nullable()->after('deactivated_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('access_until');
        });
    }
};
