<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics\Collectors;

use RunResq\Sensor\Metrics\Collector;

final class LoadCollector implements Collector
{
    public function collect(): array
    {
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;

        return $load === false ? [] : [['load.1m', null, round($load[0], 2)], ['load.5m', null, round($load[1], 2)], ['load.15m', null, round($load[2], 2)]];
    }
}
