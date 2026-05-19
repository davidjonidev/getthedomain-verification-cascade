<?php

namespace App\Services\DomainChecker;

/**
 * Immutable value object representing one domain check outcome.
 *
 * `confidence` is one of: 'high' | 'medium' | 'low'
 * `method`     is the source that produced the answer:
 *              'dynadot' | 'rdap' | 'dns' | 'whois' | 'domscan'
 */
class DomainResult
{
    public function __construct(
        public readonly string $name,
        public readonly string $domain,
        public readonly string $tld,
        public readonly bool $available,
        public readonly string $confidence,
        public readonly string $method,
    ) {}

    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'domain' => $this->domain,
            'tld' => $this->tld,
            'available' => $this->available,
            'confidence' => $this->confidence,
            'method' => $this->method,
        ];
    }
}
