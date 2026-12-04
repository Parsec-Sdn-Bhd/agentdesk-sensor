<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Scrub;

use RuntimeException;

/** The scrubber ran past its time budget; the event is dropped, never sent half-scrubbed. */
final class ScrubTimeout extends RuntimeException {}
