<?php

namespace App\Services\DomainChecker;

/**
 * Fast DNS lookup using PHP's built-in checkdnsrr().
 *
 * Returns:
 *   true   the domain has A records — it's taken
 *   false  no A records — inconclusive (could be parked / unconfigured)
 *   null   resolver error
 *
 * checkdnsrr() is preferred over dns_get_record() because it returns a bool
 * directly and skips the array allocation we'd otherwise throw away.
 */
class DnsChecker
{
    public function check(string $domain): ?bool
    {
        try {
            if (@checkdnsrr($domain, 'A')) {
                return true;
            }
            return false;
        } catch (\Exception) {
            return null;
        }
    }
}
