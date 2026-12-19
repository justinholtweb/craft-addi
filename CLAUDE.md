# Addi — Craft CMS 5 Plugin

## Project Overview

Addi is ad management for Craft CMS 5, built as Craft's answer to Advanced Ads (WordPress). It
covers:

- ads (image, rich content, code, AdSense, Google Ad Manager),
- groups that rotate them,
- placements that put them on the page with no template edit, including popups, slide-in layers
  and page peels (Pro),
- timed refresh of in-view slots (Pro),
- scheduling and booked campaigns,
- impression and click tracking,
- country and region targeting, from a CDN header or a MaxMind database (Pro),
- advertisers with report links and emailed reports (Pro),
- ad packages sold through Craft Commerce (Pro),
- AMP markup (Pro),
- ads.txt,
- consent gating.

What it does that no Craft ad plugin did before is **stay correct behind a full-page cache**.

Distributed as `justinholtweb/craft-addi`. Lite ($59) + Pro ($99). A Craft 6 line
(`6.0.0-beta.1`) lives on the `6.0.0` branch, without Commerce packages until Commerce supports
Craft 6. `docs/plan.md` has the research, the
positioning and the reasoning behind the Lite/Pro line.

## Tech Stack

- **PHP 8.2+**, **Craft CMS 5.3+**, Yii2, Twig
- No build step. The front-end runtime is a hand-written ES5 script with no dependencies
  (`src/web/assets/runtime/dist/addi.js`), plus a small stylesheet.
- One library dependency: `maxmind-db/reader` (geo database). No plugin dependencies. Toss (the
  consent manager) is detected through `isPluginEnabled('toss')` and never named before that
  check.
- Craft Commerce is optional (`require-dev` and `suggest`). `Plugin::commerceInstalled()` gates
  every Commerce class; the purchasable registration names Commerce's event by string, and
  `commerce\AdPackage` only loads when Commerce is there.

## Architecture

Namespace `justinholtweb\addi`, handle `addi`.

### The load-bearing decisions (details in docs/plan.md)

**1. Where a decision is made decides whether it survives a page cache.**
- Page rules (site, URI, section, query string) are decided at render in `services\Matcher`.
- Visitor rules (device, referrer, language, day/time, frequency cap), consent, ad-blocker status,
  rotation and the impression itself are decided in the browser by `addi.js`.

A slot therefore carries every eligible candidate, inert, in `<template data-addi-c>`. Server
delivery (Pro) swaps the candidates for one signed slot token that `ServeController` answers per
visitor. It is the only place account rules and booked caps are exact.

**2. Counting is a second, signed request into daily buckets.** The pattern is Odometer's.
- `services\Tokens` signs `kind|adId|siteId|placementUid` with `hashData()`, in the
  `addiToken` parameter (Craft reserves `token` and `p`). Tokens don't expire, because they live in
  cached HTML.
- The kind is signed, so an impression token can never be a click.
- `addi_stats` is unique on (ad, site, placement, date) and upserted with `Expression`
  increments. `addi_ads.totalImpressions/totalClicks` are a cache of the buckets that caps read.
  `exhausted` is set in SQL in the same breath, so concurrent hits can't both read "one left".
- No row per hit. No IPs. No cookies.

**3. Clicks are a signed redirect to the ad's stored URL** (`LinkController`). The destination
never comes from the request. Anything unverifiable goes to the home page.

**4. Script is an administrator's privilege, enforced in `Ad::validateCode()`** (trust by diff).
Creating a code ad, or changing its code *or its link* (`{url}` is written into the code), needs
`addi:manageCodeAds`. A signed-in identity is held to its permission wherever the save comes from,
including a console script with an identity set. Console saves with no identity are trusted.
Rich content is purified in `beforeValidate()`, so every save path is covered.

