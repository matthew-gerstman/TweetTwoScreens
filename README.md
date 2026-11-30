TweetTwoScreens
===============

A two-screen event wall: a public display that rotates posts ranked by engagement, and a separate operator panel (`/monitor`) where a human approves, pushes, or removes posts and manages author allow/blocklists and word filters.

The original 2012 version ran at Dance Marathon at UF (see [History](#history) below). This rewrite is the modernized, containerized, **demo-mode** edition: the feed is a bundled set of sample posts — no social-network API, no API keys, no runtime network calls.

## Running

```bash
docker compose up --build
```

- Public wall: <http://localhost:8080/>
- Operator panel: <http://localhost:8080/monitor>

On startup the app container seeds the demo fixture set (`database/seed/demo.php`) into MySQL 8. Seeding is idempotent — restarting the stack neither duplicates rows nor resets moderation actions you took in the monitor.

Demo avatars and images ship as local files under `public/assets/demo/`; the wall renders fully offline.

## ⚠️ The `/monitor` panel is unauthenticated — local use only

There is **no login of any kind** on the operator panel. Anyone who can reach `/monitor` can approve, remove, or blocklist content and edit what the wall displays. This is a deliberate design decision inherited from the original app (the 2012 panel had no authentication either); the demo app is meant to run on the operator's own machine only.

- Keep it bound to `localhost`. Do not expose the container port to a shared network, tunnel, or public host.
- If you ever deploy this beyond your own machine, **add authentication first**.

## Development

```bash
composer install
composer test    # PHPUnit — requires a reachable MySQL/MariaDB (defaults: 127.0.0.1, db/user/pass tweettwoscreens)
```

The test suite reloads `database/db.sql` fresh for each test, so any MySQL 8-compatible server (or the compose `db` service) works. To run tests against the compose database:

```bash
docker compose exec app composer test
```

## History

This was my senior project at the University of Florida and was actually used by [Dance Marathon at the University of Florida](http://floridadm.org) during their event. It was my first foray into a php framework (Codeigniter). One of the biggest mistakes I made on this app is that all of the pages are rendered in php and then basically rerendered in javascript. This could have been better done as RESTful app but I was not experienced enough at the time to do that.

The original version pulled tweets from the Twitter v1.x APIs — both retired — and ran on CodeIgniter 3.0-dev with MyISAM tables. The rewrite replaces all of it: Slim 4 + Twig on PHP 8.3, InnoDB with real foreign keys, and a bundled demo feed in place of the dead API. You can see a demo of the original admin panel [here](http://apps.mattgerstman.com/TweetTwoScreens/monitor) and the visualizer [here](http://apps.mattgerstman.com/TweetTwoScreens/).
