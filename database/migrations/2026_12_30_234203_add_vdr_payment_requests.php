<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment requests for VDR, as a renewal's (the user, 30 Dec 2026): FOMEMA, PLKS (a renewal's Lanjutan) and green cards.
 * A line of one points to the batch worker it pays for. Immigration's fees are paid before a PLKS can be recorded, so a
 * worker has the date they were (plks_paid_at); an employer may pay CIDB for the green card instead (green_card_by_employer).
 * Workers already past either step are left as they are, with nothing to ask for.
 *
 * Who marks one paid is a status list of its own, as its members need to open VDR: it starts with those who mark
 * a renewal's paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vdr_batch_workers', function (Blueprint $table) {
            $table->date('plks_paid_at')->nullable()->after('jim_submitted_at');
            $table->boolean('green_card_by_employer')->default(false)->after('proforma_invoice');
        });

        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->foreignId('vdr_batch_worker_id')->nullable()->after('green_card_replacement_id')->constrained()->cascadeOnDelete();

            $table->unique(['payment_request_id', 'vdr_batch_worker_id'], 'payment_request_vdr_workers_unique');
        });

        DB::table('status_list_members')->where('list_key', 'payment.mark_paid')->orderBy('id')->pluck('user_id')
            ->each(fn (int $userId) => DB::table('status_list_members')->insertOrIgnore(['list_key' => 'vdr_payment.mark_paid', 'user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]));
    }

    public function down(): void
    {
        DB::table('status_list_members')->where('list_key', 'vdr_payment.mark_paid')->delete();
        DB::table('payment_requests')->where('kind', 'vdr')->delete();

        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->dropForeign(['vdr_batch_worker_id']);
            $table->dropUnique('payment_request_vdr_workers_unique');
            $table->dropColumn('vdr_batch_worker_id');
        });

        Schema::table('vdr_batch_workers', fn (Blueprint $table) => $table->dropColumn(['plks_paid_at', 'green_card_by_employer']));
    }
};
