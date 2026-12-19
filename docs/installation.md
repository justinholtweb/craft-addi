---
title: Installation
slug: installation
order: 10
summary: Requirements, installing, the two editions, and what happens to Pro features if a licence lapses.
---

## Requirements

- Craft CMS 5.3 or later
- PHP 8.2 or later
- To sell ads at checkout (Pro): Craft Commerce 5.3 or later

A Craft CMS 6 line (`6.0.0-beta.1`) is on the `6.0.0` branch. Craft 6 is in beta, so use caution
in production. It doesn't include Commerce ad packages until Commerce is available for Craft 6.

## Install

Search for **Addi** in the Plugin Store and install it. Or use the command line:

```sh
composer require justinholtweb/craft-addi
php craft plugin/install addi
```

Installing adds an **Ads** section to the control panel. Its pages are **Ads**, **Groups**,
**Placements**, **Reports** and **Settings**. With Pro there is an **Advertisers** page as well,
and a **Packages** page when Craft Commerce is installed.

## Your first ad in five minutes

1. Go to **Ads → Ads → New ad**. Choose **Image**, pick an image, and enter the link the ad goes to.
2. Go to **Ads → Groups → New group**. Call it *Sidebar*, then add the ad.
3. Choose where the ads appear. You can do this in one of two ways.
   - Print the group in a template:

     ```twig
     {{ craft.addi.group('sidebar') }}
     ```

   - Or make a placement under **Ads → Placements**, such as *After paragraph 3*, to put it inside
     your articles without touching a template.
4. Load a page. The ad appears, and its impressions and clicks start counting under
   **Ads → Reports**.

## Editions

**Lite** ($59) is a complete ad server for a site selling or placing its own ads, with no caps. It
includes:

- image, rich-content and code ads,
- groups with weighted or ordered rotation,
- every in-page placement,
- page and device targeting,
- scheduling,
- cache-safe delivery,
- impression and click tracking,
- 30-day reports,
- ads.txt,
- consent handling.

**Pro** ($99) adds what matters once you sell inventory or optimise it:

- AdSense and Google Ad Manager ad types
- Slider, grid and split-test groups
- Sticky, popup, slide-in layer and page-peel placements
- Timed refresh of a slot while it is in view
- Visitor targeting: referrer, language, day and time, frequency caps, query string
- Account targeting: signed-in users, user groups, country and region
- Country and region from a MaxMind database, when your CDN doesn't send a country
- Booked campaigns with impression and click caps, and advertisers with their own report links
- Weekly or monthly report emails to advertisers
- Ad packages sold through Craft Commerce, with a buyer upload page and approval
- AMP markup for placements
- Server delivery, which gives exact caps and account targeting behind a page cache
- Lazy loading
- Ad-blocker detection with fallback ads
- Any date range, per-placement reports, CSV export and split-test results

## If Pro lapses

Addi falls back to Lite without breaking a page. Where ignoring a Pro setting would show an ad
somewhere it was not meant to be, the ad stops instead:

- Ads with visitor or account targeting pause. Without the targeting they would show to
  everyone.
- AdSense and Ad Manager ads pause.
- Sticky, popup, layer and peel placements stop.
- Refresh stops. The slot shows one draw per page view.
- AMP tags print nothing.
- Report emails aren't sent, and packages can't be bought. Ads already sold keep running as
  ordinary ads.
- Slider, grid and split-test groups rotate as weighted random.
- Server delivery becomes client delivery.
- Booked caps you already set keep being enforced.
- Reports show the last 30 days. Nothing is deleted.

All of it comes back as it was when Pro returns.
