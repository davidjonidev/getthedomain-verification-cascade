<?php

namespace App\Services\DomainChecker;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * RDAP (Registration Data Access Protocol) lookup against rdap.org.
 *
 * RDAP is the IETF replacement for WHOIS and is far cleaner to parse — the
 * HTTP status code plus the Content-Type alone are enough to tell us if a
 * domain is registered:
 *
 *   200 + application/rdap+json  →  domain is registered (taken)
 *   404 + application/rdap+json  →  domain is unregistered (available)
 *   anything else                →  inconclusive (fall through to next step)
 *
 * The Content-Type check is crucial: some TLDs return 200/404 with HTML
 * error pages, which would otherwise be misread as authoritative answers.
 */
class RdapChecker
{
    private const TIMEOUT = 3;
    private const POOL_CONCURRENCY = 10;

    public function check(string $domain): ?bool
    {
        try {
            $response = Http::timeout(self::TIMEOUT)->get("https://rdap.org/domain/{$domain}");
            return $this->parseResponse($response->status(), $response->header('Content-Type'));
        } catch (RequestException $e) {
            if ($e->response) {
                return $this->parseResponse($e->response->status(), $e->response->header('Content-Type'));
            }
            return null;
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Concurrent batch lookup — keeps RDAP from dominating wall-clock time
     * when a user submits dozens of names at once.
     *
     * @param  string[]  $domains
     * @return array<string, bool|null>  keyed by domain
     */
    public function checkBatch(array $domains): array
    {
        if (empty($domains)) {
            return [];
        }

        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (string $domain) => $pool->as($domain)
                ->timeout(self::TIMEOUT)
                ->get("https://rdap.org/domain/{$domain}"),
            $domains,
        ), concurrency: self::POOL_CONCURRENCY);

        $results = [];
        foreach ($domains as $domain) {
            try {
                $response = $responses[$domain];
                if ($response instanceof \Illuminate\Http\Client\Response) {
                    $results[$domain] = $this->parseResponse(
                        $response->status(),
                        $response->header('Content-Type'),
                    );
                } else {
                    $results[$domain] = null;
                }
            } catch (\Exception) {
                $results[$domain] = null;
            }
        }

        return $results;
    }

    private function parseResponse(int $status, ?string $contentType): ?bool
    {
        $isRdap = str_contains($contentType ?? '', 'application/rdap+json');

        if ($status === 200 && $isRdap) {
            return true;
        }
        if ($status === 404 && $isRdap) {
            return false;
        }
        return null;
    }
}
