<?php

use fmihel\console;
use fmihel\router\input;
use fmihel\router\response;

$data = input::data('text');

console::log($data);

$claims = session::claims();

response::data([
    'state'     => 1,
    'handler response',
    'expiresIn' => $claims['expiresIn'] ?? null,
    'refreshed' => session::refreshedToken() !== null,
]);
