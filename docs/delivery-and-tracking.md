---
title: Delivery and tracking
slug: delivery-and-tracking
order: 40
summary: How Addi rotates and counts correctly behind Blitz, Varnish or a CDN, what a slot looks like, impressions (including refresh, overlays and AMP), the click redirect, the ledger, and what is never stored.
---

## The problem

Most ad plugins choose an ad and count an impression while Craft renders the page. That is
correct until a full-page cache (Blitz, Varnish, Cloudflare) sits in front of the site. From then
on Craft renders each page once:

- The same ad is shown to every visitor until the cache clears, so rotation has stopped.
- Every visitor after the first goes uncounted.

Nothing errors. The numbers just become wrong.

## Client delivery (Lite and Pro, the default)

A slot carries **every ad the page allows**, each inert in a `<template>`. A template's content
is parsed but never rendered or run, so a network ad waiting in one loads nothing.

```html
<div class="addi-slot addi-slot--in-article" data-addi-slot='{"p":"…","m":"random","n":1}'>
  <template data-addi-c='{"id":12,"w":30,"t":"…signed…"}'>…the ad…</template>
  <template data-addi-c='{"id":14,"w":10,"t":"…signed…","c":"marketing"}'>…the ad…</template>
</div>
```

The runtime (`addi.js`, about 6 KB gzipped, no dependencies) runs in each visitor's browser. It applies the visitor
rules and consent, picks by weight, draws the winner and reports the impression. Every visitor gets
their own rotation from the same cached HTML.

## Server delivery (Pro)

The slot carries one signed token instead of candidates. The runtime asks
`/actions/addi/serve/slot`, which is never cached, for the ads in rotation order.

The token lists the ads the *page* allowed when it rendered, so the endpoint never needs to know
which page asked, and a visitor cannot add an ad. The endpoint adds what needs one central answer:

- the live status at that moment, so booked caps are exact,
- account rules,
- a rotation drawn where the visitor can't influence it.

The cost is one small request per slot.

## Impressions

The runtime reports an impression **once the ad has been at least half in view for a second**,
the IAB viewability standard. You can switch this to "as soon as it's drawn". Impressions from one
page go out together in a single request.

The request carries **signed tokens** and nothing else that matters. Each token names one ad, one
site and one placement, signed with your security key. A changed byte fails verification. An
impression token can't be used as a click or for anything else.

The beacon always answers `204`, whatever happened. A beacon that refused robots would teach them
how to look like people.

The following are not counted:

- robots (by user agent),
- admins, or everyone signed in (a setting),
- control panel and preview requests,
- disabled, pending, expired and exhausted ads,
- the same ad in the same slot reported again by the same visitor inside the dedupe window,
- anything over the per-address rate limit, which is charged per impression.

### Refreshed slots (Pro)

A slot with refresh on draws again every *N* seconds while it is at least half in view and the
tab is showing. Each ad the refresh brings on screen is reported on the same rule as the first
one: in view for a second, or on render. When the draw lands on the ad already showing, nothing is
reported. Ad Manager units refreshed through GPT are reported again, because GPT has requested a
new ad. The minimum interval is 30 seconds, so the impression dedupe window (10 seconds by default)
never swallows a refresh.

### Popups, layers and peels (Pro)

These choose nothing and report nothing until they open. A visitor who never scrolls far enough,
or never moves to leave, costs no impression. See [Popups, layers and peels](popups-and-layers).

### AMP (Pro)

AMP pages run no page script, so the runtime isn't there to count. Each ad printed by
`craft.addi.ampPlacement()` carries an `amp-analytics` block that requests the same
`/actions/addi/signal/seen` endpoint with the same signed token, on the same rule: half in view
for a second (`visiblePercentageMin: 50`, `continuousTimeMin: 1000`), or as soon as it's visible
when the trigger is "as soon as it's drawn". Robots, admins, dedupe and the rate limit apply as
usual. Clicks on AMP image ads go through the same signed redirect. See [AMP](amp).

## Clicks

Ad links go through `/actions/addi/link/follow?addiToken=…`. That endpoint verifies the token,
counts the click (once per visitor per window), then redirects to **the ad's own stored link**.

The destination is never read from the request, so the endpoint cannot be used as an open
redirect. Anything it can't verify goes to your home page. Ad links get `rel="sponsored noopener"`
by default.

Turn click tracking off and links point straight at their destination.

## The ledger

Counts are stored as **one row per ad, per placement, per site, per day**, never a row per
visitor. Each hit is an upsert that adds one, so concurrent hits never overwrite each other. Days
are in your site's time zone. Each ad also keeps lifetime totals, which the index columns and the
booked caps read.

Addi stores no IP addresses and no user agents. The dedupe and rate-limit keys are hashes keyed
with your security key, held in Craft's cache for the length of the window, and never written to
the database.

**Addi sets no cookies.**

```sh
php craft addi/stats/recount        # rebuild lifetime totals and the exhausted flag from the daily rows
php craft addi/stats/prune --days=365
```

## Content Security Policy

None of Addi's markup needs `unsafe-inline`.

- The runtime is an external script and stylesheet. When your page's CSP header has a nonce,
  Addi's tags carry it.
- Configuration is a `<script type="application/json">` block, which no CSP governs.
- When the runtime draws a code ad, it re-creates each of the ad's `<script>` tags with the
  runtime's own nonce, so the ad runs under a nonce-based policy too.
- Addi writes no inline style attributes. The one exception is a fixed-size AdSense unit, which
  Google styles that way itself.
- Pages whose CSP contains `sandbox` (another plugin's frame document) are left alone entirely.
