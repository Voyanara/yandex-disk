<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Domain;

use InvalidArgumentException;

/**
 * A value object refused its input: a programming or input error, not a failure of the Disk.
 * Messages never contain secrets (tokens, public keys, transfer links).
 */
final class InvalidValue extends InvalidArgumentException {}
