# Domain availability verification cascade

A code sample from [getthedomain.app](https://getthedomain.app) — a bulk
domain availability checker. This repo extracts the verification pipeline
in isolation so the engineering decisions are easy to read end to end.

The pipeline answers one question: **is this domain available to register?**
It does so by cascading through five independent sources, ordered so the
cheapest authoritative answer wins.

## The problem

Domain availability is surprisingly hard to determine reliably. Each
mechanism has different failure modes:

| Source     | Cost  | Failure mode |
|------------|-------|--------------|
| Registrar API (Dynadot) | Free | Rate-limited (1 rps free tier), occasional outages |
| RDAP       | Free  | Half the TLDs return HTML instead of `rdap+json` |
| DNS        | Free  | Can prove "taken" but never "available" — parked domains have no records |
| WHOIS      | Free  | Unstructured text, format varies by registry, frequent rate limits |
| Paid API   | $$    | Authoritative, but every call costs money |

A naive "always call the paid API" implementation works but costs money for
every query — and most queries don't need it. A naive "DNS only"
implementation is free but mis-reports parked / unconfigured domains as
available, which is the worst possible failure mode for this product.

## The approach

A cascade. Each step returns `true` (taken), `false` (available), or
`null` (inconclusive). The first definite answer wins and the rest are
skipped:

```
1. Dynadot API      — free, authoritative for supported TLDs
2. RDAP             — free, structured JSON (skipped for TLDs that return HTML)
3. DNS              — free, instant; can only prove "taken"
4. WHOIS            — free, pattern-matched (medium confidence)
5. DomScan (paid)   — only reached when everything above is inconclusive
```

Two TLD-specific lists tune the order:

- `SKIP_RDAP_TLDS` — TLDs whose RDAP servers return `text/html` instead of
  `application/rdap+json`. Their answers are unreliable, so we skip them
  entirely rather than parse junk.
- `DNS_FAST_TLDS` — TLDs whose authoritative DNS responds quickly and
  reliably enough that DNS can run before RDAP without losing accuracy.

The result includes a `confidence` field (`high` / `medium` / `low`) so the
UI can surface how trustworthy each answer is. WHOIS is `medium` because
its responses are pattern-matched plain text; DNS-only fallbacks are
`low` because absence of records doesn't prove availability.

## Measurable outcome

In production, ~90% of queries are resolved by the free sources (Dynadot →
RDAP → DNS → WHOIS) before the paid DomScan API is ever consulted. That's
roughly a 10× reduction in marginal cost per check versus a paid-API-only
implementation, with no measurable loss of accuracy.

The paid checker also enforces a hard monthly budget cap (below the plan
limit) so a traffic spike can never trigger an overage — it just degrades
gracefully to the previous step's "low confidence" result.

## Trade-offs worth calling out

- **Pattern-matched WHOIS.** Parsing free-form text is fragile, but every
  alternative (per-registry parsers, paid WHOIS APIs) is worse for this
  use case. The patterns covered handle the registries we see in practice;
  unmatched responses fall through to `null` and let the next step decide.

- **Sequential 1 rps throttle on Dynadot.** A token-bucket middleware
  would be more elegant, but `usleep()` on `microtime()` deltas removes a
  whole infrastructure dependency (Redis) from this specific path. The
  bulk-check endpoint runs Dynadot in parallel with RDAP for the rest of
  the batch, so this throttle never becomes the critical path.

- **No caching of results.** Every search hits the live sources. Domain
  availability changes in real time, and a stale "available" cache hit is
  the only failure mode worse than being slow. Results are persisted for
  demand analytics, never read back as cache.

- **Graceful degradation over hard failures.** Every checker returns
  `null` on error rather than throwing. A missing API key, a timeout, a
  malformed response — none of them break the user's request; the
  pipeline simply walks to the next step.

## Files

- [`src/DomainCheckPipeline.php`](src/DomainCheckPipeline.php) — orchestrator
- [`src/DomainResult.php`](src/DomainResult.php) — immutable value object
- [`src/DynadotChecker.php`](src/DynadotChecker.php) — HMAC-signed registrar API
- [`src/RdapChecker.php`](src/RdapChecker.php) — RDAP with concurrent pool for batches
- [`src/DnsChecker.php`](src/DnsChecker.php) — `checkdnsrr()` wrapper
- [`src/WhoisChecker.php`](src/WhoisChecker.php) — port-43 WHOIS with pattern matching
- [`src/DomscanChecker.php`](src/DomscanChecker.php) — budget-capped paid fallback

## Stack

Laravel 13, PHP 8.3+. Code is taken verbatim from the production app and
lightly sanitised (no keys, no Setting model lookups, no internal
analytics writes) — the control flow and trade-offs are unchanged.
