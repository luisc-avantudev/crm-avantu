<?php

namespace App\Domain\Integrations\Support;

use RuntimeException;

/** The source system did not answer or answered something unusable. */
final class ConnectorUnavailable extends RuntimeException {}
