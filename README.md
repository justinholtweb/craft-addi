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
  tags, and sticky (Pro).
- **Targeting**: pages, sections, sites and devices. Referrer, language, day and time, frequency
  caps, signed-in users, user groups and country (Pro).
- **Tracking**: viewable impressions and clicks through signed requests, stored as daily counts,
  with no cookies and no personal data.
- **Consent**: Toss, IAB TCF v2, your banner's cookie, or your own script. Visitors who haven't
  consented see your house ads, not an empty slot.
- **ads.txt** served from your settings.

```twig
{{ craft.addi.placement('sidebar') }}
{{ entry.body|addiContent }}
```

## Requirements

Craft CMS 5.3+ and PHP 8.2+.

## Installation

```sh
composer require justinholtweb/craft-addi
php craft plugin/install addi
```

## Documentation

See [`docs/`](docs): installation, configuration, ads/groups/placements, targeting, delivery and
tracking, consent, ads.txt, FAQ and troubleshooting.

## Editions

Addi has a Lite and a Pro edition. Lite is a complete ad server for a site that places its own
ads. Pro adds:

- the network ad types,
- advanced rotation, targeting and server delivery,
- booked campaigns and advertisers,
- lazy loading and ad-blocker fallbacks,
- full reports.

## License

The Craft License. See [LICENSE.md](LICENSE.md).
