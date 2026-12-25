<?php

declare(strict_types=1);

namespace Depfloy\Queue\Failed;

/**
 * What a list or a bulk action is limited to. `null` means "any". Times are unix seconds, both
 * ends included.
 */
final class Filter
{
    public function __construct(
        public readonly ?string $job = null,
        public readonly ?string $queue = null,
        public readonly ?string $connection = null,
        public readonly ?int $since = null,
        public readonly ?int $until = null,
    ) {
    }
}
