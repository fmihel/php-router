<?php

namespace fmihel\router\tests;

use fmihel\router\crypto;
use fmihel\router\crypto\define;
use fmihel\router\exceptions\AccessDenied;
use fmihel\router\input;

/**
 * Тесты моста «клиентское шифрование -> распаковка на сервере»
 * (server/crypto/define.php). Проверяется полный контракт из примеров:
 * клиент шифрует data публичным ключом (crypto_box_seal), сервер
 * расшифровывает по паре, восстановленной из staticKey + токен.
 */
class SessionDefineTest extends RouterTestCase
{
    private const STATIC_KEY  = 'wefhg-23434-werf83hjjh-gwerf27jjakskdlsl';
    private const SESSION_KEY = 'session-token-xyz';

    protected function setUp(): void
    {
        parent::setUp();
        // регистрируем распаковщик как в примере 05_crypto/router.php
        define::cryptoUnpacker(function () {
            return [self::STATIC_KEY, self::SESSION_KEY];
        });
    }

    /** Шифрует данные «как клиент»: crypto_box_seal публичным ключом сервера. */
    private function seal(array $data): string
    {
        $keypair = crypto::getKeypair(self::STATIC_KEY, self::SESSION_KEY);
        $pub     = sodium_crypto_box_publickey($keypair);

        return base64_encode(sodium_crypto_box_seal(json_encode($data), $pub));
    }

    public function testDecryptsSealedEnvelope(): void
    {
        $payload = ['text' => 'test3', 'n' => 42];

        $this->setInputEnvelope([
            'enc'  => true,
            'data' => $this->seal($payload),
        ]);

        $this->assertSame($payload, input::data());
    }

    public function testIgnoresEnvelopeWithoutEncFlag(): void
    {
        $raw = ['text' => 'plain'];

        $this->setInputEnvelope([
            'data' => $raw,
        ]);

        // без enc-флага распаковщик возвращает null, input отдаёт как есть
        $this->assertSame($raw, input::data());
    }

    public function testThrowsWhenTokenMissing(): void
    {
        define::cryptoUnpacker(function () {
            return [self::STATIC_KEY, null];
        });

        $this->setInputEnvelope([
            'enc'  => true,
            'data' => $this->seal(['a' => 1]),
        ]);

        $this->expectException(AccessDenied::class);
        $this->expectExceptionMessage('encrypted payload without token');
        input::data();
    }

    public function testThrowsOnBadEncryptedPayload(): void
    {
        $this->setInputEnvelope([
            'enc'  => true,
            'data' => 'not-base64-@@@',
        ]);

        $this->expectException(\Exception::class);
        input::data();
    }
}
