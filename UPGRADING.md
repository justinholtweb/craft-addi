# Upgrading Addi from Craft 5 to Craft 6

Addi 6 is a native Craft 6 plugin. It runs on Laravel and has no dependency on the Yii 2 adapter.
The schema, the project-config keys, the endpoints and the front-end runtime haven't changed, so
your ads, groups, placements, figures, advertisers and cached pages carry over. What changes is
the PHP around them: the namespace, console commands, the control panel, and how rich content is
cleaned.

> **Beta.** Addi 6 is in beta, like Craft 6 itself. Test the upgrade on a copy of your site before
> relying on it in production. Addi 5 remains the stable release for Craft 5.

| | Addi 5.x | Addi 6.x |
| --- | --- | --- |
| Status | Stable | Beta |
| Craft CMS | 5.3+ | 6.0.0-beta.1+ |
| PHP | 8.2+ | 8.5+ |
| Install command | `php craft plugin/install addi` | `php artisan craft:plugin:install addi` |
| Commands | `php craft addi/stats/recount` | `php artisan addi:stats:recount` (old names still work) |
| Config file | `config/addi.php` | `config/craft/addi.php` |
| Selling ad packages (Commerce) | Yes (Pro) | Not yet — see [below](#commerce-ad-packages) |

## Before you start

1. **Be on Addi 5.0.0 or later** while the site is still on Craft 5, with its migrations run.
   Addi 6 won't install over anything older.

   ```bash
   composer require justinholtweb/craft-addi:^5.0.0
   php craft up
   ```

2. **Keep your Craft 5 security key.** Copy the value of `CRAFT_SECURITY_KEY` from your Craft 5
   `.env` and keep it in the Craft 6 `.env` under the same name. Addi 6 signs new tokens with
   `APP_KEY`, and also accepts tokens signed with `CRAFT_SECURITY_KEY`, so impression and click
   links in pages cached before the upgrade keep counting. You can remove it once those pages have
   left your cache.

3. **If you sell ad packages through Commerce**, read [Commerce ad packages](#commerce-ad-packages)
   first. A site that depends on selling should stay on Craft 5 until Commerce for Craft 6 exists.

## Upgrade

Follow Craft's [Craft 6 upgrade guide](https://craftcms.com/docs/6.x/upgrade.html), requiring
Addi 6 in the same step:

```bash
composer require "craftcms/cms:^6.0@beta" "justinholtweb/craft-addi:^6.0.0-beta.2" -W
php artisan craft:up
```

`craft:up` runs Addi's upgrade migration, which renames the ad element class (see below). Drop
the `@beta` flags once Craft 6 and Addi 6 have stable releases.

If you had `config/addi.php`, move it to `config/craft/addi.php`. The keys are the same.

## What carries over

- **Data.** The tables `addi_ads`, `addi_group_ads`, `addi_stats`, `addi_advertisers` and
  `addi_packages` keep their shape and their rows: ads, memberships and weights, daily figures and
  lifetime totals, advertisers and their report keys, packages and bought ads.
- **Project config.** Groups (`addi.groups.*`), placements (`addi.placements.*`) and settings
  (`plugins.addi.settings`) keep their keys.
- **Permissions.** `addi:viewAds`, `addi:manageAds`, `addi:manageCodeAds`, `addi:deleteAds`,
  `addi:viewReports`, `addi:exportReports` and `addi:manageAdvertisers`, with the same nesting.
  Users and groups keep what they had.
- **Endpoints.** `actions/addi/signal/seen`, `actions/addi/serve/slot`, `actions/addi/link/follow`,
  `actions/addi/report/view` and `/ads.txt`, with the same `addiToken` parameter and the same token
  format.
- **The front-end runtime.** `addi.js` and `addi.css` are unchanged, so is the slot markup, and so
  are your CSS overrides.
- **Report links** you've handed to advertisers, and the `templates/addi/report.twig` override.
- **Templates.** `craft.addi.*` and `|addiContent` work as before.

## What changed

### Namespace and element class

Addi's classes moved from `justinholtweb\addi\…` to `JustinHoltWeb\Addi\…`. Craft stores the ad
element's class name in `elements.type` and keys the ad index's source settings by it, so the
upgrade migration renames `justinholtweb\addi\elements\Ad` to `JustinHoltWeb\Addi\Elements\Ad`
in `elements`, `fieldlayouts` and the `elementSources` project-config key. Running it again
changes nothing.

Custom code that referenced Addi's classes needs the new names, for example
`JustinHoltWeb\Addi\Elements\Ad` and `JustinHoltWeb\Addi\Plugin`. Services are container
singletons: `app(\JustinHoltWeb\Addi\Services\Stats::class)` replaces `Plugin::getInstance()->stats`.

### Console commands

Console commands are Artisan commands now:

| Addi 5 | Addi 6 |
| --- | --- |
| `php craft addi/stats/recount` | `php artisan addi:stats:recount` |
| `php craft addi/stats/prune --days=365` | `php artisan addi:stats:prune --days=365` |
| `php craft addi/reports/send --today=…` | `php artisan addi:reports:send --today=…` |
| `php craft addi/geo/update --edition=…` | `php artisan addi:geo:update --edition=…` |
| `php craft addi/geo/lookup <ip>` | `php artisan addi:geo:lookup <ip>` |

The old names still resolve through Craft's `craft` binary. Advertiser report emails are now sent
by Laravel's scheduler, daily at 06:00, so a site running `php artisan schedule:run` every minute
can drop its own cron entry for them.

### Templates: Blade too

Craft 6 renders Blade templates as well as Twig, and Addi's template API works in both:
`$addi->placement('sidebar')`, `$craft->addi()->placement('sidebar')`, and the directives
`@addiPlacement`, `@addiGroup`, `@addiAd`, `@addiContent`, `@addiAmpPlacement`, `@addiAmpHead` and
`@addiRuntime`. Twig also gets an `addi` global alongside `craft.addi`.

### Rich content is cleaned by Symfony's HTML sanitizer

Craft 6 doesn't include HTML Purifier. Rich-content ads are cleaned by Symfony's HTML sanitizer
instead, with the same allowlist (`p`, `br`, `strong`, `b`, `em`, `i`, `u`, `s`, `span` and `div`
with `class`, `a` with `href`, `title`, `target`, `rel` and `class`, `img` with `src`, `alt`,
`width`, `height` and `class`, lists, `small`, `h2`–`h4`, `blockquote`). Scripts, styles, iframes,
forms and event handlers are removed. Existing ads are untouched until they're next saved; markup
that passed Purifier passes the new sanitizer.

### Settings

- The two list settings, **Never inject on** (`excludeUris`) and **Robot user agents**
  (`botUserAgents`), are now stored in project config as one entry per line rather than a list.
  Addi 6 reads both shapes, and so does Addi 5.
- The default geo database path is `storage/addi/GeoLite2-City.mmdb` (it was
  `@storage/addi/GeoLite2-City.mmdb`, the same file on most sites).
- New: **Sidebar label**, **Sidebar icon** and **Custom SVG icon** for the control-panel nav.
  Craft's own Settings → Control Panel Navigation still wins.

### Control panel

The screens are rebuilt on Craft 6's control-panel UI. The ads index is Craft's own element index,
with the same sources, columns, statuses and actions. Ad, group, placement and advertiser screens
are forms with the same fields; delete, rotate-key and send-report are in the Save button's menu.
Reports are the same charts and tables.

The permission "Manage advertisers and ad packages (Pro)" is now labelled "Manage advertisers
(Pro)". Its key, `addi:manageAdvertisers`, is unchanged.

### Commerce ad packages

Addi 5 Pro sells ad packages as Commerce purchasables. There is no Commerce for Craft 6 yet, so
**The Craft 6 beta doesn’t sell ad packages**:

- There's no Packages screen, packages aren't purchasable, and no creative upload links are sent.
- Packages and bought ads are kept untouched: the `addi_packages` table, and each bought ad's
  `packageId`, `orderId`, `lineItemId` and `awaitingCreative`.
- Bought ads keep serving as before. For an ad still waiting for its creative, the buyer's upload
  link no longer works; choose the image on the ad's edit screen yourself.
- Enabling an approved bought ad that has no start date still starts its booking, for the
  package's duration.

Selling comes back in a 6.x release once Commerce for Craft 6 is available.
