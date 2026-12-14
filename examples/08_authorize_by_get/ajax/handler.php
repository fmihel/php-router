<?php

use fmihel\console;
use fmihel\router\input;
use fmihel\router\response;

if (input::existData(['text1'])) {
    $data = input::data('text');
} elseif (input::existAttr(['text1'])) {
    $data = input::attrs('text');
} else {
    throw new \Exception('no define text1 para,');
};


console::log($data);

response::data([
    'state' => 1,
    'handler response',
]);
