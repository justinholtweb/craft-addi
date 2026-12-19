# Addi — Craft CMS 6 Plugin

## Project Overview

Addi is ad management for Craft CMS, built as Craft's answer to Advanced Ads (WordPress). This is
the **Craft 6 line** (branch `6.0.0`, version 6.0.0-beta.1). The Craft 5 line lives on `main`.
It covers:

- ads (image, rich content, code, AdSense, Google Ad Manager),
- groups that rotate them,
- placements that put them on the page with no template edit (incl. sticky, popup, layer, peel),
- scheduling, booked campaigns, timed refresh,
- impression and click tracking, reports, emailed advertiser reports,
- geo targeting from a MaxMind database, AMP markup,
- ads.txt,
- consent gating.

What it does that no Craft ad plugin did before is **stay correct behind a full-page cache**.

Distributed as `justinholtweb/craft-addi`. Lite ($59) + Pro ($99). `docs/plan.md` has the research,
the positioning and the reasoning behind the Lite/Pro line. Every README/doc must say this line is
for Craft 6, that Craft 6 is in beta, and to use caution in production.

## Tech Stack

- **PHP 8.5**, **Craft CMS 6** (Laravel 13), Twig and Blade
- Pest 5 (Testbench + `PluginTestCase`), Pint, Larastan level 5
- No build step. The front-end runtime is a hand-written ES5 script with no dependencies
  (`resources/runtime/addi.js`) plus a small stylesheet, published to
  `public/vendor/justinholtweb/craft-addi/runtime/`.
- Runtime dependencies: `maxmind-db/reader`, `symfony/html-sanitizer` (also Craft's own).
- No Yii, no `craftcms/yii2-adapter` (`bin/port-check craft-addi` enforces it).
- Toss (the consent manager) is detected through `Plugins::isPluginEnabled('toss')` and its class
  is only ever named by string.

## Layout

Namespace `JustinHoltWeb\Addi`, handle `addi`.

| Path | |
|---|---|
| `src/Plugin.php` | Registration: services as singletons, permissions, nav, `settingsUi()`, scheduler, project-config handlers, Twig/Blade |
| `src/Elements/Ad.php`, `Elements/Queries/AdQuery.php`, `Elements/Validation/AdRules.php` | The ad element |
| `src/Models/` | `Settings` (PluginSettings), `Group`, `Placement`, `Targeting` (ConfigModel), `Context`, `Advertiser`, `Edition` |
| `src/Services/` | Business logic (table below) |
| `src/Http/Controllers/` | Public endpoints (signal, serve, link, report, ads.txt) |
| `src/Http/Controllers/Cp/` | CP screens on the Ui toolkit (`CpScreenResponse`), `Forms` helper |
| `src/Http/Middleware/InjectAds.php` | Response splicing, **prepended** to the `craft.web` group |
| `src/Console/Commands/` | `addi:stats:recount`, `addi:stats:prune`, `addi:reports:send`, `addi:geo:update`, `addi:geo:lookup` |
| `src/Twig/`, `src/View/BladeDirectives.php` | `AddiVariable` (one API for both engines), `|addiContent`, Blade directives |
| `src/Mail/ReportMail.php` | Advertiser report mailable |
| `routes/actions.php`, `routes/cp.php`, `routes/web.php` | Public action routes (lazy session), CP routes, `/ads.txt` |
| `database/migrations/Install.php` | The final Addi 5 schema; each table created only if missing |
| `database/migrations/2026_12_19_000000_upgrade_to_craft_6.php` | Renames the Addi 5 element class |
| `resources/runtime/` | `addi.js`, `addi.css` (unchanged from 5.x) |
| `resources/site/report.twig` | Advertiser report page (site template root `addi`, overridable by `templates/addi/report.twig`) |
| `resources/templates/` | CP report partials, email templates |
| `resources/css/addi-cp.css` | Report screen styles (loaded on every CP page; all rules `.addi-*`) |
| `lang/en/addi.php` | Translations |

### The load-bearing decisions (details in docs/plan.md)

**1. Where a decision is made decides whether it survives a page cache.**
- Page rules (site, URI, section, query string) are decided at render in `Services\Matcher`.
- Visitor rules (device, referrer, language, day/time, frequency cap), consent, ad-blocker status,
  rotation and the impression itself are decided in the browser by `addi.js`.

A slot therefore carries every eligible candidate, inert, in `<template data-addi-c>`. Server
delivery (Pro) swaps the candidates for one signed slot token that `ServeController` answers per
visitor. It is the only place account rules and booked caps are exact.

**2. Counting is a second, signed request into daily buckets.**
- `Services\Tokens` signs `kind|adId|siteId|placementUid`: hex HMAC-SHA256 then the payload, URL-safe
  base64 — Craft 5's `hashData()` format, so 5.x tokens in cached pages still verify. Keyed by
  `APP_KEY`; `CRAFT_SECURITY_KEY`, when set, is also accepted for verification. Parameter
  `addiToken`. Tokens don't expire, because they live in cached HTML.
- The kind is signed, so an impression token can never be a click.
- `addi_stats` is unique on (ad, site, placement, date) and upserted with an SQL increment.
  `addi_ads.totalImpressions/totalClicks` are a cache of the buckets that caps read. `exhausted` is
  set in SQL in the same breath, so concurrent hits can't both read "one left".
- No row per hit. No IPs. No cookies.

**3. Clicks are a signed redirect to the ad's stored URL** (`LinkController`). The destination
never comes from the request, and the stored URL is re-checked with `Ad::isSafeUrl()`. Anything
unverifiable goes to the home page.

**4. Script is an administrator's privilege, enforced in `Ad::afterValidate()`** (trust by diff,
`Ad::codeErrors()`). Creating a code ad, or changing its code *or its link*, needs
`addi:manageCodeAds`. A signed-in user is held to their permission wherever the save comes from.
Console runs with nobody signed in are trusted. Single-attribute rules are in `AdRules`.
Rich content is purified in `Ad::prepareForValidation()`, so every save path is covered.

