# Planner

Calendar planner webapp with week/month views, event management, and SSO authentication.

Built with PHP, JavaScript, and Tailwind CSS.

## Linked-calendar refresh

Linked calendars refresh automatically at 06:00 and 18:00 server time. The
cron definition is in `cron/linked-calendars.cron`; add its line to the
existing server-user crontab. Do not run `crontab cron/linked-calendars.cron`,
as that replaces unrelated scheduled jobs.

```sh
crontab -e
```

The job runs only on the server, updates each user's linked calendars in place,
and never writes private feed URLs to its log.
