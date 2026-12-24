<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A worker may have more than one bank account (the user, 22 Dec 2026; legacy keeps them in wkr_bank, a few workers
 * with two). Each is a row here: the bank, by its name in Configuration > Banks, and the account no. The account each
 * worker had moves here; the bank draft no. stays on the worker.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('worker_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->string('bank_name')->nullable()->index();
            $table->string('account_no')->nullable();
            $table->timestamps();

            $table->unique(['worker_id', 'bank_name', 'account_no']);
        });

        DB::table('worker_bank_accounts')->insertUsing(
            ['worker_id', 'bank_name', 'account_no', 'created_at', 'updated_at'],
            DB::table('workers')
                ->where(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('bank_name')->where('bank_name', '!=', ''))
                    ->orWhere(fn ($q) => $q->whereNotNull('bank_account_no')->where('bank_account_no', '!=', '')))
                ->selectRaw('id, bank_name, bank_account_no, ?, ?', [now(), now()]),
        );

        Schema::table('workers', function (Blueprint $table) {
            $table->dropColumn(['bank_name', 'bank_account_no']);
        });
    }

    /**
     * Reverse the migrations. A worker keeps one account: the first added.
     */
    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->string('bank_name')->nullable()->after('salary');
            $table->string('bank_account_no')->nullable()->after('bank_name');
        });

        DB::table('worker_bank_accounts')->orderBy('id')->chunk(1000, function ($accounts): void {
            foreach ($accounts as $account) {
                DB::table('workers')->where('id', $account->worker_id)->whereNull('bank_name')->whereNull('bank_account_no')
                    ->update(['bank_name' => $account->bank_name, 'bank_account_no' => $account->account_no]);
            }
        });

        Schema::dropIfExists('worker_bank_accounts');
    }
};
