<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Console;

use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Health\StoreHealth;
use AgentDesk\Sensor\Health\StoreWatch;
use Illuminate\Console\Command;
use Throwable;

/**
 * `agentdesk-sensor:doctor` (alias `agentdesk-sensor:status`): what this user can and cannot do with the sensor's disk store, and the one-line remedy for each problem. Run it AS THE SCHEDULER'S USER and as php-fpm's.
 * It prints unix ids, modes and counts; it never prints a path under a private root, a file's content, the API key or the endpoint. Exit code 1 when a problem remains.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'agentdesk-sensor:doctor';

    protected $aliases = ['agentdesk-sensor:status'];

    protected $description = 'Check that this user can use the AgentDesk sensor disk store (php-fpm and the scheduler must share it)';

    private const REMEDY = [
        'store_missing' => 'The sensor storage directory cannot be created: make storage/ writable by this user.',
        'store_unwritable' => 'A sensor directory is not writable by this user: run both php-fpm and the scheduler as the SAME user, or share a group (see docs/setup.md).',
        'store_foreign' => 'Another user owns files or directories this user cannot change (php-fpm and the scheduler run as different users): same user, or a shared group with a setgid 2770 directory and umask 0007 (docs/setup.md).',
        'drain_stale' => 'Request windows are waiting and nothing has drained them for 30 minutes: is `schedule:run` running every minute, as a user that can write storage/agentdesk-sensor?',
        'windows_stuck' => 'Request windows older than three hours were not removed: the scheduler\'s user cannot delete what php-fpm wrote (docs/setup.md).',
    ];

    public function handle(StoreHealth $health, StoreWatch $watch, Counter $counter): int
    {
        try {
            $this->line('user id '.$health->uid().', '.PHP_SAPI.', PHP '.PHP_VERSION);
            $this->line('sensor enabled: '.(config('agentdesk-sensor.enabled', true) ? 'yes' : 'no').'; keyed: '.(config('agentdesk-sensor.endpoint') && config('agentdesk-sensor.api_key') ? 'yes' : 'no').'; facts: '.(config('agentdesk-sensor.facts.enabled', false) ? 'on' : 'off'));
            $state = $health->inspect();
            foreach ($state['dirs'] as $name => $d) {
                $this->line(sprintf('%-9s %s owner %s mode %s %s files %d%s', $name === '.' ? '(root)' : $name, $d['exists'] ? 'present' : 'absent ', $d['owner'] ?? '-', $d['mode'] ?? '-', $d['exists'] ? ($d['writable'] ? 'writable  ' : 'READ-ONLY ') : '          ', $d['files'], $d['oldest_age'] !== null ? ', oldest '.$d['oldest_age'].'s' : ''));
            }
            $this->line('drain marker: '.($state['marker_age'] === null ? 'none yet' : $state['marker_age'].'s ago'));
            $this->line('store_unhealthy count: '.$counter->value(StoreWatch::COUNTER));
            $problems = array_keys($state['problems']);
            if ($problems === []) {
                $this->info('OK: this user can use the sensor store.');

                return self::SUCCESS;
            }
            $healed = $health->heal();
            if ($healed > 0) {
                $this->line("Fixed {$healed} entr".($healed === 1 ? 'y' : 'ies').' this user owns (owner permission bits only).');
            }
            $problems = $watch->run();
            foreach ($problems as $code) {
                $this->error($code.': '.(self::REMEDY[$code] ?? 'see docs/setup.md'));
            }

            return $problems === [] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('The doctor could not finish.');

            return self::FAILURE;
        }
    }
}