**5. Automatic placements splice into finished HTML** (`services\Injector`, on
`Response::EVENT_AFTER_PREPARE`). The family injector convention applies: skip console, CP,
action, Ajax and preview requests, non-2xx responses, anything without a `text/html` content type,
and CSPs with `sandbox`. Restamp `content-length`. The runtime tags carry the page's CSP nonce,
read from the response header. `HtmlSplicer` is string surgery, not DOM, so the page's markup is
untouched.

**6. Consent lives in the browser, per ad.** Ads whose category isn't granted are skipped, so the
rotation falls through to house ads. Unknown is not "no": a slot waits 2.5 seconds for an answer.

**7. Project config vs database.**
- Project config: groups (`addi.groups.<uid>`), placements (`addi.placements.<uid>`) and settings.
- Database: ads (elements), `addi_group_ads` keyed on `groupUid` (swept by GC and by
  `deleteGroup()` directly), stats and advertisers.

### Services

| Service | Job |
|---|---|
| `ads` | Handles, membership, purification, the code permission |
| `groups` / `placements` | Project-config CRUD |
| `matcher` | Page and account eligibility, and the fail-closed downgrade rule |
| `rotation` | Server-side weighted shuffle |
| `renderer` | The single source of front-end HTML |
| `injector` | Response splicing |
| `tokens` | Signing tokens |
| `visitors` | Bots, the session-cookie-first signed-in test, dedupe, rate limit |
| `stats` | The ledger and reports |
| `consent` | The consent source and the Toss bridge |
| `adsTxt` | ads.txt |
| `advertisers` | Advertisers (Pro) |
| `geo` | MaxMind lookup (in memory only, private ranges skipped) and `addi/geo/update` (Pro) |
| `amp` | AMP markup: drawn at render, visitor-rule ads excluded, `amp-analytics` counting (Pro) |
| `reports` | Advertiser report emails, idempotent per period via `lastReportedThrough` (Pro) |
| `shop` | Commerce fulfilment per line item, buyer creative uploads, approval (Pro) |

### Editions

`models\Edition` is the whole boundary, in one place, as pure static methods. On a downgrade:

- Fails closed: Pro targeting (country and region included) and network ad types pause, and
  sticky, popup, layer and peel placements stop (`Placement::usesPro()`). Failing open would show
  ads where they weren't meant to be. AMP tags print nothing, packages aren't available for
  purchase (`AdPackage::getIsAvailable()`), and report emails aren't sent.
- Degrades harmlessly: slider, grid and split groups become random, server delivery becomes client
  delivery, refresh is dropped from the slot config, and reports cover 30 days.
- Keeps going: caps are still enforced, and ads already sold keep running.

## Traps found while building this

- **HTML Purifier is HTML 4.** `figure`/`figcaption` in `HTML.Allowed` isn't ignored. It raises
  "Element 'figure' is not supported", and that fails *every* rich-content save, including a
  validate() of an unrelated attribute, because purification runs in `beforeValidate()`.
- **`{url}` in a purified href.** Purifier rewrites a brace-delimited URL, so `Ads::purify()`
  swaps it for `https://addi.invalid/click` first and back afterwards.
- **A code ad's link is code.** The first cut substituted the raw URL into code ads unencoded
  whenever click tracking was off. An editor without the code permission could then edit the link
  to `"onmouseover=…` and get script into pages (found in security review). Now:
  - URLs must pass `Ad::isSafeUrl()` (no quotes, `<>`, backslash, backtick or whitespace), on save
    and again at render;
  - the substitution is HTML-encoded;
  - a link change on a code ad counts as a code change.
- **Batching beacons means charging the rate limit per token.** One request carrying 24
  impressions was charged once, which let one client run down a booked cap 24 times faster. A
  per-ad/placement dedupe (`impressionDedupeSeconds`) stops replays.
- **Report ranges must clamp both ends.** Clamping only `from` to the Lite window let a far-future
  `to` (swapped into `from`) walk around it. `Stats::range()` clamps `to` to today and the span to
  366 days for every caller.
