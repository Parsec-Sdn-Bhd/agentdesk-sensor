<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Scrub;

use RuntimeException;

/** An image could not be stripped of its metadata (it is malformed, truncated, of an unexpected shape or too big): the relay answers the scrub failure and sends nothing. */
final class ImageStripFailed extends RuntimeException {}
