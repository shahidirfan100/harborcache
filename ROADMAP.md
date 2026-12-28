# HarborCache roadmap

## WordPress.org priorities for 12 December 2026

GitHub readme stable tag **1.9.2**. [Directory snapshot](https://wordpress.org/plugins/harborcache-object-cache-with-redis/) **1.9.2**, fewer than 10 active installations.

Give Redis operators evidence about which site and cache scope an action affects. A client list alone offers little reason to switch.

### Alternatives a user might consider

| Directory listing | Documented workflow | Active installs |
| --- | --- | --- |
| [Listing](https://wordpress.org/plugins/redis-cache/) | Redis Object Cache supports several Redis clients, replication and diagnostics. | 500,000+ |
| [Listing](https://wordpress.org/plugins/w3-total-cache/) | W3 Total Cache covers multiple cache layers, including object caching. | 800,000+ |

These are published descriptions and rounded install bands observed on the review date. They do not measure search position or comparative performance.

### Next two decisions

1. **First release check** — Replace the initial submission task with a directory ZIP install and upgrade check. Run a two-site flush and reconnect drill. Require the unrelated site to keep its test keys.
2. **Next milestone** — On the same runner, compare CPU, cold writes and bulk reads with a pinned reference. Preserve the existing 2% CPU and 1.1× bulk limits. Require a restart test before documenting Relay recovery.

### Listing experiment

- **Proposed short description** — Manage a Redis object cache with scoped invalidation, local diagnostics and connection checks for WordPress.
- **First screenshot** — Show a two-site setup with the selected scope, connection state and before/after cache checks. Hide endpoints and secrets.
- **FAQ to answer** — What does a site flush affect on a shared Redis server?

Record the first 20 WordPress.org results for “Redis object cache multisite diagnostics” in the same locale each week for eight weeks. Record absence as outside the first 20. Keep the slug fixed. Compare four weeks before and after the description change, log release dates and track the public install band. Treat 10+ active installs as a planning target, not a prediction. If visibility improves without a band change, observe five first-time users attempting the pictured task before adding features.

## Previous plan and supporting evidence

Historical baseline: 1.9.1 (architecture foundation plus security hardening). Source of truth for behavior: `docs/FEATURES.md`; design rules: `design.md`; audit record: `docs/DESIGN-REVIEW-1.6.1.md`; performance protocol: `docs/PERFORMANCE-PLAN.md`.

## Principles

1. Fix safety and correctness before adding surface area.
2. Every performance claim comes from our own harness, not a vendor claim or one runner sample.
3. Key-format work is a migration with a measured premise, a rollback and a mixed-version test.
4. The WordPress.org package excludes development docs, tests, media and third-party product references.
5. One release, one reason.

## 1.6.x — close the current line

1.6.1 shipped the REST hardening; 1.6.2 shipped the safety follow-up. 1.6.3 shipped the audit fixes:

- Cache values are signed with an HMAC; unsigned object payloads are rejected.
- REST flushes reserve their slot atomically in Redis, so parallel requests cannot exceed the budget.
- Arbitration guard: another manager's constants or drop-in stop HarborCache before it registers admin UI, REST routes or drop-in writes, in either activation order.
- The REST network check covers admin-post `flush-global` and cross-site `flush-site`.
- HTTP application-password and multisite REST scope tests run in CI.
- A per-user destructive-route limiter lives outside the rotated namespace: 1/minute, 10/hour, `429` with `Retry-After`.
- A startup warning appears when a remote Redis endpoint is unencrypted or has no password.

## 1.7.0 — operator visibility (shipped)

- One `Status::health_facts()` provider; Site Health, REST `/health` and the dashboard use the same facts.
- Four Site Health tests (connection, Redis server, drop-in, cron) and a REST payload contract check.
- A tested REST error-code table and one response example per route.
- Admin-only console load; the measured bootstrap comparison remains open.
- `docs/SECURITY.md`; the shared slow-log 403 test remains in the acceptance suite.

## 1.8.0 / 1.8.1 — prove the hot path (shipped)

- 10,000-key sampling with median/p95/max bytes, Redis key count and estimated key share of `used_memory`.
- Cross-process Relay invalidation gate.
- Raw-key fast path, shared layout predicate, request-local verified and decoded payload caches.
- 1.8.1 medians move with the runner. In the 1.9.0 paired lane (30 blocks, full plugin, PhpRedis) 1.8.1 measured 111.6 ms PHP CPU, 1.571 ms forced-read p95, 1.596 ms write p95 and 0.561 ms bulk-100 p95. Treat the paired run, not an archived absolute, as the reference.
- Median key 199 bytes; estimated key share about 10.4%.
- 1.8.0 recorded its own medians; the 1.8.1 validation records the current harness.

## Performance and maturity gate

Our own harness is the only performance source. Keep competitor comparisons in the development roadmap and out of distributed product documentation.

Targets for the next releases:

| Measure | Target |
| --- | --- |
| WooCommerce p50/p95 TTFB | Within 2% of the fastest HarborCache reference build on the same harness |
| PHP CPU | Within 2% of the fastest HarborCache reference; no cold/write regression |
| Bulk-100 | At most 1.1x the current HarborCache median |
| Memory | Key format decided by our 10,000-key sample and value-size measurements |
| Relay | Cross-process invalidation and node restart proven |
| Test breadth | 500+ assertions; race, mixed-version, WooCommerce and failover tests |
| Distribution | WordPress.org listing, host guide and support policy |

## 1.9.0 / 1.9.1 — architecture foundation and hardening (shipped)

- Shipped: `Key_Builder`; `HarborCache_Advanced_Cache` delegates layout, prefixes, cached ids and resets.
- Shipped: `build_keys()` seam; advanced cache uses `Key_Builder::build_many()`.
- Shipped: key-builder regression tests.
- Remaining: `Bulk_Reader`, `Value_Envelope` and the bulk performance target move to 1.9.1.

- Done: the CI baseline lane is the previous release ZIP (1.8.1 here), installed from the pinned artifact and rotated in the same blocks as the branch. `tools/compare-benchmarks.py` paired changes fail the job above +3% on the runtime-hit loop or +2% on bulk-100 p50, +5% on cold/write p95, or +10% on whole-process CPU. Bands follow four identical-code runs: CPU moved 7.4 points, the loop timings under 1.5. Cross-run ratios are no longer used for any decision.
- Bulk is already at 0.97x the 1.8.1 median in the paired lane; the 1.9.0 target (1.1x) is met. Remaining: the memorised-hit loop is +1.6% (+4.5 ns per hit) from reading the builder state from another object. Move the id memo and layout snapshot back onto the cache in `Bulk_Reader` if that closes it, and re-measure with the paired gate.
- Batch prefetch and priming so repeated reads use fewer Redis round trips; prove it with command counts.
- Decide key format v2 from our own key/value memory sample. If it does not save at least 50 bytes per key or 20% of key memory, keep the 199-byte keys and spend the work on CPU.
- Certify Relay cross-process invalidation and node restart, or state the unsupported combinations.
- Add race tests for concurrent options, counters, WooCommerce stock/orders and invalidation.
- Grow the suite to 500+ assertions.

Acceptance: bulk-100 within 1.1x the current HarborCache median; CPU/cold/write no regression beyond 2%; memory decision recorded; Relay gate passes; no stale reads in race tests.

## 2.0.0 — polish and launch

- Publish the same-harness comparison against the pinned HarborCache reference and the previous release.
- Meet the performance table above or mark the missing target unsupported.
- Add cluster/Sentinel failover tests and a multi-server, mixed-version deployment runbook.
- Publish the benchmark artifacts (the thresholds and paired gate landed in 1.9.0).
- Verify the existing WordPress.org download, publish the host integration guide and support policy, and provide an importer for existing Redis cache installations.

Acceptance: same-harness results published; targets met or explicitly unsupported; clean WordPress.org review; install-from-directory smoke test; no regression beyond 1% on the harness.

## 2.1.0 — dashboard and onboarding

Implement `design.md` as a CSS-first refresh. Keep the existing markup and JavaScript except for semantic wrappers.

- Six-state status component covering the dashboard widget.
- Shared token layer for `#harborcache` and `#harborcache_status`.
- Destructive button treatment, pending/disabled/invalid states, table scroll focus, chart no-JS fallback.
- First-run checklist: connection, drop-in, namespace, codec and Relay.
- Screenshots at 1440, 1100, 1024, 782, 600 and 375 for all tabs and the widget.
- Keyboard, 200% zoom, reduced-motion and no-JS checks.

## Backlog and known limits

| Item | Severity | Plan |
| --- | --- | --- |
| Bulk-100 CPU | High, measured | 1.9 `get_multiple` profile |
| Cold/write CPU | Medium, measured | 1.8.1 within 6% of the pinned reference; 1.9 target 2% |
| Key length/memory | Medium, measured | 199 bytes, ~10% share; decide from our own sample |
| Relay cross-process/failover | High for Relay users | Gate shipped; node-restart certification in 1.9/2.0 |
| WordPress.org distribution | High | 2.0 launch and host guide |
| Unit-test breadth | High | 1.9, 500+ assertions |
| Race-condition coverage | High | 1.9 concurrent tests |
| Legacy `keys` strategy | Medium | Document and deprecate |
| Logged-in console cost | Medium | Admin-only load shipped; measurement open |

## Browser release gate (December 2026)

The Linux acceptance workflow calls the real WordPress/Redis browser capture on PHP 7.4 with WordPress 6.6 and PHP 8.3 with WordPress 7.2. The browser run must fail on Chromium DevTools failed requests or HTTP 4xx/5xx, console and uncaught JavaScript errors, broken responsive layout, or PHP runtime diagnostics. The five administration views and widget are checked at desktop/tablet/mobile sizes; connection and self-test actions, anonymous asset isolation and subscriber denial are exercised. Screenshots, Playwright traces and timing reports provide review evidence. The existing paired Redis/PHP performance gate and lifecycle/security checks remain mandatory. Passing this test is not production-load certification.

## Release gates

Every release: 13 offline suites, PHP lint, 14-job matrix, Plugin Check on the exact ZIP, source/ZIP parity, updated validation record, and a clean readme with no third-party product comparison. WordPress.org submission follows those gates. Performance claims follow `docs/PERFORMANCE-PLAN.md`.
