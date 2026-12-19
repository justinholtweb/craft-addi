---
title: Troubleshooting
slug: troubleshooting
order: 90
summary: The slot is empty, a content placement does not appear, impressions are not counting, the ad shows to admins but not visitors, and CSP errors.
---

> **Craft 6 (beta).** These docs are for Addi 6, the Craft CMS 6 line. Craft 6 is in beta, so use
> caution before running it in production. Addi 5 is the stable release for Craft 5.

## The slot is empty

Turn on `devMode`. An empty placement then leaves `<!-- addi: nothing eligible for placement “…” -->`
in the page. Nothing was eligible because of one of these:

- Every ad in the group is disabled, pending, expired or exhausted. Check the status column on the
  Ads index.
- The page rules exclude this page.
- The ad can't render: an image ad whose asset has no public URL, or an AdSense ad with no
  publisher ID in the settings. The ad's edit screen says so.
- **On Lite**, the ad uses Pro features. The ad's edit screen says so.

If the slot is present in the HTML but stays empty in the browser, the visitor rules or consent
held every candidate back. Check the browser console for `window.Addi.consent('marketing')`.

## A content placement doesn't appear

- The page has no element matching the content container (`main` by default). Set the right
  selector on the placement or in the settings. Better: pass the article through
  `{{ entry.body|addiContent }}` (Twig) or `@addiContent($entry->body)` (Blade).
- For after-paragraph placements: the article has fewer paragraphs than the placement needs, or
  fewer than its minimum.
- The URI is in **Never inject on**.
- The response isn't HTML, or its CSP has a `sandbox` directive, or it is an Ajax, Inertia or
  action request, a preview, a redirect, an error page, or an AMP document. All of these are left
  alone on purpose.

## Impressions don't count

- You're signed in as an admin, and **Signed-in users** is set to "Don't count admins". Test in a
  private window.
- Your user agent looks like a robot. Headless browsers and `curl` do.
- The impression trigger is "in view" and the ad never was. Scroll to it and wait a second.
- The beacon request (`/actions/addi/signal/seen`) is blocked. Some privacy extensions block
  anything that looks like tracking. Check the browser's network panel.

## Clicks go to the home page

The token was altered, or it belongs to an ad that has no link. Addi never redirects anywhere the
request names.

## CSP errors

Addi's own tags carry your page's nonce when the CSP header has one. A code ad's scripts run with
the runtime's nonce. Third-party scripts *loaded by* those ads (AdSense, GPT) need their hosts in
your `script-src`, or `'strict-dynamic'`.

## Pages cached before the upgrade stopped counting

Addi 6 signs tokens with `APP_KEY`. Tokens in pages rendered by Addi 5 were signed with Craft 5's
security key. Keep that key in `.env` as `CRAFT_SECURITY_KEY` and they verify again; remove it once
those pages have left your cache.

## Advertiser reports aren't emailed

- They're Pro, and the advertiser needs an email address and a weekly or monthly frequency.
- They're sent by Laravel's scheduler (daily at 06:00). Check `php artisan schedule:list` shows
  `addi:reports:send`, and that cron runs `php artisan schedule:run` every minute.
- Check Craft's mail settings (Settings → Email). The advertiser's page can email the last 30 days
  now, which is the quickest test. Failures are logged.

## Country or region rules never match

Without a CDN country header, Addi needs a MaxMind database. Set the account ID and licence key,
run `php artisan addi:geo:update`, then check with `php artisan addi:geo:lookup <ip>`. Private and
reserved addresses (a local dev site) are never looked up. Regions need a City database.

## There's no Packages screen

Selling ad packages needs Commerce for Craft 6, which isn't available yet. See
[Installation](installation#selling-ads).
