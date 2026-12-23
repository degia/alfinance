<?php

namespace App\Services\RemoteImages;

/**
 * Pencarian DNS, dipisah supaya bisa diganti di test.
 */
class HostResolver
{
    /**
     * @return array<int, string> alamat IPv4 milik host
     */
    public function resolve(string $host): array
    {
        return gethostbynamel($host.'.') ?: [];
    }
}
