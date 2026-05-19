<?php

namespace App\Services\DomainChecker;

use Iodev\Whois\Factory;
use Iodev\Whois\Loaders\SocketLoader;

/**
 * Raw WHOIS lookup over TCP port 43.
 *
 * WHOIS responses are unstructured plain text with wildly different formats
 * per registry. We try the structured parser first (io-developer/php-whois)
 * and fall back to substring matching against well-known "not registered"
 * phrases — these are stable enough across registries to be reliable.
 *
 * Marked "medium" confidence in the pipeline because the response is
 * unstructured and registries occasionally rate-limit or rephrase.
 */
class WhoisChecker
{
    private const AVAILABLE_PATTERNS = [
        'no match for domain',
        'no match for',
        'not found',
        'no data found',
        'no entries found',
        'domain not found',
        'no information available',
        'status: free',
        'status: available',
        'is available for registration',
    ];

    private function createWhois(): \Iodev\Whois\Whois
    {
        $loader = new SocketLoader();
        $loader->setTimeout(3); // default is 60s — far too slow for an interactive UI
        return Factory::get()->createWhois($loader);
    }

    public function check(string $domain): ?bool
    {
        try {
            $info = $this->createWhois()->loadDomainInfo($domain);
            return $info !== null;
        } catch (\Exception) {
            return $this->checkRaw($domain);
        }
    }

    private function checkRaw(string $domain): ?bool
    {
        try {
            $response = $this->createWhois()->lookupDomain($domain);
            $text = strtolower($response->text ?? '');

            if (empty($text)) {
                return null;
            }

            foreach (self::AVAILABLE_PATTERNS as $pattern) {
                if (str_contains($text, $pattern)) {
                    return false;
                }
            }

            return true;
        } catch (\Exception) {
            return null;
        }
    }
}
