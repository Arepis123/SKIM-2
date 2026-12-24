<?php

return [
    /*
     * Whether the header's account switcher is offered: on test copies only,
     * never where APP_ENV is production unless ACCOUNT_SWITCHER=true says so.
     * Each switch is written to the Activity Logs.
     */
    'switcher' => (bool) env('ACCOUNT_SWITCHER', env('APP_ENV') !== 'production'),

    /*
     * Prototype only: accounts treated as already signed in together on this
     * browser, so the header's account switcher can move between them.
     */
    'linked_accounts' => [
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
