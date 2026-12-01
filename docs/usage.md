---
title: Ads, groups and placements
slug: usage
order: 30
summary: The three things Addi is made of — what each ad type is for, how groups rotate, where placements put things — and the Twig API.
---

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
the control panel, element actions, `resave`, GraphQL or another plugin.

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

An ad's weight is set per group: on the group's page, or on the ad's **Groups** tab.

## Placements

A placement decides where a group (or a single ad) goes. Placements live in project config, so
the same slots exist on staging and production.

| Where | |
|---|---|
| **Manual** | Wherever a template prints `{{ craft.addi.placement('handle') }}`: a sidebar, a header slot. |
| **Before content** / **After content** | At the start or end of the article container. |
| **After paragraph** | After paragraph *N*. You can set a minimum article length, and choose to put the ad at the end of shorter articles. |
| **Head code** / **Body-end code** | Code ads written before `</head>` or `</body>`, such as AdSense Auto Ads or an Ad Manager bootstrap. These are not rotated or counted. |
| **Sticky** (Pro) | Pinned to the top, bottom or a bottom corner of the screen. It can be closed. |

The content placements find the article by the content-container selector (in settings, or set
per placement). It's more reliable to pass the article through the filter in the template:

```twig
{{ entry.body|addiContent }}
```

Content placements are then applied to exactly that HTML, and Addi doesn't search the page for
them.

A placement can point at one ad rather than a group. An ad exists only in the environment it was
made in, though, so for placements that deploy between environments, point at a group.

## Twig

```twig
{{ craft.addi.placement('sidebar') }}   {# a placement's slot #}
{{ craft.addi.group('sponsors') }}      {# a group's slot, no placement #}
{{ craft.addi.ad('spring-sale') }}      {# one ad's slot #}

{{ entry.body|addiContent }}            {# content placements, applied here #}

{% for ad in craft.addi.ads().type('image').all() %}
    <a href="{{ craft.addi.clickUrl(ad) }}">{{ ad.title }}</a>
{% endfor %}

{{ craft.addi.runtime({ nonce: myCspNonce }) }}   {# only when automatic placements are off #}
```

Every method that prints an ad prints a **slot**: the cache-safe markup the runtime chooses from.
None of them prints a pre-chosen ad. See [Delivery and tracking](delivery-and-tracking).
