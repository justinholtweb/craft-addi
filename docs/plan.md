# Addi — plan

Addi is ad management for Craft CMS 5. It is Craft's answer to Advanced Ads, the WordPress plugin
with 100,000+ installs. It handles ads, groups that rotate them, placements that put them on the
page, scheduling, tracking, ads.txt and consent. It also covers the part every Craft ad plugin so
far has skipped: still working once a full-page cache sits in front of the site.

Package `justinholtweb/craft-addi`, handle `addi`, namespace `justinholtweb\addi`. Lite ($59) and
Pro ($99) editions. The handle was checked against the Plugin Store on 2026-12-01 and is
free. `plugins.craftcms.com/addi` answers with the store's not-found shell, and Packagist has no
`*/craft-addi` package.

## What exists

### Advanced Ads (WordPress)

The reference for feature shape. The free version has:

- **Ad types.** Image, rich content, plain text/code (HTML, CSS, JS, PHP), AdSense, affiliate,
  and shortcodes from other plugins. Google Ad Manager is a paid integration.
- **Groups.** Random rotation with weights, and ordered. Grids are Pro, sliders an add-on.
- **Placements.** Header code, footer code, before content, after content, after paragraph/heading/
  image N, manual (theme function), and a sidebar widget. Pro adds more positions. Sticky, layer,
  popup and background ads are add-ons.
- **Display conditions.** Post type, specific posts, taxonomy, author, archives, 404 and feed.
  Pro adds keyword and URL-parameter targeting.
- **Visitor conditions.** Device and logged-in role. Pro adds geo, referrer, browser language,
  browser width, time of day, frequency capping and ad-blocker status.
- **Scheduling.** A start and an expiry date per ad. Time-of-day is Pro.
- **Tracking.** None in the free version except AdSense revenue. Impression and click tracking,
  public stats for advertisers and email reports are the Tracking add-on.
- **Ad blockers.** Basic in free. Pro adds fallback ads and alternative content.
- **Lazy loading and cache busting.** Pro only. Cache busting is how Advanced Ads gets rotation
  and visitor conditions right behind a page cache: it delivers ads by AJAX, or "passive" with
  client-side selection.
- **ads.txt.** Free, and it adds the AdSense line itself.
- **Consent.** Free: wait for consent before showing ads, TCF 2.2, non-personalised AdSense, and a
  per-ad bypass for house ads.

### Craft today

- **Ad Wizard** (Double Secret Agency, $49, ~190 installs, Craft 3–5). Image ads in groups. A
  random ad from a group through a Twig tag, view and click counts in two dashboard widgets, image
  transforms and custom fields on ads. It has no placements (every ad is a template edit), no code,
  AdSense or GAM ads, no targeting, no consent handling and no ads.txt. It also counts at render
  time, so rotation and view counts both go silently wrong once a page cache is in front.
- Nothing else maintained on the store covers the brief. Sites paste AdSense into templates, or
  install GAM by hand.

### The gap

A site selling or placing its own ads on Craft has no plugin that (a) puts ads into pages without
a template edit for every slot, (b) keeps rotation and counts correct behind Blitz, Varnish or a
CDN, (c) won't let an editor paste a script into the site, and (d) waits for consent. Those four
points are Addi's positioning. They are also the four ways a naive build goes wrong.

## Load-bearing decisions

### 1. Where a decision is made decides whether it survives a page cache

The rule comes from Blaster (bars) and Odometer (view counts):

- **Per-request decisions are made on the server, at render.** The site, the URI, the matched
  section/entry and the homepage are the same for everyone who receives a given cached copy, so
  they are safe to bake in.
- **Per-visitor decisions are never made at render.** Rotation, device, referrer, language, time
  of day, frequency caps, consent, ad-blocker status and the impression itself vary per visitor.
  A cached page rendered for one visitor would otherwise serve that visitor's answer to everyone
  else.

So a placement renders as a slot holding **every eligible candidate** as an inert `<template>`.
Each candidate carries its weight, its visitor conditions, its consent category and a signed
impression token. The runtime (`addi.js`) chooses in the browser, materialises the winner and
reports it.

