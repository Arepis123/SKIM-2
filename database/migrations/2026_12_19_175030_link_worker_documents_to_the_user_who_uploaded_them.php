<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who uploaded a worker's document, as a user and not only a name: staff delete only their own uploads, a Super Admin
 * any (19 Dec 2026). Documents already on file are linked where their uploader's name is exactly one user's; the rest
 * (a name no user has, or several have) only a Super Admin deletes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('worker_documents', function (Blueprint $table) {
            $table->foreignId('uploaded_by_id')->nullable()->after('uploaded_by')->constrained('users')->nullOnDelete();
        });

        $users = DB::table('users')->select('id', 'name')->get()->groupBy('name')
            ->filter(fn ($named) => $named->count() === 1)
            ->map(fn ($named) => $named->first()->id);

        foreach ($users as $name => $userId) {
            DB::table('worker_documents')->where('uploaded_by', $name)->update(['uploaded_by_id' => $userId]);
        }
    }

    public function down(): void
    {
        Schema::table('worker_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('uploaded_by_id');
        });
    }
};