**5. Automatic placements splice into finished HTML** (`Services\Injector`, run by the `InjectAds`
middleware). The family injector convention applies: skip console, CP, action, Ajax/Inertia and
preview requests, non-2xx responses, streamed/binary responses, anything that isn't `text/html`,
CSPs with `sandbox`, and AMP documents. Restamp `content-length`. The runtime tags carry the page's
CSP nonce, read from the response header. `HtmlSplicer` is string surgery, not DOM.

**6. Consent lives in the browser, per ad.** Ads whose category isn't granted are skipped, so the
rotation falls through to house ads. Unknown is not "no": a slot waits 2.5 seconds for an answer.

**7. Project config vs database.**
- Project config: groups (`addi.groups.<uid>`), placements (`addi.placements.<uid>`) and settings
  (`plugins.addi.settings`) — the same keys as 5.x.
- Database: ads (elements), `addi_group_ads` keyed on `groupUid` (swept by GC and by
  `deleteGroup()` directly), stats, advertisers, `addi_packages` (kept for 5.x data).

**8. No session for anonymous visitors.** Public routes are wrapped in `Route::withLazySession()`,
and `Visitors` only asks for the signed-in user when the request carries the session or remember
cookie. A response from Addi never carries `Set-Cookie`.

**9. Services are container singletons** registered in `Plugin::register()`, resolved with
`app(X::class)` or injected. They hold per-request memos.

**10. Commerce.** `Services\Shop` is a stub: `isActive()` is false until a release builds against
Commerce for Craft 6. `startOnApproval()` still works from `addi_packages.durationDays`.

### Services

| Service | Job |
|---|---|
| `Ads` | Handles, membership, purification, the code permission |
| `Groups` / `Placements` | Project-config CRUD; `remember()` for tests |
| `Matcher` | Page and account eligibility, and the fail-closed downgrade rule |
| `Rotation` | Server-side weighted shuffle |
| `Renderer` | The single source of front-end HTML |
| `Injector` | Response splicing |
| `Tokens` | Signing tokens |
| `Visitors` | Bots, the cookie-first signed-in test, dedupe, rate limit (`Cache::lock`) |
| `Stats` | The ledger and reports |
| `Consent` | The consent source and the Toss bridge |
| `AdsTxt` | ads.txt |
| `Advertisers` / `Reports` | Advertisers and emailed reports (Pro) |
| `Geo` | MaxMind lookups and downloads (Pro) |
| `Amp` | AMP markup (Pro) |
| `Shop` | Commerce stub |

### Editions

`Models\Edition` is the whole boundary, in one place, as pure static methods. On a downgrade:

