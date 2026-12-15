<?php

namespace fmihel\router\tests;

use fmihel\router\exceptions\InvalidRoute;
use fmihel\router\router;

/** Тесты server/router.php: построение пути модуля и защита от path traversal. */
class RouterTest extends RouterTestCase
{
    private function base(): array
    {
        return [__DIR__ . '/fixtures/base'];
    }

    private function setRoute(string $route): void
    {
        $this->setInputEnvelope(['to' => $route]);
    }

    public function testEnableFalseForEmptyRoute(): void
    {
        $this->setRoute('');

        $this->assertFalse(router::enable());
    }

    public function testEnableTrueForRoute(): void
    {
        $this->setRoute('handler1');

        $this->assertTrue(router::enable());
    }

    public function testModuleAddsPhpExtension(): void
    {
        $this->setRoute('handler1');

        $module = router::module($this->base());

        $this->assertStringEndsWith('handler1.php', str_replace('\\', '/', $module));
        $this->assertFileExists($module);
    }

    public function testModuleKeepsGivenExtension(): void
    {
        $this->setRoute('handler1.php');

        $module = router::module($this->base());

        $this->assertStringEndsWith('handler1.php', str_replace('\\', '/', $module));
    }

    public function testModuleResolvesDirectoryToIndex(): void
    {
        $this->setRoute('rt');

        $module = router::module($this->base());

        $this->assertStringEndsWith('rt/index.php', str_replace('\\', '/', $module));
        $this->assertFileExists($module);
    }

    public function testEmptyRouteThrows(): void
    {
        $this->setRoute('');

        $this->expectException(InvalidRoute::class);
        router::module($this->base());
    }

    public function testAbsolutePathThrows(): void
    {
        $this->setRoute('/etc/passwd');

        $this->expectException(InvalidRoute::class);
        router::module($this->base());
    }

    public function testDriveLetterPathThrows(): void
    {
        $this->setRoute('C:/windows/system32');

        $this->expectException(InvalidRoute::class);
        router::module($this->base());
    }

    public function testPathTraversalThrows(): void
    {
        $this->setRoute('../secret');

        $this->expectException(InvalidRoute::class);
        router::module($this->base());
    }

    public function testPathTraversalBackslashesThrows(): void
    {
        $this->setRoute('..\\..\\secret');

        $this->expectException(InvalidRoute::class);
        router::module($this->base());
    }

    public function testIllegalCharactersThrow(): void
    {
        $this->setRoute('a|b');

        $this->expectException(InvalidRoute::class);
        router::module($this->base());
    }

    public function testSpaceInRouteThrows(): void
    {
        $this->setRoute('a b');

        $this->expectException(InvalidRoute::class);
        router::module($this->base());
    }

    public function testMissingBaseDirectoryThrows(): void
    {
        $this->setRoute('handler1');

        $this->expectException(InvalidRoute::class);
        router::module([__DIR__ . '/fixtures/does-not-exist']);
    }
}
