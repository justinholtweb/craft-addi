---
title: Ads, groups and placements
slug: usage
order: 30
summary: The three things Addi is made of — what each ad type is for, how groups rotate, where placements put things, refresh — and the Twig and Blade API.
---

> **Craft 6 (beta).** These docs are for Addi 6, the Craft CMS 6 line. Craft 6 is in beta, so use
> caution before running it in production. Addi 5 is the stable release for Craft 5.

## Ads

An ad is a Craft element. It has statuses, search and the trash, and it appears in the ad index
with impressions, clicks and CTR columns.

| Type | For | Who can create it |
|---|---|---|
| **Image** | A banner: an asset, alt text and a link. | Anyone with "Create and edit … ads" |
| **Rich content** | HTML you write. Scripts, event handlers and iframes are removed when you save. Write `{url}` as a link's `href` to use the tracked click link. | Same |
| **Code** | Anything: a network's tag, an affiliate snippet, a custom widget. Written into pages exactly as it is. | Only users with **"Create and edit code ads"** |
| **AdSense** (Pro) | A slot number and a format. Addi writes Google's code. | Same as image |
| **Google Ad Manager** (Pro) | An ad unit path and sizes. Addi writes the GPT code. | Same as image |

### Why code ads have their own permission

A code ad runs script on every page it appears on. A user without the permission can still edit
everything else about a code ad: its name, schedule, groups and consent. They cannot add or change
its code, or its link, because the link is written into the code. They can turn it into another
type, which removes the code.

This is enforced in the element's own validation, so it applies however the ad is saved: through
the control panel, element actions, `craft:resave`, or another plugin.

### Schedule and booking

- **Start** and **End** dates: an ad is *Pending* before its start and *Expired* after its end.
- **Impressions booked** and **Clicks booked** (Pro): the moment either number is reached, the ad
  becomes *Exhausted* and stops serving. Raising the cap puts it back on.
- **Advertiser** (Pro): whose ad it is. This drives their report link.

### Targeting

Each ad can say where and to whom it shows. See [Targeting](targeting).

## Groups

A group is a set of ads that share a slot, and a rule for choosing between them. Groups live in
project config.

| Rotation | |
|---|---|
| **Weighted random** | Each eligible ad's chance is its weight divided by the total weight of the eligible ads. A weight of 0 keeps an ad in the group without serving it. |
| **Ordered** | Shows the first eligible ad in the group's order, so it works as a fallback chain. For example: the sponsor's ad while it's live and consented to, then your house ad. |
| **Slider** (Pro) | Several ads in one slot, one at a time, on a timer. Each slide counts its own impression when it's seen. |
| **Grid** (Pro) | Several ads side by side. |
| **Split test** (Pro) | Weighted random, reported as a test. **Reports → Split tests** names the leader and says whether its lead is more than noise. |

An ad's weight is set per group: on the group's page, or in the **Groups** table on the ad's page.

## Placements

A placement decides where a group (or a single ad) goes. Placements live in project config, so
the same slots exist on staging and production.

| Where | |
|---|---|
| **Manual** | Wherever a template prints `{{ craft.addi.placement('handle') }}` (Twig) or `@addiPlacement('handle')` (Blade): a sidebar, a header slot. |
| **Before content** / **After content** | At the start or end of the article container. |
| **After paragraph** | After paragraph *N*. You can set a minimum article length, and choose to put the ad at the end of shorter articles. |
| **Head code** / **Body-end code** | Code ads written before `</head>` or `</body>`, such as AdSense Auto Ads or an Ad Manager bootstrap. These are not rotated or counted. |
| **Sticky** (Pro) | Pinned to the top, bottom or a bottom corner of the screen. It can be closed. |
| **Popup** (Pro) | A dialog over the page, opened on load, after a delay, at a scroll depth or on exit intent. |
| **Slide-in layer** (Pro) | A panel that slides in at the bottom right, bottom left or bottom centre, opened the same ways. |
| **Page peel** (Pro) | A folded corner at the top right or top left that opens into the ad when the visitor points at it, taps it or tabs to it. |

The content placements find the article by the content-container selector (in settings, or set
per placement). It's more reliable to pass the article through the filter in the template:

```twig
{{ entry.body|addiContent }}
```

```blade
@addiContent($entry->body)
```

Content placements are then applied to exactly that HTML, and Addi doesn't search the page for
them.

### Refresh

A placement (Pro) can show a new ad on a timer: **Show a new ad every** *N* seconds, from 30 to
3,600, and **At most** *M* times per page view (0 for no limit). The slot only refreshes while at
least half of it is in view and the browser tab is showing. Each refresh is a new draw from the
same candidates, preferring ads that aren't on screen already. A newly drawn ad counts its own
impression on the usual rule.

- **AdSense is never refreshed.** Google's policies don't allow it. A slot showing an AdSense ad
  stops refreshing, and AdSense ads are left out of later draws.
- **Google Ad Manager** refreshes through GPT's own `refresh()`, which is how Ad Manager expects
  it, and counts a new impression.
- When the draw lands on the same house ad that is already showing, nothing changes and nothing
  is counted.
- Slider groups already change on their own timer and are not refreshed. Popups, layers and peels
  aren't refreshed either.

On Lite the setting is ignored and the slot simply doesn't refresh.

A placement can point at one ad rather than a group. An ad exists only in the environment it was
made in, though, so for placements that deploy between environments, point at a group.

## Twig and Blade

```twig
{{ craft.addi.placement('sidebar') }}   {# a placement's slot #}
{{ addi.group('sponsors') }}            {# a group's slot, no placement (the addi global) #}
{{ craft.addi.ad('spring-sale') }}      {# one ad's slot #}

{{ entry.body|addiContent }}            {# content placements, applied here #}

{% for ad in craft.addi.ads({ type: 'image' }).all() %}
    <a href="{{ craft.addi.clickUrl(ad) }}">{{ ad.title }}</a>
{% endfor %}

{{ craft.addi.runtime({ nonce: myCspNonce }) }}   {# only when automatic placements are off #}

{# AMP templates (Pro) #}
{{ craft.addi.ampHead() }}                 {# in <head>: the amp-ad and amp-analytics scripts #}
{{ craft.addi.ampPlacement('sidebar') }}   {# a placement as AMP markup #}
{{ craft.addi.ampGroup('sponsors') }}      {# a group as AMP markup #}
```

The same API in Blade, through the `$addi` global, `$craft->addi()`, or directives:

```blade
{{ $addi->placement('sidebar') }}
{{ $craft->addi()->group('sponsors') }}

@addiPlacement('sidebar')
@addiGroup('sponsors')
@addiAd('spring-sale')
@addiContent($entry->body)
@addiRuntime
@addiAmpHead
@addiAmpPlacement('sidebar')
```

Every method that prints an ad prints a **slot**: the cache-safe markup the runtime chooses from.
None of them prints a pre-chosen ad. See [Delivery and tracking](delivery-and-tracking). The AMP
methods are the exception: AMP pages run no page script, so the ad is drawn when the page renders,
visitor rules can't be checked (ads with any are left out), and consent uses AMP's own
`data-block-on-consent`. Automatic placements leave AMP pages alone.
