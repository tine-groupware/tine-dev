<?php

// the process engine of the process app (compose module operaton): tine talks to its REST API, all connections go
// from tine to the engine
return [
    'Processes' => [
        'engine' => [
            'type' => 'operaton',
            'url' => 'http://operaton:8080/engine-rest',
        ],
    ],
];
