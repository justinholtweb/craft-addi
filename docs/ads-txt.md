---
title: ads.txt
slug: ads-txt
order: 60
summary: Serving /ads.txt from project config, the automatic AdSense line, validation, and the static-file trap.
---

> **Craft 6 (beta).** These docs are for Addi 6, the Craft CMS 6 line. Craft 6 is in beta, so use
> caution before running it in production. Addi 5 is the stable release for Craft 5.

Turn on **Serve /ads.txt** in the settings and enter the file's contents, one seller per line:

```
google.com, pub-1234567890123456, DIRECT, f08c47fec0942fa0
example-exchange.com, 98765, RESELLER
contact=ads@example.com
```

- The content lives in project config with the rest of the settings, so staging and production
  serve the same file.
- With **Add the AdSense line automatically** on (the default), Addi adds the `google.com` line
  for your AdSense publisher ID unless the file already lists it.
- The settings screen flags lines that aren't valid records, comments or variables
  (`contact=`, `subdomain=`, `ownerdomain=`, `managerdomain=`, `inventorypartnerdomain=`).
- The file is served as `text/plain` and may be cached for an hour.

Addi serves the file at `/ads.txt` on each host, so a site with a base path (`example.com/fr/`)
still serves it at the host's root.

**A real `ads.txt` in your web root (`public/`) wins.** The web server answers with the real file before Craft
is ever asked. The settings screen warns you when one exists.