That is **client delivery**, the default. It is in Lite, because Lite's brief says rotation and
tracking must work, and on a cached site they only work this way. Ad Wizard's render-time choice
picks one winner and caches it for everyone.

**Server delivery** (Pro) is the second mode. The slot carries one signed token naming the
placement and the candidates the page allowed, and the runtime asks
`actions/addi/serve/slot` for the winner. The endpoint is never cached
(`Cache-Control: no-store`). It is the place for decisions that need one central authority:

- impression and click caps on booked campaigns, which are exact here and only as fresh as the
  cached copy in client mode,
- logged-in and user-group targeting,
- country targeting from a CDN header,
- server-side weighted rotation that a visitor can't influence.

This is Advanced Ads Pro's "cache busting (AJAX)" in Craft terms.

### 2. Counting happens in a second, signed request, into daily buckets

Same pattern as Odometer:

- **Impressions** come from the runtime once the ad is materialised. By default that is when the
  ad is half in view (the IAB viewability threshold, setting `impressionTrigger`); a setting
  switches it to "on render". Several impressions on one page go out as one batched request.
- **Tokens** are `Security::hashData()` over `kind|adId|siteId|placementUid`, base64url-encoded,
  in the `addiToken` parameter. Craft reserves `token` and `p`. Tokens don't expire, because they
  live inside cached HTML that may be served for weeks. A token signed for an impression can't be
  used as a click, and the reverse holds too.
- **Storage** is `addi_stats`, unique on `(adId, siteId, placementUid, date)`, upserted with
  `[[impressions]] + 1`. There is no row per hit: no IPs, no user agents, nothing to purge under
  GDPR. Running totals on `addi_ads` (`totalImpressions`, `totalClicks`) are what caps and the index
  read. Day buckets use the site's local date, as in Odometer.
- **What doesn't count:**
  - robots (user-agent heuristic, on by default),
  - admins (session-cookie-first test, so an anonymous visitor never gets a session opened),
  - control panel and preview requests,
  - bursts beyond a per-address rate limit,
  - repeat clicks from the same address and agent inside a dedupe window.

  The dedupe key is a keyed hash held in Craft's cache for the window only.
- **No cookies, ever, by default.** The endpoints never touch the session, and the runtime writes
  nothing. The only client-side storage is opt-in, for Pro frequency caps (localStorage, never sent
  anywhere).

### 3. A click is a signed redirect to a URL the server already has

`actions/addi/link/follow?addiToken=…` verifies the token. It loads the ad, counts the click if
the request should count, and redirects to **the ad's stored URL**. The destination is never in
the request, so there is nothing to make an open redirect out of. Changing a token's bytes fails
the MAC. A deleted or URL-less ad redirects to the site's home page, not to anything the request
names. Responses are `no-store` and `X-Robots-Tag: noindex`. Ad links carry
`rel="sponsored noopener"` by default.

### 4. Script is an administrator's privilege, enforced in the element

Ad types:

- **Image.** An asset, alt text and a link.
- **Rich content.** HTML run through HTML Purifier on save, with no script, no event handlers and
  no iframes. `{url}` in a link becomes the tracked click URL.
- **Code.** Raw HTML/JS, unfiltered. Only users with `addi:manageCodeAds` (nested under "Manage
  ads") may create one, or change one's code. The check is in `Ad::validateCode()`, so every save
  path hits it: CP, element actions, resave, GraphQL, other plugins. It compares against the stored
  value (the "trust by diff" rule from Rabbits). An editor can still retitle, reschedule or regroup
  a code ad an admin wrote, without touching its code. Console saves are trusted.
- **AdSense and Google Ad Manager** (Pro). Structured fields (publisher ID, slot, format; network
  code, unit path, sizes), each validated against its own format. Addi writes the script, not the
  editor, so editors may use these.

### 5. Automatic placements splice into finished HTML, and leave non-pages alone

`Response::EVENT_AFTER_PREPARE`, the family convention (`plugin-response-injection.md`, PWA's
`Injector::isPageResponse()`). The injector does nothing for:

- console, CP, action, Ajax and preview requests,
- non-2xx responses,
- anything whose `Content-Type` isn't `text/html` (a `.json.twig` or `.rss.twig` template is a
  template response too),
