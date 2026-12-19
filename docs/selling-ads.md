---
title: Selling ads
slug: selling-ads
order: 75
summary: Ad packages through Craft Commerce are part of Addi 5 (Craft 5) and come to Addi 6 once Commerce supports Craft 6.
---

# Selling ads

Addi 5 for Craft 5 sells ad packages through Craft Commerce: a package is a Commerce purchasable,
a completed order books an ad for the buyer, the buyer uploads the image through a private link,
and you approve it before it runs.

**Addi 6 does not sell packages yet**, because there is no Craft Commerce for Craft 6 to build
on. Craft 6 is itself in beta; use caution in production.

What carries over from a Craft 5 site that sold packages:

- Ads already bought keep running with their booked caps, dates and advertiser, and their reports
  keep counting.
- The package table and each bought ad's order details stay in the database, untouched, ready for
  when selling returns.
- Enabling a bought ad that was still waiting for approval starts its booking, as it did on
  Craft 5.

Until then, book campaigns by hand: create the ad, choose the advertiser on its
**Schedule & booking** tab, and set its caps and dates.
