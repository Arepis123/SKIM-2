<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finance > Payment Advices: what a contractor is asked to pay, before CLAB does the work, with the receipt issued once
 * it is paid. Legacy keeps them in pmt_advise, with the workers' country and the fees a worker in pmt_fcl.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_advices', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('number')->index();       // the running number in advice_no, whatever its type
            $table->string('advice_no', 30)->unique();        // P/EXT/038155
            $table->string('payment_type', 30)->index();      // Receipt::TYPES
            $table->date('issued_on')->index();
            $table->foreignId('contractor_id')->nullable()->constrained()->nullOnDelete();
            $table->string('issued_to');                      // the payer as printed, also one who is no contractor
            $table->string('attention')->nullable();
            $table->string('phone', 30)->nullable();
            $table->text('address')->nullable();
            $table->unsignedInteger('workers_count')->nullable();
            $table->string('country', 100)->nullable();
            $table->decimal('amount', 12, 2);                 // before CLAB's SST, as on a receipt
            $table->decimal('sst', 12, 2)->default(0);
            $table->decimal('sst_percent', 5, 2);             // the rate it was issued at
            $table->decimal('total', 12, 2);
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('created_by_name');
            $table->dateTime('withdrawn_at')->nullable()->index();
            $table->string('withdrawn_by')->nullable();
            $table->string('withdraw_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_advice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_advice_id')->constrained()->cascadeOnDelete();
            $table->string('fee', 40);                        // a ReceiptFees fee
            $table->string('description')->nullable();        // what it is for, for a fee that doesn't say
            $table->decimal('amount', 12, 2);                 // before SST
            $table->decimal('sst', 12, 2)->default(0);
            $table->timestamps();

            $table->unique(['payment_advice_id', 'fee']);
        });

        Schema::table('receipts', function (Blueprint $table) {
            $table->foreignId('payment_advice_id')->nullable()->after('contractor_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_advice_id');
        });
        Schema::dropIfExists('payment_advice_lines');
        Schema::dropIfExists('payment_advices');
    }
};
