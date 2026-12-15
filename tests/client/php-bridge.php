<?php

/**
 * Мост для кросс-языковых тестов client/Crypto.js <-> server/crypto.php.
 *
 * Читает JSON из STDIN: {static, session, enc?}
 * Возвращает JSON: {pub, plain|null}
 * где plain — расшифрованные данные (если передан enc).
 */
require __DIR__ . '/../../vendor/autoload.php';

$in = json_decode(file_get_contents('php://stdin'), true);

$keypair = \fmihel\router\crypto::getKeypair($in['static'], $in['session']);
$pub     = \fmihel\router\crypto::getPublicKey($keypair);

$plain = null;
if (! empty($in['enc'])) {
    $plain = \fmihel\router\crypto::decrypt($in['enc'], $keypair);
}

echo json_encode(['pub' => $pub, 'plain' => $plain]);
