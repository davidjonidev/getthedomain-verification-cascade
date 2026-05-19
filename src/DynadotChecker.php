<?php

namespace App\Services\DomainChecker;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Dynadot v2 Restful API — first step in the cascade.
 *
 * Free, authoritative across every TLD Dynadot sells (which is nearly all
 * of the ones GetTheDomain offers). Requests are signed with an
 * HMAC-SHA256 signature derived from the API key + secret + a per-request
 * UUID; the signature is sent in `X-Signature` alongside the bearer token.
 *
 * The "Regular" tier enforces 1 request/second, so the batch method
 * throttles itself with a microtime-based sleep rather than relying on
 * external rate-limiter middleware (one fewer infra dependency to manage).
 */
class DynadotChecker
{
    private const PRODUCTION_URL = 'https://api.dynadot.com';
    private const SANDBOX_URL = 'https://api-sandbox.dynadot.com';
    private const TIMEOUT = 3;

    public function check(string $domain): ?bool
    {
        $credentials = $this->getCredentials();
        if (! $credentials) {
            return null;
        }

        [$apiKey, $apiSecret, $baseUrl] = $credentials;
        return $this->checkDomain($domain, $apiKey, $apiSecret, $baseUrl);
    }

    /**
     * Sequential batch check throttled to 1 req/sec.
     *
     * Streams each result via $onResult so the UI can render answers as
     * they arrive instead of waiting for the whole batch to finish.
     *
     * @param  string[]  $domains
     * @param  callable|null  $onResult  fn(string $domain, ?bool $taken): void
     * @return array<string, bool|null>
     */
    public function checkBatch(array $domains, ?callable $onResult = null): array
    {
        $credentials = $this->getCredentials();
        if (! $credentials) {
            return [];
        }

        [$apiKey, $apiSecret, $baseUrl] = $credentials;

        $results = [];
        $lastRequestTime = 0.0;

        foreach ($domains as $domain) {
            $elapsed = microtime(true) - $lastRequestTime;
            if ($lastRequestTime > 0 && $elapsed < 1.0) {
                usleep((int) ((1.0 - $elapsed) * 1_000_000));
            }

            $lastRequestTime = microtime(true);
            $taken = $this->checkDomain($domain, $apiKey, $apiSecret, $baseUrl);
            $results[$domain] = $taken;

            if ($onResult) {
                $onResult($domain, $taken);
            }
        }

        return $results;
    }

    private function checkDomain(string $domain, string $apiKey, string $apiSecret, string $baseUrl): ?bool
    {
        try {
            $path = "/restful/v2/domains/{$domain}/search";
            $requestId = Str::uuid()->toString();
            $stringToSign = $apiKey . "\n" . $path . "\n" . $requestId . "\n"; // empty body
            $signature = base64_encode(hash_hmac('sha256', $stringToSign, $apiSecret, true));

            $response = Http::timeout(self::TIMEOUT)
                ->withHeaders([
                    'Authorization' => "Bearer {$apiKey}",
                    'X-Signature' => $signature,
                    'X-Request-ID' => $requestId,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ])
                ->get("{$baseUrl}{$path}");

            if (! $response->ok()) {
                return null;
            }

            return $this->parseResponse($response->json());
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Dynadot's `available` field is sometimes a bool, sometimes the strings
     * "yes" / "no". Normalise here so the pipeline only deals with bool|null.
     */
    private function parseResponse(?array $data): ?bool
    {
        if (! $data || ! isset($data['data']['available'])) {
            return null;
        }

        $available = $data['data']['available'];

        if (is_string($available)) {
            $available = strtolower($available);
            if ($available === 'yes') return false;
            if ($available === 'no')  return true;
        }

        if (is_bool($available)) {
            return ! $available;
        }

        return null;
    }

    private function getCredentials(): ?array
    {
        $sandbox = config('services.dynadot.sandbox', false);

        $apiKey    = $sandbox ? config('services.dynadot.sandbox_key')    : config('services.dynadot.key');
        $apiSecret = $sandbox ? config('services.dynadot.sandbox_secret') : config('services.dynadot.secret');
        $baseUrl   = $sandbox ? self::SANDBOX_URL                          : self::PRODUCTION_URL;

        if (empty($apiKey) || empty($apiSecret)) {
            return null;
        }

        return [$apiKey, $apiSecret, $baseUrl];
    }
}
