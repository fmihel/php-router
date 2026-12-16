<?php

namespace fmihel\router\utils;

class time
{
    public const SECONDS_IN_YEAR   = 31536000;
    public const SECONDS_IN_MONTH  = 2592000;
    public const SECONDS_IN_DAY    = 86400;
    public const SECONDS_IN_HOUR   = 3600;
    public const SECONDS_IN_MINUTE = 60;
    public const SECONDS_IN_SEC    = 1;



    public const SECONDS_IN = [
        'year'   => self::SECONDS_IN_YEAR, // 365 * 86400
        'month'  => self::SECONDS_IN_MONTH,  // 30 * 86400
        'day'    => self::SECONDS_IN_DAY,    // 24 * 3600
        'hour'   => self::SECONDS_IN_HOUR,     // 60 * 60
        'minute' => self::SECONDS_IN_MINUTE,
        'sec'    => self::SECONDS_IN_SEC,
    ];

    public const PERIODS = [
        'year' ,
        'month' ,
        'day'    ,
        'hour'   ,
        'minute' ,
        'sec'
    ];

    public static function dayToSec(float $days): int
    {
        return (int) round($days * self::SECONDS_IN_DAY);
    }

    public static function secToDay(int $seconds): float
    {
        return round($seconds / self::SECONDS_IN_DAY, 5);
    }

    public static function sec(array $param): int
    {
        $totalSeconds = 0;
        foreach (self::SECONDS_IN as $key => $seconds) {
            $period = strtolower($key);
            $exists = array_search($period, self::PERIODS) !== false;

            if ($exists && !empty($param[$key])) {
                $totalSeconds += (int) $param[$period] * $seconds;
            }
        }

        return (int) $totalSeconds;
    }
}
