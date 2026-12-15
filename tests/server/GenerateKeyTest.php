<?php

namespace fmihel\router\tests;

use PHPUnit\Framework\TestCase;

use function fmihel\router\utils\generateKey;

/** Тесты генератора ключей server/utils/generateKey.php */
class GenerateKeyTest extends TestCase
{
    public function testHexKeyLengthAndAlphabet(): void
    {
        $key = generateKey();

        $this->assertSame(64, strlen($key));
        $this->assertMatchesRegularExpression('#^[0-9a-f]{64}$#', $key);
    }

    public function testBase64KeyLengthAndDecoding(): void
    {
        $key = generateKey(true);

        $this->assertSame(44, strlen($key));
        $this->assertMatchesRegularExpression('#^[A-Za-z0-9+/]{43}=$#', $key);

        $raw = sodium_base642bin($key, SODIUM_BASE64_VARIANT_ORIGINAL);
        $this->assertSame(32, strlen($raw));
    }

    public function testKeysAreRandom(): void
    {
        $this->assertNotSame(generateKey(), generateKey());
        $this->assertNotSame(generateKey(true), generateKey(true));
    }
}
