<?php

namespace fmihel\router\tests;

use fmihel\console;
use fmihel\router\utils\time;
use PHPUnit\Framework\TestCase;

/** Тесты server/router.php: построение пути модуля и защита от path traversal. */
class TimeTest extends TestCase
{
    //---------------------------------------------------------------------
    /**
    * Набор тестовых данных для dayToSec: [входной_float, ожидаемый_int]
    */
    public function dayToSecProvider(): array
    {
        return [
            'zero days'        => [0.0, 0],
            'half day'         => [0.5, 43200],
            'one full day'     => [1.0, 86400],
            'one and half day' => [1.5, 129600],
            'one second'       => [1 / 86400, 1],
            'hundred seconds'  => [0.0011574074074074, 100],
            'hundred seconds2' => [0.00116, 100],
            'hundred seconds3' => [0.001157, 100],
            'negative value'   => [-1.5, -129600],
            '1 sec'            => [0.00001,1],
        ];
    }

    /**
     * @dataProvider dayToSecProvider
     */
    public function testDayToSec(float $days, int $expectedSec): void
    {
        $this->assertSame($expectedSec, time::dayToSec($days));
    }

    //---------------------------------------------------------------------
    /**
    * Набор тестовых данных для secToDay: [входной_int, ожидаемый_float]
    */
    public function secToDayProvider(): array
    {
        return [
            'zero days' => [ 0 , 0.0],
            '1 sec'     => [1,0.00001],
            '2 sec'     => [2,0.00002],
            '3 sec'     => [3,0.00003],
        ];
    }
    /**
     * @dataProvider secToDayProvider
     */
    public function testSecToDay(int $sec, float $expectDay): void
    {
        $this->assertSame($expectDay, time::secToDay($sec));
    }

    public function testSec(): void
    {
        // ----------------------------
        $res = time::sec(['sec' => 1]);
        $this->assertEquals(1, $res);
        // ----------------------------
        $res = time::sec(['sec' => 1,'minute' => 2]);
        $this->assertEquals(121, $res);
        // ----------------------------
        $res = time::sec(['year' => 2,'sec' => 2]);
        $this->assertEquals(time::SECONDS_IN_YEAR * 2 + 2, $res);
        // ----------------------------
    }

}
