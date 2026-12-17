<?php

use fmihel\console;
use fmihel\router\input;
use fmihel\router\response;

if (input::existData(['text'])) {
    $data = input::data('text');
} elseif (input::existAttr(['text'])) {
    $data = input::attrs('text');
} else {
    throw new \Exception('no define "text" param');
};


console::log($data);

response::data([
    'state' => 1,
    'handler response',
]);
