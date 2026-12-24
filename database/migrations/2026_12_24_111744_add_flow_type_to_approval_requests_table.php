<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which kind of application each request is for (an ApprovalFlow::TYPES key): its subject's type, or for a payment
 * request "payment_" and its purpose. Filled in for every request there is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approval_requests', function (Blueprint $table) {
            $table->string('flow_type', 40)->nullable()->after('subject_id')->index();
        });

        DB::table('approval_requests')->whereNull('flow_type')->where('subject_type', '!=', 'payment_request')->update(['flow_type' => DB::raw('subject_type')]);

        $purposes = DB::table('payment_requests')->pluck('purpose', 'id');
        DB::table('approval_requests')->whereNull('flow_type')->where('subject_type', 'payment_request')->get(['id', 'subject_id'])
            ->groupBy(fn (object $request) => (string) ($purposes[$request->subject_id] ?? ''))
            ->except([''])
            ->each(fn ($requests, string $purpose) => DB::table('approval_requests')->whereIn('id', $requests->pluck('id'))->update(['flow_type' => 'payment_'.$purpose]));
    }

    public function down(): void
    {
        Schema::table('approval_requests', function (Blueprint $table) {
            $table->dropIndex(['flow_type']);
            $table->dropColumn('flow_type');
        });
    }
};
