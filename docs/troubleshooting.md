---
title: Troubleshooting
slug: troubleshooting
order: 90
summary: The slot is empty, a content placement does not appear, impressions are not counting, the ad shows to admins but not visitors, and CSP errors.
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
