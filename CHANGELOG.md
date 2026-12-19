# Release Notes for Addi

## 6.0.0-beta.2 - 2026-12-19

### Changed

- The developer in `composer.json` is now Justinholt.com Incorporated, matching the Plugin Store organization.

## 6.0.0-beta.1 - 2026-12-19

> {warning} Addi 6 is for **Craft CMS 6**, which is in beta. Use caution before running it in
> production, and test the upgrade on a copy of your site first. Read the
> [upgrade guide](https://github.com/justinholtweb/craft-addi/blob/6.0.0/UPGRADING.md) before
> upgrading from Addi 5.

### Added

- Craft CMS 6 support, as a native Laravel plugin with no Yii 2 adapter. Requires Craft
  6.0.0-beta.1+ and PHP 8.5+.
- Blade support for the whole template API: the `$addi` global, `$craft->addi()`, and the
  `@addiPlacement`, `@addiGroup`, `@addiAd`, `@addiContent`, `@addiAmpPlacement`, `@addiAmpHead`
  and `@addiRuntime` directives. Twig gets an `addi` global alongside `craft.addi`.
- Advertiser report emails are sent by Laravel's scheduler, daily at 06:00.
- Settings for the control-panel sidebar label and icon.
- An upgrade migration that renames Addi 5's ad element class.

### Changed

- Namespace `justinholtweb\addi` is now `JustinHoltWeb\Addi`.
- Console commands are Artisan commands: `addi:stats:recount`, `addi:stats:prune`,
  `addi:reports:send`, `addi:geo:update` and `addi:geo:lookup`. The Addi 5 names
  (`addi/stats/recount` …) still resolve through `php craft`.
- Rich-content ads are cleaned by Symfony's HTML sanitizer (Craft 6 has no HTML Purifier), with the
  same allowlist.
- Tokens are signed with `APP_KEY` in the same format as Addi 5; tokens signed with
  `CRAFT_SECURITY_KEY` are still accepted, so cached pages keep counting.
- The control panel is rebuilt on Craft 6's control-panel UI; the ads index is Craft's element index.
- The list settings (“Never inject on”, “Robot user agents”) are stored one per line in project
  config. The config file moves to `config/craft/addi.php`.
- Endpoints, project-config keys, tables, permissions, the `addiToken` parameter and the front-end
  runtime are unchanged.

### Not yet in 6.0

- Selling ad packages through Craft Commerce. There is no Commerce for Craft 6 yet. Packages and
  bought ads from Addi 5 are kept, bought ads keep serving, and selling returns in a 6.x release
  once Commerce for Craft 6 is available.

## 5.0.0 - 2026-12-19

### Added

- Ads as Craft elements: image, rich content (purified), code (behind its own permission), AdSense and Google Ad Manager (Pro). Each has a link through a tracked redirect, a consent category, a schedule and a default weight.
- Groups in project config: weighted random and ordered rotation. Slider, grid and split test with a significance read-out (Pro).
- Placements in project config:
  - manual (`craft.addi.placement()`), before content, after content, after paragraph N, head code and body-end code;
  - sticky (Pro);
  - page targeting and a fallback for ad-blocked visitors (Pro).
- `|addiContent` applies the content placements to one piece of content.
- Cache-safe client delivery: every eligible ad travels inert in the page and the visitor's browser chooses. Rotation and counting stay right behind Blitz, Varnish or a CDN.
- Server delivery (Pro) through an uncached, signed endpoint, for exact booked caps and signed-in, user-group and country targeting.
- Targeting:
  - page rules: site, section, URI include and exclude, homepage, query string (Pro);
  - devices;
  - referrer, language, day and time, and frequency caps (Pro).
- Impression tracking (IAB viewable by default) and click tracking. Both are signed, use daily buckets, ignore robots and admins, are rate limited and deduped, and set no cookies.
- Booked campaigns with impression and click caps, and advertisers with a private report link that can be rotated (Pro).
- Reports: last 30 days per ad on Lite. Any range, per placement, split tests and CSV export on Pro.
- `/ads.txt` from settings, with the AdSense line added automatically and a line checker.
- Consent gating per ad. The source can be Toss, IAB TCF v2, a banner cookie, your own script or none. Visitors without consent see house ads instead of an empty slot.
- CSP-friendly front end: an external runtime carrying the page's nonce, JSON configuration, and no inline styles.
- Lazy loading and ad-blocker detection (Pro).
- Popup, slide-in layer and page-peel placements (Pro). Popups and layers open on load, after a delay, at a scroll depth or on exit intent. Nothing is chosen or counted until one opens, and each visitor sees one at most once per *N* hours (kept in their browser).
- Timed refresh (Pro): a placement can show a new ad every 30 to 3,600 seconds while it is at least half in view and the tab is showing, with an optional limit per page view. Ad Manager refreshes through GPT. AdSense is never refreshed.
- Country and region from a MaxMind database (Pro), when the CDN header is missing. New region rule (ISO 3166-2, `US-CA`). `addi/geo/update` downloads the database and `addi/geo/lookup` checks it. Addresses are looked up in memory and never stored.
- Emailed advertiser reports (Pro), weekly or monthly, through `addi/reports/send`. Each period is sent once. An advertiser's page can also email the last 30 days on demand.
- AMP (Pro): `craft.addi.ampPlacement()`, `craft.addi.ampGroup()` and `craft.addi.ampHead()` print `amp-img` and `amp-ad` markup, drawn at render and counted by `amp-analytics`. Automatic placements leave AMP pages alone.
- Ad packages sold through Craft Commerce (Pro). A completed order books a disabled image ad for the buyer, emails them a private upload link, and waits for an admin to approve the image unless the package starts without review.
- `addi/stats/recount` and `addi/stats/prune` console commands.
