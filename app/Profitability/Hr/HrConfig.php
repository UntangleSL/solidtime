<?php

declare(strict_types=1);

namespace App\Profitability\Hr;

use App\Microsoft365\MicrosoftConfig;

/**
 * Typed view over config/hr.php. The connection serves the one organization Microsoft users join, because
 * a person created from the HR app signs in with Microsoft.
 *
 * Stateless on purpose: every call reads the config repository.
 */
final class HrConfig
{
    public function __construct(private readonly MicrosoftConfig $microsoft) {}

    public function isConfigured(): bool
    {
        return $this->host() !== null && $this->token() !== '' && $this->organizationId() !== null;
    }

    /**
     * Without a trailing slash; only meaningful when host() is not null.
     */
    public function url(): string
    {
        return rtrim($this->string('hr.url'), '/');
    }

    /**
     * The host of the HR app, or null when the address is blank or not https (the key must never travel
     * over plain http).
     */
    public function host(): ?string
    {
        $parts = parse_url($this->url());
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https') {
            return null;
        }
        $host = $parts['host'] ?? '';

        return $host === '' ? null : $host;
    }

    public function token(): string
    {
        return $this->string('hr.token');
    }

    public function organizationId(): ?string
    {
        return $this->microsoft->organizationId();
    }

    /**
     * @return list<string>
     */
    public function allowedDomains(): array
    {
        return $this->microsoft->allowedDomains();
    }

    public function seconds(string $key, int $default): int
    {
        $value = config('hr.'.$key);

        return is_int($value) && $value > 0 ? $value : $default;
    }

    private function string(string $key): string
    {
        $value = config($key);

        return is_string($value) ? trim($value) : '';
    }
}
