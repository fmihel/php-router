<?php

namespace fmihel\router\tests;

use fmihel\router\crypto;
use PHPUnit\Framework\TestCase;

/**
 * Тесты модуля шифрования server/crypto.php.
 *
 * Проверяется детерминированное получение пары ключей из
 * (staticKey, sessionKey), формирование публичного ключа и
 * расшифровка sealed-box (crypto_box_seal), которую формирует клиент.
 */
class CryptoTest extends TestCase
{
    private const STATIC_KEY  = 'wefhg-23434-werf83hjjh-gwerf27jjakskdlsl';
    private const SESSION_KEY = 'session-token-xyz';

    public function testKeypairReturnsValidSodiumPair(): void
    {
        $keypair = crypto::getKeypair(self::STATIC_KEY, self::SESSION_KEY);

        $this->assertIsString($keypair);
        $this->assertNotEmpty($keypair);
        $this->assertSame(
            SODIUM_CRYPTO_BOX_PUBLICKEYBYTES,
            strlen(sodium_crypto_box_publickey($keypair))
        );
        $this->assertSame(
            SODIUM_CRYPTO_BOX_SECRETKEYBYTES,
            strlen(sodium_crypto_box_secretkey($keypair))
        );
    }

    public function testKeypairIsDeterministic(): void
    {
        $a = crypto::getKeypair(self::STATIC_KEY, self::SESSION_KEY);
        $b = crypto::getKeypair(self::STATIC_KEY, self::SESSION_KEY);

        $this->assertSame($a, $b);
    }

    public function testKeypairDependsOnBothKeys(): void
    {
        $base = crypto::getKeypair(self::STATIC_KEY, self::SESSION_KEY);

        $otherSession = crypto::getKeypair(self::STATIC_KEY, 'other-session');
        $otherStatic  = crypto::getKeypair('other-static-key', self::SESSION_KEY);

        $this->assertNotSame($base, $otherSession);
        $this->assertNotSame($base, $otherStatic);
    }

    public function testPublicKeyIsBase64OfPublicKey(): void
    {
        $keypair = crypto::getKeypair(self::STATIC_KEY, self::SESSION_KEY);
        $pub     = crypto::getPublicKey($keypair);

        // ORIGINAL variant base64: 32 байта -> 44 символа, один '='
        $this->assertMatchesRegularExpression('#^[A-Za-z0-9+/]{43}=$#', $pub);

        $decoded = base64_decode($pub, true);
        $this->assertNotFalse($decoded);
        $this->assertSame(SODIUM_CRYPTO_BOX_PUBLICKEYBYTES, strlen($decoded));
        $this->assertSame(sodium_crypto_box_publickey($keypair), $decoded);
    }

    public function testDecryptRoundTripSeal(): void
    {
        $keypair = crypto::getKeypair(self::STATIC_KEY, self::SESSION_KEY);
        $pub     = sodium_crypto_box_publickey($keypair);

        $payload = json_encode(['text' => 'привет', 'n' => 42]);
        $sealed  = sodium_crypto_box_seal($payload, $pub);

        $out = crypto::decrypt(base64_encode($sealed), $keypair);

        $this->assertSame($payload, $out);
    }

    public function testDecryptInvalidBase64Throws(): void
    {
        $keypair = crypto::getKeypair(self::STATIC_KEY, self::SESSION_KEY);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid base64 payload');

        crypto::decrypt('!!! not base64 !!!', $keypair);
    }

    public function testDecryptTamperedPayloadThrows(): void
    {
        $keypair = crypto::getKeypair(self::STATIC_KEY, self::SESSION_KEY);
        $sealed  = sodium_crypto_box_seal('hello world', sodium_crypto_box_publickey($keypair));

        // портим первый байт шифртекста
        $sealed[0] = $sealed[0] ^ "\xFF";

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Decryption failed or data tampered');

        crypto::decrypt(base64_encode($sealed), $keypair);
    }

    public function testDecryptWithWrongKeypairThrows(): void
    {
        $keypair = crypto::getKeypair(self::STATIC_KEY, self::SESSION_KEY);
        $wrong   = crypto::getKeypair(self::STATIC_KEY, 'other-session');

        $sealed = sodium_crypto_box_seal('hello world', sodium_crypto_box_publickey($keypair));

        $this->expectException(\Exception::class);

        crypto::decrypt(base64_encode($sealed), $wrong);
    }
}
