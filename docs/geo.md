---
title: Geo targeting
slug: geo
order: 37
summary: Country and region rules (Pro), the CDN header, the MaxMind database, keeping it up to date, and what happens to the visitor's address.
---

Ads (Pro) can be limited to **countries** (`US`, `GB`) and **regions** (`US-CA`, `DE-BY`,
`GB-ENG`) on their **Targeting** tab. Region codes are ISO 3166-2: the country code, a hyphen,
and the subdivision code.

## Where the answer comes from

1. **Your CDN's country header**, when the request has one. It costs nothing. Cloudflare sends
   `CF-IPCountry`, which is the default. CloudFront sends `CloudFront-Viewer-Country`. Set the
   header name under **Ads → Settings → Pro → Country header**.
2. **A MaxMind database**, when the header is missing, and always for regions. No common CDN header
   carries a region.

The database is only opened when an ad or placement on the page has a country or region rule. A
page without one never touches it.

If neither source knows, the visitor matches no country or region rule, and those ads are left out
for them.

## Getting the database

MaxMind's GeoLite2 databases are free with an account. GeoIP2 (paid) works the same way.

1. Sign up at maxmind.com and make a licence key.
2. Put the account ID and key in environment variables, and enter them under
   **Ads → Settings → Geo database** as `$MAXMIND_ACCOUNT_ID` and `$MAXMIND_LICENSE_KEY`.
3. Download the database:

   ```sh
   php artisan addi:geo:update
   ```

   This writes `storage/addi/GeoLite2-City.mmdb`, which Addi uses when the **Geo database** setting
   is blank. If you set a path, the command writes there instead.

4. Run it weekly from cron. MaxMind updates GeoLite2 twice a week.

   ```
   0 4 * * 1  cd /path/to/site && php artisan addi:geo:update
   ```

`--edition` picks a different database: `GeoLite2-City` (the default), `GeoLite2-Country`,
`GeoIP2-City` or `GeoIP2-Country`. Country databases are smaller but give no regions.

```sh
php artisan addi:geo:update --edition=GeoLite2-Country
```

The download is unpacked in a temporary folder and opened before anything is replaced, so a bad
download never takes the place of a good file. The new file is swapped in with a rename.

You can also point **Geo database** at a file you manage yourself, for instance one that
`geoipupdate` keeps current.

## Checking it

The settings page says which database is loaded and when it was built. From the command line:

```sh
php artisan addi:geo:lookup 81.2.69.160
```

prints the file in use, its type and build date, and the country and region for that address.

## The visitor's address

The address is looked up in memory, for the length of the request, and forgotten. It isn't
written to the database, a log or the cache. Private and reserved addresses (`127.0.0.1`,
`10.…`, `192.168.…`) are never looked up.

Addi uses the address Craft reports for the request. Behind a proxy or load balancer, make sure
Craft's `trustedHosts` and `ipHeaders` are set so that is the visitor's address and not the
proxy's.

## Behind a page cache

Country and region are account rules. With **server delivery** they are decided per visitor, in
the uncached endpoint. With **client delivery** they are decided when the page renders, so a cached
copy carries the answer for whoever it was rendered for. Use server delivery if you rely on them.
See [Targeting](targeting#account-rules-pro).

## On Lite

Country and region rules are Pro. An ad that has them pauses on Lite rather than show everywhere.
The database isn't read on Lite.