- responses whose CSP has a `sandbox` directive (Eye's frame documents),
- excluded URIs.

It restamps `content-length`, because Craft sets it during `prepare()`, before the event.

Placement types:

- `beforeContent`, `afterContent` and `afterParagraph` (N, with a minimum paragraph count) find
  the content container from a simple selector (`main`, `article`, `#id`, `.class`, `tag.class`,
  `[data-attr]`, default `main`). They match its closing tag by depth.
- `headCode` and `bodyEndCode` take code ads for whole-site scripts, such as AdSense Auto Ads or a
  GAM bootstrap.
- `sticky` (Pro) pins a slot to a page edge.
- `manual` renders where a template calls `{{ craft.addi.placement('handle') }}`.

Templates can also pass content through `|addiContent`. That applies the content placements to
that fragment instead of searching the page, and marks them done, so the injector doesn't place
them twice.

**CSP.** The runtime is an external script and stylesheet published from the plugin. They carry
the page's nonce when its CSP declares one: the injector reads it from the response's
`Content-Security-Policy` header. Configuration travels in a `<script type="application/json">`
block, which isn't executed and isn't subject to `script-src`. Addi writes no inline style
attributes. When the runtime materialises a code ad, it re-creates each `<script>` and gives it
the runtime's own nonce, so a nonce-based policy admits the ad as well.

### 6. Consent is gated in the browser, per ad, and house ads fill the gap

Every ad has a consent category: none, or `marketing` (the default for code, AdSense and GAM).
Image and rich-content ads come from the site's own origin and set nothing, so they default to
none. The runtime holds back any candidate whose category isn't granted. It **chooses among the
rest**, so a visitor who hasn't consented sees a house ad instead of a hole.

Consent sources (setting `consentMode`):

- `auto` (default): Toss when Toss is installed and its consent kit is on, otherwise off.
- `toss`: the family contract in `craft-toss/docs/consent-api.md`, via `Toss.onConsent` or the
  `toss:consent` event.
- `tcf`: IAB TCF v2 `__tcfapi`, purpose 1.
- `cookie`: a named cookie containing a value (CookieYes, Cookiebot and the like).
- `manual`: the site calls `Addi.grant('marketing')`.
- `off`.

Following Tape, Addi never names a Toss class unless `isPluginEnabled('toss')` says it may. The
server only decides whether Toss is the source, which is the same for every visitor and so safe
to cache. The visitor's answer is read in the browser. Consent is in Lite: it is a legal
requirement for anyone running AdSense in the EU, and charging for compliance is the wrong line.

### 7. Configuration vs content

- **Project config** holds groups (`addi.groups.<uid>`) and placements
  (`addi.placements.<uid>`), plus the plugin settings (including ads.txt). These are deployment:
  where ads go and how they rotate should be the same on staging and production. Their screens
  are admin-only and need `allowAdminChanges`.
- **Database** holds ads (an element: `addi_ads`), group membership with weights
  (`addi_group_ads`, keyed on `groupUid`, swept when a group goes), stats and advertisers. Ads are
  content: editors create and schedule them daily, and an ad's image is an asset that exists only
  where it was uploaded.

Placements point at a group or an ad. A placement that points at an ad stores the ad's element
UID, and shows nothing (with a CP warning) in an environment where that ad doesn't exist. The
recommended shape is therefore placement → group → ads.

### 8. Ads are elements

So the index, search, the trash, statuses, element-select fields and conditions are Craft's.
Status is computed in SQL from denormalised `startDate`, `endDate` and `exhausted` columns:

- `live`,
- `pending` (before its start),
- `expired` (past its end),
- `exhausted` (Pro caps reached),
- `disabled`.

There are no drafts: Addi renders its own edit screen, as Blaster does. Handles are unique among
non-trashed ads. A trashed ad parks its handle as `handle--trashed-<id>`.

## Lite / Pro

**Lite is a complete ad server for a site placing its own or sold-direct ads.** Nothing in Lite is
capped. A count limit on ads or placements punishes the sites that are succeeding.

| | Lite | Pro |
|---|---|---|
| Ads (image, rich content, code with permission) | ✓ unlimited | ✓ |
| AdSense and Google Ad Manager ad types (structured fields) | — (paste the code into a code ad) | ✓ |
| Groups: weighted random, ordered | ✓ | ✓ |
| Groups: slider, grid, split test (A/B with significance) | — | ✓ |
| Placements: manual, before/after content, after paragraph N, head code, body-end code | ✓ | ✓ |
| Placements: sticky, popup, slide-in layer, page peel | — | ✓ |
| Timed refresh while in view | — | ✓ |
| Page conditions: site, section, URI include/exclude, homepage; device | ✓ | ✓ |
| Visitor conditions: referrer, language, day/time, frequency cap, query parameters | — | ✓ |
| Account conditions: signed in, user groups, country (CDN header) | — | ✓ |
| Country and region from a MaxMind database | — | ✓ |
| Scheduling: start and end dates | ✓ | ✓ |
| Booked campaigns: impression and click caps, advertisers | — | ✓ |
| Emailed advertiser reports, weekly or monthly | — | ✓ |
| Ad packages sold through Craft Commerce | — | ✓ |
| AMP markup | — | ✓ |
| Cache-safe client delivery, rotation and counting | ✓ | ✓ |
| Server delivery (exact caps, account targeting) | — | ✓ |
| Lazy loading | — | ✓ |
| Ad-blocker detection and fallback ads | — | ✓ |
| Impression and click tracking, daily buckets | ✓ | ✓ |
| Reports | last 30 days, per ad | any range, per placement, CSV, advertiser links |
| ads.txt | ✓ | ✓ |
| Consent gating (Toss, TCF, cookie, manual) | ✓ | ✓ |
| Ad label ("Advertisement") | ✓ | ✓ |

**Why the line is here.** Lite covers everything a publisher needs to run their own inventory
correctly: put ads on pages, rotate them, schedule them, count them honestly behind a cache, and
comply with consent law. Pro covers what you need once you **sell** inventory or **optimise**
it:

- caps and advertisers for booked campaigns,
- per-advertiser reporting,
- A/B tests,
- targeting finer than "which page",
- monetising ad-blocked traffic,
- the AdSense/GAM helpers that save a network customer from pasting code.

These are also the Advanced Ads Pro and add-on features, so the split will read as familiar to
anyone arriving from WordPress.

**On a downgrade**, Addi fails closed where failing open would show an ad somewhere it wasn't
meant to be:

- An ad or placement carrying Pro-only conditions **doesn't serve** on Lite, and the CP says why.
  Ignoring the conditions would put a members-only or one-country campaign in front of everyone.
- AdSense/GAM ads don't serve. Sticky, popup, layer and peel placements don't render. AMP tags
  print nothing. Packages can't be bought.
- Slider, grid and split groups fall back to weighted random, which is harmless.
- Server delivery falls back to client delivery. Refresh stops. Report emails stop.
- Caps already set keep being enforced: enforcing a limit costs nothing, and over-delivery is the
  expensive mistake.
- Reports past 30 days are hidden, not deleted.

## Data model

- `addi_ads`. Columns: `id` (FK elements), `handle`, `type`, `url`, `newWindow`, `rel`, `assetId`
  (SET NULL), `altText`, `width`, `height`, `html`, `code`, `settings` JSON (AdSense/GAM),
  `targeting` JSON, `consent`, `weight`, `startDate`, `endDate`, `maxImpressions`, `maxClicks`,
  `exhausted`, `advertiserId` (SET NULL), `totalImpressions`, `totalClicks`, `notes`.
- `addi_group_ads`: `groupUid`, `adId` (CASCADE), `weight`, `sortOrder`, unique
  `(groupUid, adId)`.
- `addi_stats`: `adId` (CASCADE), `siteId` (CASCADE), `placementUid` (`''` for none), `date`,
  `impressions`, `clicks`, unique on the first four.
- `addi_advertisers`: `name`, `email`, `notes`, `reportKey`. Rotating the key revokes a shared
  report link.

## Services

- `ads`: the handle authority, group membership, the live-ad query.
- `groups` / `placements`: project config CRUD and handlers.
- `matcher`: page-level eligibility for ads and placements, and the Pro-condition test.
- `renderer`: ad → markup, slot → markup, runtime tags.
- `rotation`: weighted, ordered and split choice. The server-delivery endpoint uses it, and so
  does `craft.addi.pick()`.
- `tokens`: sign and verify.
- `visitors`: whether a hit counts (bots, ignored users with the session-cookie-first rule,
  dedupe, rate limit).
- `stats`: buckets, totals, caps, reports, CSV, the split-test z-score.
- `consent`: mode resolution and the Toss bridge.
- `injector`: response splicing.
- `advertisers`: Pro.
- `adsTxt`: the file.
- `geo`: MaxMind lookup and download (Pro).
- `amp`: AMP markup (Pro).
- `reports`: advertiser report emails (Pro).
- `shop`: Commerce fulfilment and buyer uploads (Pro).

## Twig

- `craft.addi.placement(handle)`, `craft.addi.group(handle)`, `craft.addi.ad(handle)`: slots.
- `craft.addi.ads()`: an AdQuery.
- `craft.addi.runtime()`: the tags, for sites with auto-injection off.
- `craft.addi.clickUrl(ad)`.
- `craft.addi.ampPlacement(handle)`, `craft.addi.ampGroup(handle)`, `craft.addi.ampHead()`: AMP
  (Pro).
- `|addiContent`.
- The advertiser report page is `addi/report`. A site overrides it by copying it to
  `templates/addi/report.twig`. The buyer upload page is `addi/creative`, overridden the same way
  at `templates/addi/creative.twig`.

## Pro additions shipped in 5.0

These were first planned as out of scope for 5.0. They shipped in Pro, each behind its own gate in
`models\Edition`. Each follows the rules above, and each needed a decision about where it runs.

### Geo database

Country and region from a MaxMind `.mmdb` file (`services\Geo`), read with `maxmind-db/reader`.

- **The CDN header is still asked first.** It costs nothing and needs no file. The database is for
  sites without one, and for regions, which no common CDN header carries.
- **Lazy.** `Context::country()` and `region()` only open the database when a rule asks. A page
  with no country or region rule never touches it.
- **IPs are never stored.** The address is looked up in memory and forgotten: no log line, no
  cache entry keyed on it, no column. Private and reserved ranges are never looked up. This keeps
  decision 2's promise (no personal data) intact.
- **Country and region are account rules**, so they are exact in server delivery and decided per
  cached copy in client delivery, like the CDN header always was.
- `addi/geo/update` downloads with the account's licence key, opens the new file before swapping
  it in, and renames it into place, so a bad download never replaces a good file.

### Emailed advertiser reports

Weekly (Monday to Sunday) or monthly (calendar month), per advertiser, sent by
`addi/reports/send` from cron (`services\Reports`).

- **Idempotent by period.** `lastReportedThrough` records the last day a sent report covered, so
  the command can run hourly and each period still goes once. A failed send isn't recorded and is
  retried next run.
- **Cron, not a queue job.** Reports are due on calendar boundaries, and a console command is the
  one thing every host can schedule.
- The email carries the advertiser's existing signed report link, so rotating the key also kills
  the links in old emails. The on-demand "last 30 days" email doesn't move the schedule.

### AMP

`craft.addi.ampPlacement()`, `ampGroup()` and `ampHead()` (`services\Amp`).

- **The draw happens at render**, which breaks decision 1 on purpose: AMP runs no page JS, so
  there is no runtime to choose in the browser. A cached AMP copy shows one draw to everyone until
  it refreshes. Network units still rotate inside the network.
- **Ads with visitor rules are left out**, because nothing on the page can check them. Showing
  them to everyone would be failing open, so this follows the downgrade rule.
- Rich-content and code ads have no AMP form and are skipped. Image, AdSense and GAM map to
  `amp-img` and `amp-ad`.
- **Consent is AMP's own**: `data-block-on-consent`, waiting for the page's `<amp-consent>`.
- **Counting keeps decision 2**: `amp-analytics` sends the same signed impression token to the
  same endpoint, on the same visibility rule (50% for 1 s).
- The injector skips any document whose `<html>` carries `amp` or `⚡`, because the runtime would
  make it invalid.

### Timed refresh

A placement's `refreshSeconds` (30 to 3600) and `refreshMax`, run by the runtime
(`startRefresh`, `refreshSlot`).

- **Decided in the browser**, because "in view" and "tab visible" are per visitor. A slot only
  refreshes while at least half of it is in view and the tab is showing.
- **Never AdSense.** Google's policies forbid refreshing AdSense units, so a slot showing one stops
  refreshing, and AdSense candidates are dropped from later draws.
- **GAM refreshes through GPT's `refresh()`**, which is how Ad Manager expects it, and counts again.
- **No phantom impressions.** Drawing the same house ad again changes nothing and counts nothing.
- 30 seconds is Google's floor and Addi's. Slider groups have their own timer and overlays are
  one-shot, so neither refreshes.
- On Lite the setting is dropped and the slot shows one draw: harmless, so it degrades rather than
  failing closed.

### Popups, slide-in layers and page peels

Placement types `popup`, `layer` and `peel`, spliced before `</body>` like sticky (runtime
`armOverlay`).

- **Nothing is chosen or counted until it opens.** The slot is rendered `hidden` with its
  candidates inert, and the runtime fills it only when the trigger fires (load, delay, scroll
  depth, exit intent; a peel's corner is its own trigger). Without the runtime it never shows,
  which is the right failure for a popup.
- **The per-visitor cap lives in the browser** (`overlayHours`, one localStorage timestamp per
  placement), for the same reason as the frequency cap: it's per visitor, and cookies are out.
- **Exit intent on touch** is a quick scroll back up after reading more than a screen down, since
  there's no pointer to leave the window.
- Esc, a close button and a backdrop click close it. Focus goes to the popup's close button and
  back afterwards.
- On Lite they **fail closed**: an overlay is the most intrusive thing Addi can show, so it stops
  rather than turning into something else.

### Selling ads through Craft Commerce

`commerce\AdPackage` (a purchasable), `services\Shop`, `PackagesController` (Ads → Packages) and
`CreativeController` (the buyer's upload page).

- **Commerce owns money, Addi owns fulfilment.** Price, tax, discounts and orders are Commerce's.
  `afterOrderComplete` books the ad.
- **Image ads only.** Code is an administrator's privilege (decision 4), and checkout is the last
  place to hand it out. The buyer's link is validated with `Ad::isSafeUrl()` as a line item rule,
  before it reaches the cart.
- **Disabled until approved.** A bought ad is born disabled and `awaitingCreative`. An admin
  enabling it is the approval, unless the package `autoApprove`s. A booking with no start date
  starts at approval, so the buyer's days aren't spent waiting for a review.
- **Idempotent per line item.** `addi_ads.lineItemId` is checked first, so a replayed
  order-complete never books twice.
- **Quantity multiplies the caps, not the days.** Two packages is twice the inventory in the same
  window, which is what a buyer of "more" expects.
- **The upload link is the credential**, like the report link: a `creative`-kind token
  (`Tokens::KIND_CREATIVE`) over the ad ID and the advertiser's report key. Rotating the key kills
  it. It accepts an image for that one ad, only until approval. The file is checked by its bytes,
  stored under Addi's own name, and a replacement deletes only an image Addi stored for that ad.
- Packages are only available for purchase while Pro is active (`AdPackage::getIsAvailable()`).
  No Commerce class is named unless Commerce is installed and enabled.

## Testing

- `tests/integration/checks.php`: tokens, open-redirect refusal, bucket arithmetic, bot and admin
  exclusion, the code-ad permission, purification, matching, splicing, CSP nonce, consent
  defaults, the edition boundary and downgrade.
- `tests/integration/screens.php`: every CP screen and the front-end endpoints over HTTP, on both
  editions, including injection into a real page.
- `tests/integration/pro.php`: the Pro additions: geo parsing and region rules, overlays and
  refresh, AMP markup and injector skipping, report periods, and Commerce fulfilment and uploads.
