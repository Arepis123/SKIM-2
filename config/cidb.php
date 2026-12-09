<?php

/*
 * CIDB registration reference data.
 * Prototype: a sample of specializations. Replace with the official CIDB list before going live.
 */
return [
    'categories' => [
        'B' => 'Building',
        'CE' => 'Civil Engineering',
        'M' => 'Mechanical',
    ],

    // Code => name. The code's letters give its category (B05 → B, CE11 → CE, M18 → M).
    'specializations' => [
        'B01' => 'Prefabricated Building System',
        'B02' => 'Steel Structure',
        'B03' => 'Restoration and Conservation',
        'B04' => 'General Building Works',
        'B05' => 'Piling',
        'CE01' => 'Road and Pavement',
        'CE02' => 'Bridge and Jetty',
        'CE03' => 'Marine Structure',
        'CE11' => 'Concrete Repair',
        'CE21' => 'General Civil Engineering Works',
        'M01' => 'Air Conditioning and Ventilation',
        'M04' => 'Lift and Escalator',
        'M15' => 'Fire Protection System',
        'M18' => 'Hot Water System',
    ],
];
