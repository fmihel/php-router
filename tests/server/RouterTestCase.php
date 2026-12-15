<?php

namespace fmihel\router\tests;

use fmihel\router\input;
use fmihel\router\session;
use PHPUnit\Framework\TestCase;

/**
 * Базовый TestCase для серверных тестов.
 *
 * Классы router::input и router::session держат состояние в статических
 * свойствах и кэшируют прочитанный запрос, поэтому между тестами состояние
 * сбрасывается через reflection.
 */
abstract class RouterTestCase extends TestCase
{
    private const INPUT_STATICS = [
        '_data',
        '_data_is_ready',
        '_route',
        '_route_is_ready',
        '_envelope',
        '_envelope_is_ready',
        '_unpacker',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetInput();
    }

    protected function tearDown(): void
    {
        $this->resetInput();
        parent::tearDown();
    }

    /** Сбрасывает статическое состояние input и очищает суперглобальные массивы. */
    protected function resetInput(): void
    {
        $_GET    = [];
        $_POST   = [];
        $_COOKIE = [];
        $_SERVER = [];

        $ref = new \ReflectionClass(input::class);
        foreach (self::INPUT_STATICS as $name) {
            $prop = $ref->getProperty($name);
            $prop->setAccessible(true);
            $prop->setValue(null, null);
        }
    }

    /** Задаёт «сырой» конверт запроса, который обычно читается из php://input. */
    protected function setInputEnvelope(array $envelope): void
    {
        $ref = new \ReflectionClass(input::class);

        // ВАЖНО: getProperty() каждый раз возвращает НОВЫЙ объект,
        // а setAccessible() действует только на конкретный экземпляр,
        // поэтому свойство нужно сохранить в переменную.
        $prop = $ref->getProperty('_envelope');
        $prop->setAccessible(true);
        $prop->setValue(null, $envelope);

        $ready = $ref->getProperty('_envelope_is_ready');
        $ready->setAccessible(true);
        $ready->setValue(null, true);
    }

    /** Чтение статического свойства (в т.ч. protected/private). */
    protected function getStatic(string $class, string $property)
    {
        $prop = new \ReflectionProperty($class, $property);
        $prop->setAccessible(true);
        return $prop->getValue();
    }

    /** Запись статического свойства (в т.ч. protected/private). */
    protected function setStatic(string $class, string $property, $value): void
    {
        $prop = new \ReflectionProperty($class, $property);
        $prop->setAccessible(true);
        $prop->setValue($value);
    }

    /** Текущий выпущенный session-токен. */
    protected function sessionToken(): string
    {
        return (string) $this->getStatic(session::class, 'token');
    }
}
