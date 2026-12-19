---
title: Troubleshooting
slug: troubleshooting
order: 90
summary: The slot is empty, a content placement does not appear, impressions are not counting, the ad shows to admins but not visitors, CSP errors, popups, refresh, AMP, geo, report emails and bought ads.
---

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
  `{{ entry.body|addiContent }}`.
- For after-paragraph placements: the article has fewer paragraphs than the placement needs, or
  fewer than its minimum.
- The URI is in **Never inject on**.
- The response isn't HTML, or its CSP has a `sandbox` directive, or it is an Ajax or action
  request. All of these are left alone on purpose.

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

## A popup or layer never opens

- It already opened for this visitor inside its **Show each visitor at most once every** window.
  The time is kept in the browser's local storage under `addi:ov:…`. Clear it, or test in a private
  window. Set the window to 0 while you test.
- Nothing in the group was eligible, or consent held every candidate back. An overlay with nothing
  to show stays closed.
- On exit intent: the pointer has to leave through the top of the window. On touch screens, scroll
  down more than a screen's height, then quickly back up half a screen.
- On Lite, popup, layer and peel placements don't render at all.

## A slot doesn't refresh

- It refreshes only while at least half of it is in view and the tab is showing.
- It shows an AdSense ad. AdSense is never refreshed.
- The group is a slider, or the placement is a popup, layer or peel. Those aren't refreshed.
- It reached its **At most** limit for this page view.
- When the next draw is the ad already showing, the slot looks unchanged. That's expected with a
  group of one.

## Nothing shows on an AMP page

- `craft.addi.ampPlacement()` only prints image, AdSense and Ad Manager ads, and leaves out any ad
  with visitor rules (device, referrer, language, time, frequency cap) or a placement with a device
  rule.
- An image ad needs a known width and height. Set them on the ad, or use an image whose size Craft
  knows.
- `craft.addi.ampHead()` must be in the page's `<head>`.
- An ad with a consent category waits for your page's `<amp-consent>`.

## Country or region rules never match

- With no CDN country header and no geo database, Addi doesn't know the country, and a country
  rule doesn't match. Run `php craft addi/geo/lookup 8.8.8.8` to see what the database says.
- Region rules need a City database. A Country database gives no regions.
- Local and private addresses (`127.0.0.1`, `192.168.…`) are never looked up. Test from a public
  address, or behind a proxy that passes the visitor's address through.

## Report emails don't arrive

- Run `php craft addi/reports/send` and read its output. It sends only what is due: a weekly
  report covers the last full Monday-to-Sunday week, a monthly one the last full month, and each
  is sent once.
- The advertiser needs an email address and a frequency other than **Never**.
- Check Craft's email settings with **Settings → Email → Test**.

## A buyer can't upload their image

- **Volume for buyers' images** isn't set in **Ads → Settings**. The upload page says uploads are
  not set up.
- The image is the wrong size for the package, too large, or not a JPEG, PNG, GIF or WebP. The
  page says which.
- The ad has been approved (enabled). After that the link shows the image but takes no new one.
- The advertiser's report link was rotated. That also ends the upload link. Send a new one with
  **Email the buyer's upload link again** on the ad's edit screen, or choose the image there
  yourself; either way the booking starts when you enable the ad.
