<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finance > Receipts: CLAB's official receipts for what contractors pay, and the fees each one covers. Legacy keeps them
 * in pmt_receipt, pmt_receipt_new, pmt_receipt_sst8 and pmt_receipt_fomema8 (a new table each time SST changed), one
 * wide row a receipt; here each fee is a line with its own SST, so a new rate needs no new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('number')->index();       // the running number in receipt_no: not unique, as legacy gave a few twice
            $table->string('receipt_no', 20)->unique();       // OR110803-KL
            $table->string('region', 5);                      // Receipt::REGIONS
            $table->string('payment_type', 30)->index();      // Receipt::TYPES
            $table->date('received_on')->index();             // the receipt's date
            $table->foreignId('contractor_id')->nullable()->constrained()->nullOnDelete();
            $table->string('received_from');                  // the payer as printed, also one who is no contractor
            $table->text('address')->nullable();
            $table->unsignedInteger('workers_count')->nullable();
            $table->string('country', 100)->nullable();
            $table->string('paid_by', 30);                    // Receipt::METHODS
            $table->string('payment_ref')->nullable();        // the transfer's reference, or the cheque no.
            $table->date('paid_on')->nullable();              // when the money was paid, often before the receipt
            $table->decimal('amount', 12, 2);                 // its fees, before SST
            $table->decimal('sst', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0);
            $table->string('discount_reason')->nullable();
            $table->decimal('total', 12, 2);                  // amount + sst - discount
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('created_by_name');
            $table->dateTime('cancelled_at')->nullable()->index();
            $table->string('cancelled_by')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();

            $table->index('payment_ref');
        });

        Schema::create('receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receipt_id')->constrained()->cascadeOnDelete();
            $table->string('fee', 40)->index();               // a ReceiptFees fee
            $table->string('description')->nullable();        // what it was for, for a fee that doesn't say
            $table->decimal('amount', 12, 2);                 // before SST
            $table->decimal('sst', 12, 2)->default(0);
            $table->timestamps();

            $table->unique(['receipt_id', 'fee']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_lines');
        Schema::dropIfExists('receipts');
    }
};
