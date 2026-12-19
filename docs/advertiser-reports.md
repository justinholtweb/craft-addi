---
title: Advertiser reports
slug: advertiser-reports
order: 70
summary: Advertisers (Pro), their private report link, and weekly or monthly report emails sent by the Laravel scheduler — what each email covers and how it avoids sending twice.
---

An advertiser (Pro) is whose ads they are. Make one under **Ads → Advertisers**, then choose them
on each of their ads. Every advertiser has a private report link showing their ads' impressions,
clicks and CTR. **Rotate link** makes a new one and stops the old one working.

## Report emails

On the advertiser's page, set **Email reports** to **Weekly** or **Monthly**. Reports go to the
advertiser's email address, which is required once a frequency is set.

- A **weekly** report covers the last full week, Monday to Sunday.
- A **monthly** report covers the last full calendar month.

Days are in your site's time zone, the same as the ledger.

The email lists the period's totals, a line per ad (impressions, clicks and CTR), and the
advertiser's private report link. It's the same link the control panel hands out, so rotating it
also stops the links in emails already sent.

## Sending them

Addi registers the send with Laravel's scheduler, daily at 06:00, so a site that already runs
`php artisan schedule:run` every minute needs nothing more. To run it by hand, or from your own
cron instead:

```sh
php artisan addi:reports:send
```

The command sends every report that's due and prints how many went and how many failed. It exits
with an error when any failed. Each advertiser remembers the last day a sent report covered
(**Last report covered up to …** on their page), so a period is sent once however often the command
runs. Running it hourly is harmless. A report that failed to send is tried again on the next run.

`--today` makes the command act as if it were another day, to check or resend a past period:

```sh
php artisan addi:reports:send --today=2027-01-05
```

A period already recorded as sent isn't sent again.

## Sending one now

**Email the last 30 days now**, on the advertiser's page, sends a report for the last 30 days
straight away. It doesn't count as the scheduled report, so the weekly or monthly one still goes
as usual.

## Who it's from

The email comes from your system email address (**Settings → Email**). Set **Report email sender
name** under **Ads → Settings** to use a different name, such as your ad sales team's.

## The email's templates

Each report is sent as HTML with a plain-text part, from the plugin's own
`_emails/report.twig` and `_emails/report.txt.twig`. They can't be overridden from your site's
templates yet.

## On Lite

Advertisers, report links and report emails are Pro. On Lite the command sends nothing and says so.
