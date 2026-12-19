---
title: Consent
slug: consent
order: 50
summary: Per-ad consent categories, the five consent sources (Toss, TCF, a cookie, your own script, none), and why a visitor who has not consented sees a house ad rather than a hole.
---

> **Craft 6 (beta).** These docs are for Addi 6, the Craft CMS 6 line. Craft 6 is in beta, so use
> caution before running it in production. Addi 5 is the stable release for Craft 5.

## Per ad

Every ad has a **Needs consent** category:

- **Not needed**: house ads, where your image or HTML comes from your own site and sets nothing.
  This is the default for image and rich-content ads.
- **Marketing**: the default for code, AdSense and Ad Manager ads, which call a network and
  usually set cookies.
- **Analytics** or **Preferences**, if that describes the ad better.

## What happens before consent

The runtime holds back any ad whose category hasn't been granted. The rotation then picks from
what is left. With an ordered group of *sponsor's network ad → your house ad*:

- a visitor who has consented sees the network ad,
- one who hasn't sees your house ad.

**Unknown is not "no".** Consent platforms load asynchronously. While the answer is still unknown,
a slot whose best ad needs consent waits for up to 2.5 seconds. After that it settles on the best
ad that needs none. If consent arrives later, slots still waiting are filled. A slot already filled
keeps its ad.

The visitor's answer is only ever read in their browser. It is never written into a page, because
a cached page would then carry one visitor's answer to everyone.

## Where consent comes from

| Setting | |
|---|---|
| **Automatic** (default) | Toss if it's installed and its consent kit is on. Otherwise consent isn't needed. |
| **Toss** | The family consent manager, when its Craft 6 version is installed. Addi listens through `Toss.onConsent()` or the `toss:consent` event. |
| **IAB TCF v2** | Any TCF consent platform (`__tcfapi`). Purpose 1 grants the categories. A visitor to whom GDPR doesn't apply is treated as granted. |
| **A cookie** | Set by your banner (CookieYes, Cookiebot, Complianz…). Name the cookie, and optionally a value it must contain, such as `advertisement:yes`. |
| **My own script** | Call `Addi.grant('marketing')` / `Addi.deny('marketing')`, or dispatch `addi:consent` with `{ marketing: true }`. |
| **Nobody** | Every ad shows. |

Whatever the setting, the manual API and the `addi:consent` event always work, so your own code
can always have the last word:

```js
document.dispatchEvent(new CustomEvent('addi:consent', { detail: { marketing: true } }));
```

## Head and body-end code

Code placements in `<head>` or before `</body>` follow the same rule. Code that needs consent is
written as an inert `<template>` and run when consent is granted. Code that needs none is written
straight in.
