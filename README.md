# Addi for Craft CMS 6

Ad management for **Craft CMS 6**:

- ads,
- groups that rotate them,
- placements that put them on the page without a template edit,
- scheduling and booked campaigns,
- impression and click tracking,
- ads.txt,
- consent.

> **Craft 6 is in beta, and so is this release.** Addi 6.0.0-beta.1 is the Craft 6 line of Addi.
> Craft CMS 6 is still in beta, so use caution before running either in production, and test on a
> copy of your site first. Addi 5 (on `main`) is the stable release for Craft 5.

Every Craft ad plugin before Addi chose and counted ads while the page rendered. Behind Blitz,
Varnish or a CDN, that shows everyone the same ad and counts only the first visitor. Addi keeps
rotation and counting correct behind any page cache.

- **Ads**: image, rich content, code, and AdSense and Google Ad Manager (Pro). Script-bearing code
  ads need their own permission, so editors can't add scripts to the site.
- **Groups**: weighted random and ordered. Slider, grid and split tests (Pro).
- **Placements**: before or after content, after paragraph N, head and body code, manual template
  tags. Sticky, popup, slide-in layer and page peel (Pro).
- **Refresh** (Pro): a slot can show a new ad every 30 seconds or more while it is in view.
- **Targeting**: pages, sections, sites and devices. Referrer, language, day and time, frequency
  caps, query string, signed-in users, user groups, country and region (Pro). Country and region
  can come from your CDN or from a MaxMind database.
- **Tracking**: viewable impressions and clicks through signed requests, stored as daily counts,
  with no cookies and no personal data.
- **Advertisers** (Pro): booked campaigns with caps, a private report link, and weekly or monthly
  report emails.
- **AMP** (Pro): placements as `amp-ad` and `amp-img` markup, counted with `amp-analytics`.
- **Consent**: Toss, IAB TCF v2, your banner's cookie, or your own script. Visitors who haven't
  consented see your house ads, not an empty slot.
- **ads.txt** served from your settings.

