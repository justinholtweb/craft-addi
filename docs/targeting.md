---
title: Targeting
slug: targeting
order: 35
summary: Page, visitor and account rules (including country and region) — and why where each one is decided is what keeps them right behind a page cache.
---

> **Craft 6 (beta).** These docs are for Addi 6, the Craft CMS 6 line. Craft 6 is in beta, so use
> caution before running it in production. Addi 5 is the stable release for Craft 5.

Rules are set on an ad, in its **Targeting** section. Placements have page rules and a device rule
of their own. Each group of rules is decided in a different place, and that is what keeps them
correct when a full-page cache serves the same HTML to everyone.

## Page rules (Lite)

These are decided on the server, while the page renders.

- **Show on**: all pages, the homepage only, or only URIs matching a list (`blog/*`).
- **Never on URIs**: a list that always wins.
- **Only in sections**: the page must be an entry in one of these sections.
- **Only on sites**: on a multi-site install.
- **Query string** (Pro): `utm_source=newsletter`, or a bare `name` to require only that the
  parameter is present.

Everyone who sees a cached copy of a page shares that page's URI, section and site, so these are
safe to decide once and cache.

## Visitor rules

These are decided in the visitor's browser, by the runtime.

- **Devices** (Lite): mobile (under 768px wide), tablet (under 1024px) or desktop.
- **Referrer contains** (Pro)
- **Browser languages** (Pro): `en` also matches `en-GB`.
- **Days** and **From / Until** (Pro), in the site's time zone. A window that crosses midnight
  (22:00 to 06:00) works.
- **Frequency cap** (Pro): at most *N* impressions per visitor per *H* hours. This is kept in the
  visitor's own browser storage, never in a cookie, and is never sent anywhere.

Two visitors looking at the same cached copy can differ on all of these, which is why the server
leaves them to the browser. If an ad's rules don't pass, the slot shows the next eligible ad.

## Account rules (Pro)

- **Signed in**: anyone, signed-out visitors only, or signed-in users only.
- **User groups**
- **Countries**: ISO 3166-1 codes (`US`, `GB`). Read from your CDN's country header, or from a
  MaxMind database when the header is missing (`php artisan addi:geo:update`).
- **Regions**: ISO 3166-2 codes (`US-CA`, `DE-BY`, `GB-ENG`). These need a MaxMind City database,
  because no common CDN header carries a region.

With **server delivery** these are decided exactly, per visitor, in an endpoint that is never
cached. With **client delivery** they are decided when the page renders. If your page cache serves
one copy to signed-in and signed-out visitors alike, that copy carries whichever answer it was
rendered with. Use server delivery if you rely on account rules.

A visitor whose country or region can't be found doesn't match a country or region rule.

Checking whether someone is signed in normally starts a session, and the `Set-Cookie` that
follows stops page caches from storing the page. Addi looks for Craft's session or remember-me
cookie on the request first and only asks Craft when there is one. An anonymous visitor never has
a session started.

## On Lite

Lite has page rules and devices. An ad saved with Pro rules (from a time it had Pro) pauses on
Lite rather than ignore them. Ignoring them would put a members-only or one-country campaign in
front of everyone.
