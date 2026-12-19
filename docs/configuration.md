---
title: Configuration
slug: configuration
order: 20
summary: Every setting — delivery, the content container, tracking and what does not count, consent, networks, ads.txt, the Pro switches, the geo database, report emails and selling ads.
---

Settings live under **Ads → Settings** and are stored in project config, so they deploy with the
rest of your site. Only administrators can change them, and only where `allowAdminChanges` is on.

## Delivery

| Setting | Default | What it does |
|---|---|---|
| Show ads | on | The master switch for everything Addi writes into front-end pages. |
| Automatic placements | on | Adds automatic placements and the runtime script to every page. When it's off, your templates print placements themselves and include `{{ craft.addi.runtime() }}` before `</body>`. |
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
| Signed-in users | Don't count admins | Checked only when the request carries a session cookie, so anonymous visitors never have a session opened. |
| Repeat clicks ignored for | 30 s | Repeat clicks on the same ad from the same address and browser within this window count once. |
| Same impression ignored for | 10 s | The same ad, in the same slot, reported again by the same visitor within this window counts once. This stops a replayed beacon from running down a booked cap. |
| Hits per address per minute | 120 | Counted per impression. A batched beacon carrying 20 impressions counts as 20 hits. |
| Keep daily figures for | forever | Old day rows are pruned by garbage collection. Lifetime totals are always kept. |

The impression-dedupe window isn't on the settings screen. Set it, or any other setting, in
`config/addi.php`:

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
| Geo database | — | Path to a MaxMind `.mmdb` file (GeoLite2 or GeoIP2, City or Country). Aliases and environment variables work. Blank uses `@storage/addi/GeoLite2-City.mmdb` when that file exists, which is where `addi/geo/update` writes. The settings page says which database is loaded and when it was built. |
| MaxMind account ID | — | Used by `php craft addi/geo/update`. |
| MaxMind licence key | — | Used by `php craft addi/geo/update`. Use an environment variable. |

The CDN country header is always asked first. See [Geo targeting](geo).

## Advertisers and selling ads (Pro)

| Setting | Default | |
|---|---|---|
| Report email sender name | — | The name advertiser report emails come from. The address is your system email address. Blank uses the system email settings as they are. |
| Volume for buyers' images | — | Where images uploaded for bought ads are stored. Uploads are refused until this is set. |
| Folder | `addi-creatives` | A subfolder of that volume. |
| Largest upload (KB) | 1024 | Between 16 and 20480. |
| Tell these people when a bought ad's image arrives | — | Comma-separated email addresses. Blank tells nobody. |

The last four only appear when Craft Commerce is installed. See [Advertiser reports](advertiser-reports)
and [Selling ads](selling-ads).

All of these can also be set in `config/addi.php`:

```php
<?php

return [
    'geoDatabasePath' => '@storage/addi/GeoLite2-City.mmdb',
    'maxmindAccountId' => '$MAXMIND_ACCOUNT_ID',
    'maxmindLicenseKey' => '$MAXMIND_LICENSE_KEY',
    'reportFromName' => 'Example Media',
    'creativeVolumeUid' => '…',
    'creativeFolder' => 'addi-creatives',
    'creativeMaxKb' => 1024,
    'orderNotifyEmails' => 'ads@example.com',
];
```

Placement settings for popups, layers, peels and refresh are on each placement. See
[Popups, layers and peels](popups-and-layers) and [Ads, groups and placements](usage#refresh).
