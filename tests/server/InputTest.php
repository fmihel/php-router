<?php

namespace fmihel\router\tests;

use fmihel\router\exceptions\InputException;
use fmihel\router\input;

/** Тесты server/input.php (обёртка над телом запроса и GET-параметрами). */
class InputTest extends RouterTestCase
{
    public function testDataReturnsWholePayload(): void
    {
        $this->setInputEnvelope(['data' => ['a' => 1, 'b' => 2]]);

        $this->assertSame(['a' => 1, 'b' => 2], input::data());
    }

    public function testDataByName(): void
    {
        $this->setInputEnvelope(['data' => ['a' => 1, 'b' => 2]]);

        $this->assertSame(1, input::data('a'));
    }

    public function testDataMissingThrows(): void
    {
        $this->setInputEnvelope(['data' => ['a' => 1]]);

        $this->expectException(InputException::class);
        input::data('z');
    }

    public function testDataMissingReturnsDefault(): void
    {
        $this->setInputEnvelope(['data' => ['a' => 1]]);

        $this->assertSame('def', input::data('z', 'def'));
    }

    public function testAttrsFromGet(): void
    {
        $_GET = ['x' => 'y', 'n' => '2'];

        $this->assertSame('y', input::attrs('x'));
        $this->assertSame(['x' => 'y', 'n' => '2'], input::attrs());
    }

    public function testAttrsMissingThrows(): void
    {
        $_GET = ['x' => 'y'];

        $this->expectException(InputException::class);
        input::attrs('z');
    }

    public function testAttrsMissingReturnsDefault(): void
    {
        $_GET = ['x' => 'y'];

        $this->assertSame(5, input::attrs('z', 5));
    }

    public function testExistData(): void
    {
        $this->setInputEnvelope(['data' => ['a' => 1, 'b' => 2]]);

        $this->assertTrue(input::existData(['a']));
        $this->assertTrue(input::existData(['a', 'b']));
        $this->assertFalse(input::existData(['a', 'c']));
        $this->assertFalse(input::existData([]));
    }

    public function testExistAttr(): void
    {
        $_GET = ['a' => 1];

        $this->assertTrue(input::existAttr(['a']));
        $this->assertFalse(input::existAttr(['b']));
        $this->assertFalse(input::existAttr([]));
    }

    public function testRouteFromEnvelope(): void
    {
        $this->setInputEnvelope(['to' => 'handler1']);

        $this->assertSame('handler1', input::route());
    }

    public function testRouteFromGetOverridesEnvelope(): void
    {
        $this->setInputEnvelope(['to' => 'from-envelope']);
        $_GET = ['to' => 'from-get'];

        $this->assertSame('from-get', input::route());
    }

    public function testRouteEmptyWhenNothing(): void
    {
        $this->assertSame('', input::route());
    }

    public function testUnpackerTransformsData(): void
    {
        $this->setInputEnvelope(['data' => ['a' => 1], 'enc' => true]);
        input::setUnpacker(function ($raw, array $envelope) {
            $this->assertTrue($envelope['enc']);
            return ['decoded' => true];
        });

        $this->assertSame(['decoded' => true], input::data());
    }

    public function testUnpackerNullFallsBackToRaw(): void
    {
        $this->setInputEnvelope(['data' => ['a' => 1]]);
        input::setUnpacker(function () {
            return null;
        });

        $this->assertSame(['a' => 1], input::data());
    }
}
