<?php

namespace App\Support;

use Throwable;

/**
 * Resolves the whitelabel brand for a request host from config/branding.php.
 *
 * Deliberately stateless: no static memoization, because Octane keeps the
 * application (and this class) alive across requests and a cached brand would
 * leak from one host to the next. Values are read through config() each call.
 */
class Branding
{
    /**
     * Brand for the current request host.
     *
     * Safe in console/queue workers: if no request is bound, the default
     * brand is returned instead of throwing.
     */
    public static function current(): array
    {
        if (! app()->bound('request')) {
            return static::forHost(null);
        }

        try {
            $host = app('request')->getHost();
        } catch (Throwable) {
            $host = null;
        }

        return static::forHost($host);
    }

    /**
     * Brand array for a host, falling back to the default brand.
     */
    public static function forHost(?string $host): array
    {
        $brand = config('branding.brands.' . static::brandKeyForHost($host));

        if (is_array($brand)) {
            return $brand;
        }

        $fallback = config('branding.brands.' . static::defaultKey());

        return is_array($fallback) ? $fallback : [];
    }

    /**
     * Brand key for a host: exact host or any subdomain of a configured host.
     */
    public static function brandKeyForHost(?string $host): string
    {
        $host = is_string($host) ? strtolower(trim($host)) : '';
        $host = rtrim($host, '.');

        if ($host === '') {
            return static::defaultKey();
        }

        $hosts = config('branding.hosts', []);

        if (is_array($hosts)) {
            foreach ($hosts as $pattern => $brandKey) {
                $pattern = strtolower(trim((string) $pattern));

                if ($pattern === '') {
                    continue;
                }

                if ($host !== $pattern && ! str_ends_with($host, '.' . $pattern)) {
                    continue;
                }

                // Ignore a mapping that points at a brand that does not exist
                // and keep looking at the remaining hosts.
                if (static::brandExists($brandKey)) {
                    return $brandKey;
                }
            }
        }

        return static::defaultKey();
    }

    /**
     * Configured default brand key, or the first configured brand key when
     * the default entry is missing/broken.
     */
    protected static function defaultKey(): string
    {
        $default = config('branding.default');

        if (static::brandExists($default)) {
            return $default;
        }

        $brands = config('branding.brands', []);

        if (is_array($brands)) {
            foreach (array_keys($brands) as $key) {
                if (static::brandExists((string) $key)) {
                    return (string) $key;
                }
            }
        }

        return is_string($default) && $default !== '' ? $default : 'belajarcerdas';
    }

    protected static function brandExists(mixed $key): bool
    {
        if (! is_string($key) || $key === '') {
            return false;
        }

        return is_array(config('branding.brands.' . $key));
    }
}
