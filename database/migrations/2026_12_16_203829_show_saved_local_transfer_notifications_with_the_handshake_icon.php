<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Local Transfer's icon is now the handshake. A notification keeps the icon it was sent with (components/notification-row),
 * so those already sent about local transfers (approval requests, notices) are given it too. Only they had the arrows.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->swap('arrow-left-right', 'handshake');
    }

    public function down(): void
    {
        $this->swap('handshake', 'arrow-left-right');
    }

    private function swap(string $from, string $to): void
    {
        DB::table('notifications')->where('data', 'like', "%\"icon\":\"{$from}\"%")->update([
            'data' => DB::raw("REPLACE(data, '\"icon\":\"{$from}\"', '\"icon\":\"{$to}\"')"),
        ]);
    }
};
