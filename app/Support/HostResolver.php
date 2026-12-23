<?php

namespace App\Support;

/**
 * Finds the addresses of a host. Separate so tests need no DNS.
 */
class HostResolver
{
    /**
     * @return list<string> IPv4 addresses
     */
    public function resolve(string $host): array
    {
        return gethostbynamel($host) ?: [];
    }
}
