---
title: Popups, layers and peels
slug: popups-and-layers
order: 32
summary: Pro placements drawn over the page — what opens them, how often a visitor sees one, closing, and why nothing is counted until one opens.
---

Three placement types (Pro) put an ad over the page rather than in it. Make one under
**Ads → Placements → New placement** and point it at a group or an ad, like any other placement.
They are added before `</body>` automatically. You don't print them in a template.

| Type | What the visitor sees |
|---|---|
| **Popup** | A dialog in the middle of the screen over a dimmed page. |
| **Slide-in layer** | A panel that slides in at the bottom right, bottom left or bottom centre. The page stays usable behind it. |
| **Page peel** | A folded corner at the top right or top left. Pointing at it, tapping it or tabbing to it opens the ad. |

## What opens a popup or layer

| Opens | |
|---|---|
| **On load** | As soon as the runtime starts. |
| **After a delay** | After *N* seconds (0 to 600). The default is 5. |
| **At a scroll depth** | When the visitor has scrolled *N* percent of the page. The default is 50. |
| **On exit intent** | When the pointer leaves through the top of the window, towards the tabs or the address bar. Touch screens have no pointer, so there it opens when the visitor has read more than a screen's height down and then scrolls quickly back up by half a screen. |

A page peel has no trigger setting. Its corner is always on the page, and reaching for it opens it.

## How often

**Show each visitor at most once every** *N* hours (default 24, up to a year). The time it last
opened is kept in the visitor's own browser storage, under one key per placement, and is never
sent anywhere. It isn't a cookie. Set 0 to open it on every page view.

If the browser refuses storage (some private modes do), the overlay may open again on the next
page. That's the lesser harm compared with keeping a list anywhere else.

## Closing

- Every overlay has a close button.
- **Esc** closes it.
- Clicking the dimmed page around a popup closes it.
- Focus moves to a popup's close button when it opens, and goes back where it was when it closes.
- A popup is marked as a modal dialog for screen readers. A layer and a peel are marked as
  complementary content.

## Counting

Nothing is chosen, drawn or counted until the overlay opens. A visitor who leaves before the delay
runs out, or never scrolls far enough, costs no impression and loads no network script. Once it
opens, the slot fills the same way as any other: visitor rules, consent and rotation apply, and the
impression is reported on your usual rule (in view for a second, or on render).

If nothing is eligible when it opens (every candidate held back by consent or rules), it stays
closed.

Overlays aren't refreshed on a timer.

## Styling

The runtime stylesheet gives each type a working default. Restyle them with the classes Addi
writes:

- `.addi-overlay` on all three, with `.addi-overlay--open` while a popup or layer is open,
- `.addi-popup`, and `.addi-popup > .addi-items` for the dialog box,
- `.addi-layer` and `.addi-layer--bottom-right`, `--bottom-left` or `--bottom`,
- `.addi-peel`, `.addi-peel--top-right` or `--top-left`, `.addi-peel__corner`, and
  `.addi-peel--open` while open,
- `.addi-close` for the close button.

A placement's own CSS class is added as well.

## On Lite

Popup, layer and peel placements don't render on Lite. They come back as they were when Pro
returns.
