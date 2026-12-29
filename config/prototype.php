<?php

return [
    /*
     * Test copies only: the header's menu also lists the demo accounts below,
     * to become any of them without a password. Never where APP_ENV is
     * production, whatever ACCOUNT_SWITCHER says; ACCOUNT_SWITCHER=false turns
     * it off on a test copy too. Switching between two accounts that signed in
     * with their passwords works everywhere (App\Support\SignedInAccounts).
     */
    'demo_switcher' => env('APP_ENV') !== 'production' && env('ACCOUNT_SWITCHER', true),

    'demo_accounts' => [
        'test@example.com',  // Redzuan
        'management@example.com',  // Management
        'ceo@example.com',  // Datuk Hamid, the CEO
        // Staff who approve a step, or tick a status
        'aida.kamaruddin@example.com',  // Operation
        'faizal.rahim@example.com',  // Operation Assistant
        'lim.siewpeng@example.com',  // HOU Operation
        'chong.meiling@example.com',  // Finance
    ],
];