- Fails closed: Pro targeting and network ad types pause, and sticky/overlay placements stop.
- Degrades harmlessly: slider, grid and split groups become random, server delivery becomes client
  delivery, and reports cover 30 days.
- Keeps going: caps are still enforced.

## Traps found while building this (5.x, still true)

- **`{url}` in a sanitised href.** The sanitiser drops a brace-delimited URL, so `Ads::purify()`
  swaps it for `https://addi.invalid/click` first and back afterwards.
- **A code ad's link is code.** URLs must pass `Ad::isSafeUrl()` on save and again at render; the
  substitution into code is HTML-encoded; a link change on a code ad counts as a code change.
- **Batching beacons means charging the rate limit per token**, plus a per-ad/placement dedupe
  (`impressionDedupeSeconds`) so replays can't run down a booked cap.
- **Report ranges must clamp both ends.** `Stats::range()` clamps `to` to today and the span to
  366 days for every caller.

## Craft 6 traps found while porting

- **Plugin middleware pushed onto `craft.web` runs inside `HandleTemplateRequest`**, which calls
  `$next` first and renders template-routed pages on the way out — so inner middleware sees the
  fallback's empty 404. Prepend (`prependMiddlewareToGroup`) anything that post-processes pages.
- **Plugin site action and web routes run the full `web` group** (`StartSession`). Without
  `Route::withLazySession()` every beacon would set a session cookie and make pages uncacheable.
- **No `hashData()`/`validateData()`.** HMAC by hand (`hash_hmac` + `hash_equals`) to keep the
  Craft 5 token format.
- **No HTML Purifier.** Symfony's `HtmlSanitizer`: `defaultAction(Block)` to unwrap unknown tags,
  `dropElement()` for script/style/iframe/form/etc. (or their contents survive as text), and
  `withMaxInputLength(-1)` — the default silently truncates input at 20,000 bytes.
- **A plugin's `Settings::validationData()` is both what the settings screen shows and what project
  config stores.** List settings shown in textareas are serialised one per line there and parsed
  back in `setAttributes()`.
- **Ui form errors:** throw `ValidationException::withMessages()` so Inertia shows them inline.
  Nested control paths (`['targeting', 'pages']`) post nested arrays and take dotted error keys.
- **Composer's advisory block** on `webonyx/graphql-php` 15.33.1 stops a fresh `composer install`
  in the plugin. The dev `vendor/` was built from craft-legs' `composer.lock` plus
  `composer update maxmind-db/reader symfony/html-sanitizer`. No advisory ignores were added.
- **macOS is case-insensitive.** Writing `src/Models/…` into an existing `src/models/` keeps the
  lowercase directory (and breaks PSR-4 on Linux). Move the old tree out first.

## Testing

PHP runs in the Craft 6 harness container (plugin mounted at `/var/www/ports/craft-addi`):

```sh
docker exec -w /var/www/ports/craft-addi ddev-plugin-testing-craft6-web vendor/bin/pest
docker exec -w /var/www/ports/craft-addi ddev-plugin-testing-craft6-web vendor/bin/pint --test
docker exec -w /var/www/ports/craft-addi ddev-plugin-testing-craft6-web php -d memory_limit=2G vendor/bin/phpstan analyse
~/Sites/plugin-testing-craft6/bin/port-check craft-addi
```

- `tests/Unit`: plain PHP, no Craft app. `tests/Feature`: a real Craft 6 install on in-memory SQLite
  (`PluginTestCase`), Pro edition, groups and placements put in the services' memos with
  `remember()` so no test writes project config.
- Live fixtures in the shared harness: `tests/Harness/fixtures.php` (`$addiFixtures = 'up'|'down'`,
  run through `php artisan tinker --execute … < /dev/null`, under `bin/harness-lock` because it
  writes project config). Everything is prefixed `addi-test`/`addiTest`.
- Harness pages: `~/Sites/plugin-testing-craft6/resources/views/addi/` (`index`, `twig`, `blade`,
  `amp`, `overlay`).

## Coding conventions

- `t('…', category: 'addi')` for user-facing strings; add new ones to `lang/en/addi.php`.
- Business logic in services; controllers stay thin.
- Never mark settings `required`; blank-able text settings are nullable.
- No inline `style=` in CP templates.
- Nothing per-visitor is ever rendered into a page, and nothing in the front end needs
  `unsafe-inline`.
