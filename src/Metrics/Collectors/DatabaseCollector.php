<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics\Collectors;

use AgentDesk\Sensor\Metrics\Collector;
use Illuminate\Support\Facades\DB;

/** Three read-only statements on the host's default connection (no new credential). pgsql and mysql only; any other driver reports nothing. */
final class DatabaseCollector implements Collector
{
    public function collect(): array
    {
        $db = DB::connection();
        $driver = $db->getDriverName();
        if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            return [];
        }
        $started = hrtime(true);
        $db->select('select 1');
        $out = [['db.ping_ms', null, round((hrtime(true) - $started) / 1_000_000, 2)]];
        if ($driver === 'pgsql') {
            $connections = $db->selectOne('select count(*) as v from pg_stat_activity where datname = current_database()');
            $size = $db->selectOne('select pg_database_size(current_database()) as v');
        } else {
            $connections = $db->selectOne("show status like 'Threads_connected'");
            $size = $db->selectOne('select coalesce(sum(data_length + index_length), 0) as v from information_schema.tables where table_schema = database()');
        }
        $c = $connections === null ? null : (array) $connections;
        $s = $size === null ? null : (array) $size;
        $cv = $c['v'] ?? $c['Value'] ?? null;
        if (is_numeric($cv)) {
            $out[] = ['db.connections', null, (int) $cv];
        }
        if (is_numeric($s['v'] ?? null)) {
            $out[] = ['db.size_bytes', null, (int) $s['v']];
        }

        return $out;
    }
}
