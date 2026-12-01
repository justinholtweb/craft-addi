---
title: Installation
slug: installation
order: 10
summary: Requirements, installing, the two editions, and what happens to Pro features if a licence lapses.
---

## Requirements

- Craft CMS 5.3 or later
- PHP 8.2 or later

## Install

Search for **Addi** in the Plugin Store and install it. Or use the command line:

```sh
composer require justinholtweb/craft-addi
php craft plugin/install addi
```

Installing adds an **Ads** section to the control panel. Its pages are **Ads**, **Groups**,
**Placements**, **Reports** and **Settings**. With Pro there is an **Advertisers** page as well.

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

**Lite** is a complete ad server for a site selling or placing its own ads, with no caps. It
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

**Pro** adds what matters once you sell inventory or optimise it:

- AdSense and Google Ad Manager ad types
- Slider, grid and split-test groups
- Sticky placements
- Visitor targeting: referrer, language, day and time, frequency caps, query string
- Account targeting: signed-in users, user groups, country
- Booked campaigns with impression and click caps, and advertisers with their own report links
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
- Sticky placements stop.
- Slider, grid and split-test groups rotate as weighted random.
- Server delivery becomes client delivery.
- Booked caps you already set keep being enforced.
- Reports show the last 30 days. Nothing is deleted.

All of it comes back as it was when Pro returns.
