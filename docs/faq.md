---
title: FAQ
slug: faq
order: 80
summary: Short answers — page caching, AdSense on Lite, cookies, GDPR, Ad Wizard, Commerce, multi-site, AMP.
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
ads that have a cap, and never sends it anywhere. Network ads may set their own cookies, which is
what consent gating is for.

**Does it store personal data?**
No. The ledger is daily counts per ad. IP addresses are only used, hashed, for dedupe and rate
limiting, in Craft's cache, for seconds.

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
Not in 5.0. Booked campaigns and advertiser reports cover selling directly, and a Commerce
purchasable is the planned follow-up.

**AMP, popups, page peels?**
Not in 5.0.