Selling ad packages through Craft Commerce, which Addi 5 Pro does, isn't in this beta: there is no
Commerce for Craft 6 yet. See [Ad packages and Commerce](#ad-packages-and-commerce).

## Requirements

- Craft CMS 6.0.0-beta.1 or later
- PHP 8.5 or later

## Installation

```sh
composer require justinholtweb/craft-addi:^6.0.0-beta.1
php artisan craft:plugin:install addi
```

Upgrading from Addi 5? Read [UPGRADING.md](UPGRADING.md).

## Editions

Addi has a Lite edition ($59) and a Pro edition ($99). Lite is a complete ad server for a site
that places its own ads. Pro adds:

- the AdSense and Google Ad Manager ad types,
- slider, grid and split-test groups, and server delivery,
- visitor and account targeting, including country and region from a MaxMind database,
- sticky placements, popups, slide-in layers and page peels,
- timed refresh,
- booked campaigns, advertisers and emailed reports,
- AMP markup,
- lazy loading and ad-blocker fallbacks,
- full reports: any range, per placement, split tests and CSV export.

If Pro lapses, Addi falls back to Lite without breaking a page. Anything that would show an ad
where it wasn't meant to be (Pro targeting, network ad types, sticky and overlay placements)
pauses instead, and comes back as it was when Pro returns.

## Templates: Twig and Blade

Craft 6 renders `.twig` and `.blade.php` templates, and Addi works the same in both. Every method
that prints an ad prints a cache-safe **slot** that the runtime chooses from.

```twig
{{ craft.addi.placement('sidebar') }}   {# a placement's slot #}
{{ addi.group('sponsors') }}            {# a group's slot (the addi global) #}
{{ craft.addi.ad('spring-sale') }}      {# one ad's slot #}
{{ entry.body|addiContent }}            {# content placements, applied to this content #}

{% for ad in craft.addi.ads({ type: 'image' }).all() %}
    <a href="{{ craft.addi.clickUrl(ad) }}">{{ ad.title }}</a>
{% endfor %}

{{ craft.addi.runtime({ nonce: cspNonce }) }}   {# only when automatic placements are off #}
{% if craft.addi.isPro() %}…{% endif %}

{# AMP templates (Pro) #}
{{ craft.addi.ampHead() }}
{{ craft.addi.ampPlacement('sidebar') }}
{{ craft.addi.ampGroup('sponsors') }}
```

```blade
{{ $addi->placement('sidebar') }}
{{ $craft->addi()->placement('sidebar') }}

@addiPlacement('sidebar')
@addiGroup('sponsors')
@addiAd('spring-sale')
@addiContent($entry->body)
@addiRuntime
@addiAmpHead
@addiAmpPlacement('sidebar')
```

The methods return `HtmlString`, so both engines print them unescaped.

## Console commands

| Command | |
|---|---|
| `php artisan addi:stats:recount` | Rebuild every ad's lifetime totals and "exhausted" flag from the daily figures. |
| `php artisan addi:stats:prune --days=365` | Delete daily figures older than the retention setting (or `--days`). |
| `php artisan addi:reports:send [--today=2026-12-01]` | Email every advertiser whose weekly or monthly report is due (Pro). |
| `php artisan addi:geo:update [--edition=GeoLite2-City]` | Download the MaxMind database (Pro). |
| `php artisan addi:geo:lookup 8.8.8.8` | Show what the geo database says about an address. |

The Addi 5 names still work through Craft's `craft` binary: `php craft addi/stats/recount`,
`php craft addi/reports/send` and so on.

Advertiser reports are sent by Laravel's scheduler, daily at 06:00. Run the scheduler from cron:

```
* * * * * cd /path/to/site && php artisan schedule:run >> /dev/null 2>&1
```

Without it, run `php artisan addi:reports:send` from cron yourself. It's safe to run as often as
you like: each period is sent once.

## Endpoints

The same URLs as Addi 5, so pages cached before an upgrade keep working:

| URL | |
|---|---|
| `/actions/addi/signal/seen` | Impression beacon. Always `204`. |
| `/actions/addi/serve/slot` | Server delivery (Pro). Never cached. |
| `/actions/addi/link/follow` | Click redirect to the ad's stored link. |
| `/actions/addi/report/view` | An advertiser's private report (Pro). |
| `/ads.txt` | From the settings, while it's switched on. |

All take a signed `addiToken` and nothing else that matters. None of them sets a cookie.

The advertiser report page can be overridden by creating `templates/addi/report.twig`, as in
Addi 5. Copy `resources/site/report.twig` as a starting point.

## Ad packages and Commerce

Addi 5 Pro sells ad packages through Craft Commerce. Commerce for Craft 6 isn't available yet, so
6.0.0-beta.1 doesn't sell: there is no Packages screen and no creative upload link. Packages and
ads already bought on Addi 5 are kept untouched, bought ads keep serving, and enabling an approved
bought ad still starts its booking for the package's duration. Selling comes back in a 6.x release
once Commerce for Craft 6 is available.

## Troubleshooting

**No ads are added to the page.**

- Check **Show ads** and **Automatic placements** in the settings.
- Addi only adds to a page the site rendered as a page: a `2xx` `text/html` response with a
  `</body>`, from the front end. It leaves alone action, Ajax and Inertia requests, previews,
  redirects, errors, AMP documents and pages whose CSP has `sandbox`.
- The URI may be in **Never inject on**, or excluded by the placement's own targeting.
- On Lite, ads and placements that use Pro features pause. Their edit screens say so.
- With `devMode` on, an empty placement leaves `<!-- addi: nothing eligible for placement “…” -->`.

**Impressions or clicks don't count.**

- Your user agent looks like a robot (`curl`, headless browsers).
- You're signed in as an admin, and **Signed-in users** is "Don't count admins" (the default).
  Test in a private window.
- The same ad in the same slot only counts once per visitor in the dedupe window (10 seconds for
  impressions, 30 for clicks), and each address is rate limited.
- An ad that needs consent isn't shown, and isn't counted, until the visitor grants it. Check the
  consent source in the settings.

**Pages cached before the upgrade stopped counting.** Addi 6 signs tokens with `APP_KEY`, in the
same format as Addi 5. Tokens minted by Addi 5 still verify as long as the Craft 5 security key is
still in your environment as `CRAFT_SECURITY_KEY`. Keep it there until those pages have left your
cache.

**Advertiser reports aren't emailed.** They need Pro, an advertiser with an email address and a
weekly or monthly frequency, a running scheduler (or cron running `addi:reports:send`), and
working mail settings (Settings → Email). The advertiser's page can email the last 30 days now, to
test.

**Country or region targeting never matches.** Without a CDN country header, Addi needs a
MaxMind database. Set the account ID and licence key in the settings (environment variables are
best), run `php artisan addi:geo:update`, then check with `php artisan addi:geo:lookup <ip>`.
Regions need a City database.

**There's no Packages screen.** See [Ad packages and Commerce](#ad-packages-and-commerce).

## Documentation

See [`docs/`](docs): installation, configuration, ads/groups/placements, targeting, delivery and
tracking, consent, ads.txt, FAQ and troubleshooting.

## License

The Craft License. See [LICENSE.md](LICENSE.md).
