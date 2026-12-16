<?php

return [
    /*
     * Prototype only: accounts treated as already signed in together on this
     * browser, so the header's account switcher can move between them.
     */
    'linked_accounts' => [
        'test@example.com',  // Redzuan
        'management@example.com',  // Management
        'ceo@example.com',  // Datuk Hamid, a second CEO
        // Staff with a step in the VDR approval chain
        'aida.kamaruddin@example.com',  // Operation
        'faizal.rahim@example.com',  // Operation Assistant
        'lim.siewpeng@example.com',  // HOU Operation
        'chong.meiling@example.com',  // Finance
    ],
];
