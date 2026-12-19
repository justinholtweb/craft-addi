---
title: Selling ads
slug: selling-ads
order: 75
summary: Ad packages sold through Craft Commerce (Pro) — setting up a package, the cart form, what happens when an order completes, the buyer's upload link, approval, and when the booking starts.
---

With Addi Pro and Craft Commerce 5.3+ installed, you can sell ad space at checkout. A buyer adds an
**ad package** to their cart with the link their ad should go to, pays, uploads their image through
a private link, and the ad starts running once you approve it.

Price, tax, discounts and the order itself are Commerce's. Addi books the ad.

## Setting up

1. Under **Ads → Settings → Advertisers and selling ads**, choose the **Volume for buyers' images**.
   Uploads are refused until one is set. Optionally set a folder, the largest upload, and who to
   tell when an image arrives. See [Configuration](configuration#advertisers-and-selling-ads-pro).
2. Make the group bought ads will join, and put it somewhere with a placement, as usual.
3. Under **Ads → Packages → New package**, set:

| Field | |
|---|---|
| **Name** | What the buyer sees in the cart and on the order. |
| **SKU**, **Price** | Commerce's. The price is in your primary store's currency. |
| **Available for purchase** | Commerce's switch. |
| **Group** | The group bought ads join, so they rotate wherever its placements are. Required. |
| **Impressions**, **Clicks** | The booked caps. Blank for no cap. |
| **Days** | How long the ad runs. Blank for open-ended. |
| **Weight** | The bought ad's weight in the group. Default 10. |
| **Image width**, **Image height** | The exact size the buyer's image must be. Blank accepts any size. |
| **Start without review** | Off: the ad waits for you to enable it once the image is in. On: it starts as soon as the buyer uploads it. |

Packages need no shipping and have no stock. Managing them needs the **Manage advertisers and ad
packages** permission. The package page shows a ready-made cart form with its ID filled in.

A package can only be bought while Addi Pro is active. If the licence lapses, packages stop being
available for purchase.

## The cart form

Put this on any page of your site, with the package's ID:

```twig
{% set package = craft.commerce.purchasables.getPurchasableById(12) %}
{% set cart = craft.commerce.carts.cart %}

<form method="post">
    {{ csrfInput() }}
    {{ actionInput('commerce/cart/update-cart') }}
    {{ redirectInput('shop/cart') }}
    {{ hiddenInput('purchasableId', package.id) }}

    <h2>{{ package.title }}</h2>
    <p>{{ package.bookingSummary }} · {{ package.price|currency(cart.currency) }}</p>
    {% if package.creativeSizeLabel %}
        <p>Image: {{ package.creativeSizeLabel }} pixels</p>
    {% endif %}

    <label for="addi-url">Where should the ad link to?</label>
    <input type="url" id="addi-url" name="options[addiUrl]" placeholder="https://" required>

    <label for="addi-start">Start date (optional)</label>
    <input type="date" id="addi-start" name="options[addiStart]" min="{{ now|date('Y-m-d') }}">

    <label for="addi-name">Campaign name (optional)</label>
    <input type="text" id="addi-name" name="options[addiName]" maxlength="200">

    <label for="addi-qty">Quantity</label>
    <input type="number" id="addi-qty" name="qty" value="1" min="1">

    <button type="submit">Add to cart</button>
</form>
```

The line item options:

| Option | |
|---|---|
| `addiUrl` | Required. Where the ad links to. It must start with `http://` or `https://` and contain no quotes, angle brackets, backslashes, backticks or spaces. |
| `addiStart` | Optional, `YYYY-MM-DD`, today or later. Blank starts the booking when the ad is approved. |
| `addiName` | Optional, up to 200 characters. The ad's name. Blank uses "*Package* for *buyer*". |

Commerce refuses to add the line item if any of these is wrong, with the reason as the error.

**Quantity multiplies the caps, not the days.** Two of "10,000 impressions for 30 days" is one ad
with 20,000 impressions for 30 days.

## When the order completes

For each package line on the order, Addi:

1. finds the buyer's advertiser by the order's email address, or makes one, named from the billing
   address's organisation or name;
2. books an **image ad**: the buyer's link, the package's caps times the quantity, its group and
   weight, its image size, and the dates if the buyer chose a start date. The ad is **disabled**
   and marked **awaiting creative**, and its notes name the order;
3. emails the buyer a private link to upload their image, along with their advertiser report link.

This happens once per line item. If Commerce reports the order complete again, nothing new is
booked.

Bought ads are always image ads. Script on your pages is an administrator's privilege in Addi
(code ads need their own permission), and a checkout is no place to hand it out.

## The buyer's upload

The upload link opens a small page where the buyer chooses an image and describes it (the alt
text). The image must be a JPEG, PNG, GIF or WebP no larger than the size limit, and exactly the
package's width and height when it has them. Addi checks the file's contents, not its name, and
stores it under a name of its own in your chosen volume and folder.

The buyer can replace the image as often as they like until the ad is approved. A replacement
deletes the previous image only if Addi stored it for this ad from an earlier upload. An image you
chose for the ad from your asset library is never deleted.

After approval the link still shows the current image, but takes no new one, for good. Addi
records the moment a bought ad is first enabled with its image; disabling the ad later (to pause
or pull it) does not reopen the link, and a buyer's upload can never switch an ad back on.

The link is signed with the advertiser's report key. **Rotate link** on the advertiser's page ends
it, along with their report link. To send the buyer a fresh link (after rotating, or when the
first email went astray), use **Email the buyer's upload link again** in the sidebar of the ad's
edit screen. It shows until the ad is first approved.

You can also skip the buyer: choose an image on the ad's edit screen yourself. That ends the wait
for an upload exactly as the buyer's own upload would, and the booking starts when you enable the
ad.

To use your own design, copy the plugin's `src/templates/_frontend/creative.twig` to
`templates/addi/creative.twig` in your site and edit it. The comment at the top lists the variables
and what the form has to post. The page is sent with `no-store`, `noindex` and `no-referrer`
headers.

## Approval

When the image arrives, the people in **Tell these people when a bought ad's image arrives** get an
email with a link to the ad.

- **Without review** (the default): the ad stays disabled. Check it, then enable it on its edit
  screen. That is the approval.
- **Start without review** on the package: the ad is enabled as soon as the image is in.

If the buyer didn't choose a start date, the booking starts at approval: the start date is set to
that moment and the end date to the package's days after it. If they did choose one, the dates stay as
booked: the ad runs from that date, or from approval if that comes later, and ends on the booked
end date either way.

From then on a bought ad is an ordinary booked ad. It stops when a cap is reached or its end date
passes, and the buyer's report link shows how it's doing. Set the advertiser to receive
[report emails](advertiser-reports) if you want them sent.

## On Lite

Packages, the **Packages** page and the upload link are Pro. On Lite nothing can be bought. Ads
already sold keep running as ordinary ads, with their caps enforced.
