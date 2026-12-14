<?php

use fmihel\console;
use fmihel\router\input;
use fmihel\router\response;

$data = input::data();

console::log($data);

response::data(['handler2']);
