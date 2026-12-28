<?php

declare(strict_types=1);

namespace Plugin\AzuracastTraitementFichiers\Service;

use RuntimeException;

/** LRCLIB could not answer now (network, rate limit, server error): try again later. */
final class LrclibUnavailable extends RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfter = 0)
    {
        parent::__construct($message);
    }
}
