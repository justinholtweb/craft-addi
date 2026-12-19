---
title: FAQ
slug: faq
order: 80
summary: Short answers — Craft 6, page caching, AdSense on Lite, cookies, GDPR, Ad Wizard, Commerce, multi-site, AMP, Blade.
---

> **Craft 6 (beta).** These docs are for Addi 6, the Craft CMS 6 line. Craft 6 is in beta, so use
> caution before running it in production. Addi 5 is the stable release for Craft 5.

**Does it work with Blitz / Varnish / Cloudflare page caching?**
Yes. That is the main reason Addi exists. Rotation and counting happen in the visitor's browser
(client delivery) or in an endpoint that is never cached (server delivery). See
[Delivery and tracking](delivery-and-tracking).

**Can I use AdSense on Lite?**
Yes. Paste the code AdSense gives you into a **code ad**. Pro's AdSense ad type only saves you the
pasting, and lets editors without the code permission create units.

**Does Addi set cookies?**
No. The frequency cap (Pro) keeps a list of timestamps in the visitor's browser storage, only for
ads that have a cap, and never sends it anywhere. Network ads may set their own cookies, which is
what consent gating is for.

**Does it store personal data?**
No. The ledger is daily counts per ad. IP addresses are only used, hashed, for dedupe and rate
limiting, in the cache, for seconds. A geo lookup (Pro) happens in memory and is never stored.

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
Addi 5 Pro can. On Craft 6, not yet: there is no Commerce for Craft 6. Packages and bought ads
from Addi 5 are kept and keep serving, and selling returns in a 6.x release once Commerce for
Craft 6 is available.

**AMP, popups, page peels?**
Yes, in Pro: `craft.addi.ampPlacement()` (or `@addiAmpPlacement`) for AMP pages, and popup,
slide-in layer and page-peel placements.

**Does it work with Blade templates?**
Yes. Craft 6 renders Blade as well as Twig, and the whole template API is available in both:
`$addi->placement('sidebar')`, `$craft->addi()`, and directives such as `@addiPlacement('sidebar')`
and `@addiContent($entry->body)`.

**Is the Craft 6 version ready for production?**
Craft 6 itself is in beta, and so is Addi 6. Test on a copy of your site and use caution in
production. Addi 5 is the stable release for Craft 5.
