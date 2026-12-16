<?php

namespace fmihel\router\tests\utils;

use fmihel\router\utils\file;
use PHPUnit\Framework\TestCase;

/** Тесты утилит server/utils/file.php */
class FileTest extends TestCase
{
    public function testJoinEmpty(): void
    {
        $this->assertSame('', file::join());
    }

    public function testJoinSimple(): void
    {
        $this->assertSame('/a/b/c', file::join('a', 'b', 'c'));
    }

    public function testJoinSkipsEmptySegments(): void
    {
        $this->assertSame('/a/b', file::join('a', '', 'b'));
    }

    public function testJoinKeepsLeadingSlash(): void
    {
        $this->assertSame('/root/x', file::join('/root', 'x'));
    }

    public function testJoinNormalizesBackslashes(): void
    {
        $this->assertSame('/a/b/c', file::join('a\\b', 'c'));
    }

    public function testAddExtWhenNoExtension(): void
    {
        $this->assertSame('file.php', file::add_ext('file', 'php'));
    }

    public function testAddExtKeepsExistingExtension(): void
    {
        $this->assertSame('file.php', file::add_ext('file.php', 'php'));
    }

    public function testAddExtTrimsTrailingDot(): void
    {
        $this->assertSame('file.php', file::add_ext('file.', 'php'));
    }

    public function testAddExtStripsLeadingDotInDefaultExt(): void
    {
        $this->assertSame('file.php', file::add_ext('file', '.php'));
    }

    public function testAddExtKeepsPath(): void
    {
        $this->assertSame('a/b.txt', file::add_ext('a/b', 'txt'));
    }
}
