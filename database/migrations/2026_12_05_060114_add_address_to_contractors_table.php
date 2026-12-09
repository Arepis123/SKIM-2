<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contractors', function (Blueprint $table) {
            $table->string('address_line_1')->nullable()->after('name');
            $table->string('address_line_2')->nullable()->after('address_line_1');
            $table->string('postcode', 5)->nullable()->after('address_line_2');
        });
    }

    public function down(): void
    {
        Schema::table('contractors', function (Blueprint $table) {
            $table->dropColumn(['address_line_1', 'address_line_2', 'postcode']);
        });
    }
};
