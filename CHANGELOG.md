# Release Notes for Addi

## 5.0.0 - Unreleased

### Added

- Ads as Craft elements: image, rich content (purified), code (behind its own permission), AdSense and Google Ad Manager (Pro). Each has a link through a tracked redirect, a consent category, a schedule and a default weight.
- Groups in project config: weighted random and ordered rotation. Slider, grid and split test with a significance read-out (Pro).
- Placements in project config:
  - manual (`craft.addi.placement()`), before content, after content, after paragraph N, head code and body-end code;
  - sticky (Pro);
  - page targeting and a fallback for ad-blocked visitors (Pro).
- `|addiContent` applies the content placements to one piece of content.
- Cache-safe client delivery: every eligible ad travels inert in the page and the visitor's browser chooses. Rotation and counting stay right behind Blitz, Varnish or a CDN.
- Server delivery (Pro) through an uncached, signed endpoint, for exact booked caps and signed-in, user-group and country targeting.
- Targeting:
  - page rules: site, section, URI include and exclude, homepage, query string (Pro);
  - devices;
  - referrer, language, day and time, and frequency caps (Pro).
- Impression tracking (IAB viewable by default) and click tracking. Both are signed, use daily buckets, ignore robots and admins, are rate limited and deduped, and set no cookies.
- Booked campaigns with impression and click caps, and advertisers with a private report link that can be rotated (Pro).
- Reports: last 30 days per ad on Lite. Any range, per placement, split tests and CSV export on Pro.
- `/ads.txt` from settings, with the AdSense line added automatically and a line checker.
- Consent gating per ad. The source can be Toss, IAB TCF v2, a banner cookie, your own script or none. Visitors without consent see house ads instead of an empty slot.
- CSP-friendly front end: an external runtime carrying the page's nonce, JSON configuration, and no inline styles.
- Lazy loading and ad-blocker detection (Pro).
- `addi/stats/recount` and `addi/stats/prune` console commands.
