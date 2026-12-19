---
title: FAQ
slug: faq
order: 80
summary: Short answers — page caching, AdSense on Lite, cookies, GDPR, Ad Wizard, Commerce, multi-site, AMP, popups, refresh, geo and report emails.
---

**Does it work with Blitz / Varnish / Cloudflare page caching?**
Yes. That is the main reason Addi exists. Rotation and counting happen in the visitor's browser
(client delivery) or in an endpoint that is never cached (server delivery). See
[Delivery and tracking](delivery-and-tracking).

**Can I use AdSense on Lite?**
Yes. Paste the code AdSense gives you into a **code ad**. Pro's AdSense ad type only saves you the
pasting, and lets editors without the code permission create units.

**Does Addi set cookies?**
No. The frequency cap (Pro) keeps a list of timestamps in the visitor's browser storage, only for
ads that have a cap, and never sends it anywhere. Popups, layers and peels (Pro) keep one timestamp
there in the same way, so a visitor isn't shown the same one again too soon. Network ads may set their own cookies, which is
what consent gating is for.

**Does it store personal data?**
No. The ledger is daily counts per ad. IP addresses are only used, hashed, for dedupe and rate
limiting, in Craft's cache, for seconds. The geo database (Pro) looks an address up in memory and
keeps nothing.

**What happens to an ad when its advertiser is deleted?**
It keeps running, with no advertiser.

**Multi-site?**
Ads are shared across sites. Use **Only on sites** in targeting to restrict one ad. Reports
record which site each impression came from.

**Migrating from Ad Wizard?**
Recreate your groups, add your image ads to them, and replace
`craft.adWizard.displayAd(…)` / `randomizeAdGroup(…)` with `craft.addi.ad('…')` /
`craft.addi.group('…')`. Ad Wizard's counts were made at render time, so they won't be comparable
behind a page cache.

**Can I sell ads at checkout with Commerce?**
Yes, on Pro with Craft Commerce 5.3+. Make an ad package under **Ads → Packages** and add it to
the cart from your own form. When the order completes, Addi books a disabled image ad for the
buyer and emails them a link to upload the image. See [Selling ads](selling-ads).

**Can bought ads be code or AdSense?**
No. Bought ads are image ads. Script on your pages is an administrator's privilege, and a checkout
is no place to hand it out.

**Does Addi work on AMP pages?**
Yes, on Pro, through `craft.addi.ampPlacement()` in your AMP templates. Image, AdSense and Ad
Manager ads have AMP forms. Rich-content and code ads don't, and ads with visitor rules are left
out. See [AMP](amp).

**Popups, page peels?**
Yes, on Pro: popup, slide-in layer and page-peel placements. See
[Popups, layers and peels](popups-and-layers).

**Can ads refresh on a timer?**
Yes, on Pro, per placement, no faster than every 30 seconds and only while the slot is in view.
AdSense is never refreshed, because Google doesn't allow it.

**Do I need a CDN for country targeting?**
No. On Pro, Addi can read a MaxMind database instead, which also gives regions (`US-CA`). The
address is looked up in memory and never stored. See [Geo targeting](geo).

**Can advertisers get their numbers by email?**
Yes, on Pro: weekly or monthly, per advertiser, sent by `php craft addi/reports/send` from cron.
See [Advertiser reports](advertiser-reports).
