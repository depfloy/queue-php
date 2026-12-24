<?php

declare(strict_types=1);

namespace Depfloy\Queue\Failed;

use RuntimeException;

/**
 * The application's failed job store answers, but has no way to list what it holds.
 */
final class StoreCannotBeListed extends RuntimeException
{
}
