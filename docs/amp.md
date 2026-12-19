---
title: AMP
slug: amp
order: 65
summary: Printing placements on AMP pages (Pro) — the Twig tags, which ads have an AMP form, why the draw happens at render, consent, and how impressions are counted.
---

AMP pages can't load Addi's runtime: AMP allows no page script of its own. Addi Pro prints AMP
markup instead, from your AMP templates.

```twig
<!doctype html>
<html ⚡ lang="en">
<head>
    {# …AMP boilerplate… #}
    {{ craft.addi.ampHead() }}
</head>
<body>
    {{ craft.addi.ampPlacement('sidebar') }}
    {{ craft.addi.ampGroup('sponsors') }}
</body>
</html>
```

In Blade:

```blade
@addiAmpHead
@addiAmpPlacement('sidebar')
```

- `craft.addi.ampHead()` prints the `amp-ad` and `amp-analytics` component scripts. Put it in
  `<head>` once.
- `craft.addi.ampPlacement('handle')` prints a placement. It respects the placement's page rules,
  like `craft.addi.placement()`.
- `craft.addi.ampGroup('handle')` prints a group with no placement.

Automatic placements never touch an AMP page. Addi recognises one by `<html amp>` or `<html ⚡>`
and leaves its HTML alone, because the runtime script would make it invalid AMP.

## What can appear

| Ad type | AMP markup |
|---|---|
| Image | `amp-img` inside the tracked link. The ad needs a width and height, set on the ad or known from the asset, because AMP lays out before it loads. |
| AdSense | `amp-ad type="adsense"`. Fixed-size units keep their size. Others use Google's responsive AMP unit. |
| Google Ad Manager | `amp-ad type="doubleclick"`, with the first size as the main size and the rest as `data-multi-size`. No sizes means a fluid unit. |
| Rich content, code | Nothing. They have no AMP form and are skipped. |

Also left out:

- **Ads with any visitor rule** (devices, referrer, language, day and time, frequency cap).
  Nothing on an AMP page can check them, and showing the ad to everyone would ignore them. This
  is the same fail-closed rule Addi uses on a downgrade.
- **Placements with a device rule**, for the same reason.
- Head-code and body-end-code placements.

Page rules and account rules apply as usual.

## The draw happens at render

With no runtime, the ad is chosen when Craft renders the page, by the group's rotation (weighted
random or ordered; a grid prints its full set). A cached copy of the AMP page, Google's AMP cache
included, shows the same draw to everyone until it is refreshed. Network units (`amp-ad`) still
rotate inside AdSense or Ad Manager, which is where most AMP inventory comes from.

## Consent

When consent gating is on, an ad with a consent category gets `data-block-on-consent`, and so does
its `amp-analytics`. AMP then waits for your page's `<amp-consent>` before loading or counting it.
Set up `<amp-consent>` on the page yourself. Ads without a category (most house ads) load straight
away.

## Counting

Each ad carries an `amp-analytics` block. It sends the ad's signed impression token to
`/actions/addi/signal/seen` as an image request, on the same rule as the runtime: once half the ad
has been in view for a second, or as soon as it's visible if your impression trigger is "as soon as
it's drawn". The endpoint treats it like any other beacon: robots, admins, dedupe and the rate limit
all apply. Clicks on image ads go through the same signed redirect as everywhere else.

With impression tracking off, no `amp-analytics` is printed.

## Styling

Addi's stylesheet isn't loaded on AMP pages. The markup uses the same classes (`.addi-amp`,
`.addi-ad`, `.addi-label`, and `.addi-slot--<handle>` for a placement), so style them in your page's
`<style amp-custom>`.

## On Lite

The AMP tags print nothing on Lite.
