<?php

use App\Models\ReceiptLine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The service tax rate a receipt was issued at, printed on it ("Service Tax @ 8%"): a rate changed since doesn't change
 * it. And its SST is CLAB's own only, as on legacy's printed receipt: an insurer's SST is part of what is passed on to
 * the insurer, so it moves to the amount. The total stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->decimal('sst_percent', 5, 2)->default(8)->after('sst');
        });

        $this->moveInsurersSst(1);
    }

    public function down(): void
    {
        $this->moveInsurersSst(-1);

        Schema::table('receipts', function (Blueprint $table) {
            $table->dropColumn('sst_percent');
        });
    }

    /** From SST to the amount (1), or back (-1). */
    private function moveInsurersSst(int $way): void
    {
        ReceiptLine::toBase()->whereIn('fee', ['insurance_ig', 'insurance_fwhs', 'insurance_fwcs'])->where('sst', '>', 0)
            ->selectRaw('receipt_id, sum(sst) as sst')->groupBy('receipt_id')->orderBy('receipt_id')->get()
            ->each(fn (object $row) => DB::table('receipts')->where('id', $row->receipt_id)->update([
                'amount' => DB::raw('amount + '.$way * (float) $row->sst),
                'sst' => DB::raw('sst - '.$way * (float) $row->sst),
            ]));
    }
};
