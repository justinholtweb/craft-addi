# Addi

Ad management for Craft CMS 5:

- ads,
- groups that rotate them,
- placements that put them on the page without a template edit,
- scheduling and booked campaigns,
- impression and click tracking,
- ads.txt,
- consent.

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
  caps, signed-in users, user groups, country and region (Pro). Country and region can come from
  your CDN or from a MaxMind database.
- **Tracking**: viewable impressions and clicks through signed requests, stored as daily counts,
  with no cookies and no personal data.
- **Advertisers** (Pro): booked campaigns with caps, a private report link, and weekly or monthly
  report emails.
- **Selling ads** (Pro): ad packages sold through Craft Commerce. The buyer pays, uploads their
  image through a private link, and the ad runs once you approve it.
- **AMP** (Pro): placements as `amp-ad` and `amp-img` markup, counted with `amp-analytics`.
- **Consent**: Toss, IAB TCF v2, your banner's cookie, or your own script. Visitors who haven't
  consented see your house ads, not an empty slot.
- **ads.txt** served from your settings.

```twig
{{ craft.addi.placement('sidebar') }}
{{ entry.body|addiContent }}
```

## Requirements

Craft CMS 5.3+ and PHP 8.2+. Selling ads needs Craft Commerce 5.3+.

## Installation

```sh
composer require justinholtweb/craft-addi
php craft plugin/install addi
```

## Craft CMS 6

A Craft CMS 6 line, starting at `6.0.0-beta.1`, is on the `6.0.0` branch. Craft 6 is itself in
beta, so use caution before running either in production. The 5.x line on `main` is the stable
release. The Craft 6 line does not include ad packages sold through Commerce yet: they arrive once
Craft Commerce is available for Craft 6.

## Documentation

See [`docs/`](docs): installation, configuration, ads/groups/placements, targeting, delivery and
tracking, consent, ads.txt, popups and layers, AMP, geo targeting, advertiser reports, selling ads,
FAQ and troubleshooting.

## Editions

Addi has a Lite edition ($59) and a Pro edition ($99). Lite is a complete ad server for a site
that places its own ads. Pro adds:

- the network ad types,
- advanced rotation, targeting and server delivery,
- sticky placements, popups, slide-in layers and page peels,
- timed refresh,
- country and region from a MaxMind database,
- booked campaigns, advertisers and emailed reports,
- ad packages sold through Craft Commerce,
- AMP markup,
- lazy loading and ad-blocker fallbacks,
- full reports.

## License

The Craft License. See [LICENSE.md](LICENSE.md).