- **The harness's project-config lock is usually held by somebody.** `checks.php` therefore puts
  groups and placements into the services' memos by reflection (`remember()`) rather than writing
  config. The HTTP suites persist with a retrying `withConfigLock()`, tear down in a fresh process,
  and sweep stale fixtures by handle prefix first. A crashed run once left two placements with the
  same handle, and the next run's page carried three slots.
- **Craft sends `X-Robots-Tag: none` on action responses**, overriding a controller's own
  `noindex, nofollow`. Both are fine; tests accept either.
- **Other plugins inject before `</body>` after Addi** (Tape, Blaster, PWA…), so "the runtime is
  the last thing before `</body>`" is not a testable property in the harness. "Once, and in the
  body" is.
- **Rate-limit checks are keyed per clock minute and per address.** `security.php` waits for a
  fresh minute before it starts, and runs the flood test last.
- **Commerce's `LineItems::create()` takes the order first:** `create(Order $order, array $params)`
  with `['purchasableId' => …]` in the params, not a purchasable ID as the second argument. Tests
  that build a line item by hand must pass the order.
- **HTML emails need inline styles.** Mail clients drop `<style>` blocks, so
  `src/templates/_emails/` uses `style=""`. `security.php`'s inline-style scan therefore exempts
  `_emails/` (and `_frontend/`). Everything else in `src/templates/` still may not use it.
- **A harness `composer update` can leave a pending migration** (Commerce's, Craft's). Craft then
  answers every front-end and CP request with a 503, and every HTTP check fails at once. Run
  `php craft migrate/all` in the harness before reading anything into the failures.
- **"Approved" is a moment, not a status.** The buyer's upload link first keyed on
  `!enabled`, so an admin disabling a live bought ad to pull it reopened the link, and an
  auto-approve package's upload switched it back on (found in security review). Now
  `addi_ads.approvedAt` is set once, the first time a bought ad is enabled with its image, and
  `Shop::acceptsCreative()` checks only that.
- **The composer security-advisory block applies in the plugin directory.** Update only the
  packages you name (`composer update maxmind-db/reader`), never with `-W`, or the resolver tries
  to move blocked packages and refuses.

See also `[[craft-plugin-gotchas]]` in the shared memory for family-wide traps.

## Testing

No local PHP on this Mac. Everything runs in the plugin-testing container:

```sh
docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-addi/tests/integration/checks.php    # 199
docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-addi/tests/integration/_edition.php pro   # or lite
docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-addi/tests/integration/screens.php   # 47 Pro / 37 Lite
docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-addi/tests/integration/security.php  # 35
docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-addi/tests/integration/pro.php       # 63
docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-addi/tests/integration/_demo.php up  # a browser fixture at /addi-demo; `down` removes it
```

- phpstan (level 5) and ECS: run in `phpstan-runner`, both clean.
- `checks.php` changes settings and the edition in memory only, and never writes project config.
- `pro.php` covers the Pro additions: edition gates, geo record parsing and region rules, overlays
  and refresh, AMP markup and the injector's AMP skip, report periods, and Commerce fulfilment and
  creative uploads. It needs Commerce installed in the harness, and cleans up its fixtures in its
  last section.
- `screens.php` and `security.php` log in as the harness admin. `security.php` also creates its own
  editor with a random password.
- The runtime was checked in a real browser with `_demo.php`. Code-ad scripts run exactly once.
  With consent unknown, the slot waits, then falls back to the house ad without running the
  network ad's script. Impressions are counted on both the "in view" and "on render" triggers.

## Coding conventions

- `Craft::t('addi', '…')` for user-facing strings. `src/translations/en/addi.php` lists them all
  (526 at 5.0.0); add new strings to it when you add them.
- Business logic in services; controllers stay thin.
- Never mark settings `required`. Never nest a `<form>` in a CP template; secondary actions are
  `data-addi-action` buttons posted by `addi-cp.js`.
- No inline `style=` in CP templates (`security.php` scans for it). Emails in `_emails/` are the
  exception, because mail clients need it.
- Nothing per-visitor is ever rendered into a page, and nothing in the front end needs
  `unsafe-inline`.
