---
title: Configuration
slug: configuration
order: 20
summary: Every setting — delivery, the content container, tracking and what does not count, consent, networks, ads.txt, the Pro switches, the geo database, report emails and selling ads.
---

> **Craft 6 (beta).** These docs are for Addi 6, the Craft CMS 6 line. Craft 6 is in beta, so use
> caution before running it in production. Addi 5 is the stable release for Craft 5.

Settings live under **Ads → Settings** (Settings → Plugins → Addi) and are stored in project config, so they deploy with the
rest of your site. Only administrators can change them, and only where `allowAdminChanges` is on.

## Delivery

| Setting | Default | What it does |
|---|---|---|
| Show ads | on | The master switch for everything Addi writes into front-end pages. |
| Automatic placements | on | Adds automatic placements and the runtime script to every page. When it's off, your templates print placements themselves and include `{{ craft.addi.runtime() }}` (Twig) or `@addiRuntime` (Blade) before `</body>`. |
| Delivery | Client | **Client** puts every eligible ad in the page and lets the visitor's browser choose. **Server** (Pro) asks an uncached endpoint for each slot. See [Delivery and tracking](delivery-and-tracking). |
| Content container | `main` | Where before-content, after-content and after-paragraph placements look for the article: a tag, `#id`, `.class`, `tag.class` or `[data-attribute]`. |
| Never inject on | — | URIs where Addi adds nothing, one per line. `*` is a wildcard. |
| Ad label | Advertisement | Text shown above every ad. A placement can override it or hide it. |

## Tracking

| Setting | Default | |
|---|---|---|
| Count impressions / clicks | on | |
| An impression counts | when in view | **When half the ad has been in view for a second** (the IAB viewability standard), or **as soon as it's drawn**. |
| Ignore robots | on | User agents containing any line from **Robot user agents** aren't counted. |
| Signed-in users | Don't count admins | Checked only when the request carries a session or remember-me cookie, so anonymous visitors never have a session started. |
| Repeat clicks ignored for | 30 s | Repeat clicks on the same ad from the same address and browser within this window count once. |
| Repeat impressions ignored for | 10 s | The same ad, in the same slot, reported again by the same visitor within this window counts once. This stops a replayed beacon from running down a booked cap. |
| Hits per address per minute | 120 | Counted per impression. A batched beacon carrying 20 impressions counts as 20 hits. |
| Keep daily figures for | forever | Old day rows are pruned by garbage collection. Lifetime totals are always kept. |

Any setting can also be fixed in `config/craft/addi.php` (Addi 5's `config/addi.php`, moved
alongside Craft 6's other config files):

```php
<?php

return [
    'impressionDedupeSeconds' => 10,
];
```

## Consent

See [Consent](consent).

## Networks

- **AdSense publisher ID**: `ca-pub-…`, or an environment variable such as `$ADSENSE_PUBLISHER_ID`.
  AdSense ads (Pro) and the automatic ads.txt line both use it.
- **Google Ad Manager network code**: used by Ad Manager ads (Pro) whose unit path doesn't start
  with `/`.

## ads.txt

See [ads.txt](ads-txt).

## Pro

| Setting | Default | |
|---|---|---|
| Lazy-load slots | off | A slot is drawn only as it nears the screen, and its impression and any network script wait until then. |
| Start loading this far below the screen | 300 px | |
| Detect ad blockers | off | When an ad blocker is detected, placements that have a fallback show it instead. |
| Country header | `CF-IPCountry` | The request header your CDN puts the visitor's country in. CloudFront uses `CloudFront-Viewer-Country`. |

## Geo database (Pro)

| Setting | Default | |
|---|---|---|
| Geo database | — | Path to a MaxMind `.mmdb` file (GeoLite2 or GeoIP2, City or Country). Aliases and environment variables work. Blank uses `storage/addi/GeoLite2-City.mmdb` when that file exists, which is where `php artisan addi:geo:update` writes. The settings page says which database is loaded and when it was built. |
| MaxMind account ID | — | Used by `php artisan addi:geo:update`. |
| MaxMind licence key | — | Used by `php artisan addi:geo:update`. Use an environment variable. |

The CDN country header is always asked first. Run `php artisan addi:geo:update` weekly (MaxMind
updates GeoLite2 twice a week) and check a lookup with `php artisan addi:geo:lookup <ip>`.

## Advertisers (Pro)

| Setting | Default | |
|---|---|---|
| Report email sender name | — | The name advertiser report emails come from. The address is your system email address. Blank uses the system email settings as they are. |

Reports are sent by Laravel's scheduler, daily at 06:00, to each advertiser whose weekly or
monthly period has ended. The scheduler needs `* * * * * php artisan schedule:run` in cron; without
it, run `php artisan addi:reports:send` from cron yourself.

The Addi 5 settings for selling ad packages (creative volume, folder, upload size, who to notify)
are kept in project config but have no effect in 6.0.0-beta.1: selling needs Commerce for Craft 6,
which isn't available yet.

## Control panel

| Setting | Default | |
|---|---|---|
| Sidebar label | Ads | The nav label. |
| Sidebar icon | Addi's mark | An icon from Craft's icon picker. |
| Custom SVG icon | — | Pasted `<svg>`, sanitised before it's drawn. Overrides the icon. |

Craft's own Settings → Control Panel Navigation overrides these.

All of these can also be set in `config/craft/addi.php`:

```php
<?php

return [
    'geoDatabasePath' => '$ADDI_GEO_DATABASE',
    'maxmindAccountId' => '$MAXMIND_ACCOUNT_ID',
    'maxmindLicenseKey' => '$MAXMIND_LICENSE_KEY',
    'reportFromName' => 'Example Media',
];
```

Placement settings for popups, layers, peels and refresh are on each placement. See
[Ads, groups and placements](usage).
