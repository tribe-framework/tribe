# tribe

AI: read [AGENTS.md](AGENTS.md) first.

Tribe is the Docker stack that runs a Tribe project. It hosts the API, the Junction admin, the frontend builds and the services the frontend can use: search, real-time messaging, file processing and scheduled jobs.

This README describes what the stack provides and how the other repositories fit into it. Each repository's own README documents its code and is not repeated here.

## Repositories

| Repository                                                    | Role                                                                               | Where it runs in this stack                                                           |
| ------------------------------------------------------------- | ---------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------- |
| [tribe](https://github.com/tribe-framework/tribe)             | Docker Compose files, Caddy configs and helper scripts                             | This repository                                                                       |
| [tribe-core](https://github.com/tribe-framework/tribe-core)   | PHP library for the API, uploads, search sync, transcription and Centrifugo tokens | The `tribeframework/tribe-core` image runs `php_tribe`, `php_junction` and `php_dist` |
| [junction](https://github.com/tribe-framework/junction)       | Admin UI for content, blueprints, files and deploys                                | Built into `applications/junction/dist` and served on `JUNCTION_PORT`                 |
| [types.json](https://github.com/tribe-framework/types.json)   | Blueprint format that defines types (Tracks) and fields (Modules)                  | Junction stores blueprints in the database, and `junction-init.json` is the default   |
| [ember-tribe](https://github.com/tribe-framework/ember-tribe) | Ember addon for frontends that read and write through the API                      | Apps live in `applications/<name>` and deploy to `dist` or `dist-php`                 |

The data flow is: a `types.json` blueprint defines the types, Junction edits the content, tribe-core stores it in MySQL and serves it as JSON:API, and an ember-tribe app reads it through `TRIBE_API_URL`.

## Services

Host ports are offsets from `TRIBE_PORT` (default `12000`). Ports on `BIND_ADDRESS` are meant for the web through vhost. Ports on `ADMIN_BIND_ADDRESS` are for admins and stay private.

| Service            | Default port  | Bind                                  | Used for                                                                                                                  |
| ------------------ | ------------- | ------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| `caddy_tribe`      | 12000         | `BIND_ADDRESS`                        | API (`/api.php`), uploads (`/uploads.php`, `/uploads/*`), Centrifugo tokens (`/socket.php`), custom PHP (`/custom/*.php`) |
| `caddy_phpmyadmin` | 12001         | `BIND_ADDRESS`                        | phpMyAdmin                                                                                                                |
| `caddy_junction`   | 12002         | `BIND_ADDRESS`                        | Junction admin                                                                                                            |
| `caddy_dist`       | 12003         | `BIND_ADDRESS`                        | Frontend from `uploads/sites/dist`, PHP or static                                                                         |
| `caddy_php_dist`   | 12004         | `BIND_ADDRESS`                        | Frontend from `uploads/sites/dist-php`, PHP or static                                                                     |
| `plausible`        | 12005         | `BIND_ADDRESS`                        | Analytics (Loom only, off by default)                                                                                     |
| `typesense`        | 12006         | `ADMIN_BIND_ADDRESS`                  | Search index behind `/search.php` and `/api.php/search`                                                                   |
| `cronicle`         | 12007         | `ADMIN_BIND_ADDRESS`                  | Scheduled jobs. Off by default, see below.                                                                                |
| `centrifugo`       | 12008, 12009  | `BIND_ADDRESS`, `ADMIN_BIND_ADDRESS`  | WebSocket connections, and the server API with the admin UI. Off by default, see below.                                  |
| `search_indexer`   | none          | none                                  | Keeps the search index in step with the database, `uploads/` and `applications/`. Each Thread runs its own.                |
| `tika`             | internal 9998 | none, or `ADMIN_BIND_ADDRESS` on Loom | Text and OCR extraction from uploaded files                                                                               |
| `mysql`            | internal 3306 | none, or `ADMIN_BIND_ADDRESS` on Loom | Database                                                                                                                  |

Run `node portmap` to list the ports of the running containers.

Centrifugo and Cronicle are off by default. Each runs only while `docker-compose.yml` includes its compose file: `config/centrifugo/docker-compose.centrifugo.yml` or `config/cronicle/docker-compose.cronicle.yml`. To switch one on, uncomment its line and run `docker compose up -d`. To switch one off, run `docker compose rm --stop --force centrifugo` or `docker compose rm --stop --force cronicle`, then comment its line out. In a Loom, run `sudo node loomd centrifugo on|off [thread]` or `sudo node loomd cronicle on|off [thread]`, or use Junction → Threads. While Centrifugo is off, `socket.php` answers `503`.

Plausible runs only in a Loom, while `docker-compose.yml` includes `config/plausible/docker-compose.plausible.yml` after `config/docker-compose.loom.yml`. It is off by default. Switch it with `sudo node loomd plausible on|off`.

## Using the stack from an EmberJS frontend

| Feature          | How the frontend uses it                                                                                                                                                                                                                            | Details                                   |
| ---------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------- |
| Content          | EmberData models over JSON:API at `TRIBE_API_URL`, authenticated with `TRIBE_API_KEY`                                                                                                                                                               | ember-tribe README                        |
| Search           | `GET /api.php/search?q=&type=` returns ranked results with `search_highlights`. `GET /search.php?q=` returns public results grouped into `records` and `files`. With a Junction session it also returns private results and an `applications` group. | tribe-core README, Search Endpoint        |
| Uploads          | `POST /uploads.php`. Images get `xs` to `xl` variants, videos are converted to HLS, and office documents get a first-page thumbnail. `/uploads/*` is served with `Access-Control-Allow-Origin: *`, and `.html` uploads can be framed by any origin. | tribe-core README, Uploads Class          |
| File fields      | Junction's `single-file`, `csv-file`, `html-file` and `md-file` fields store one file object. ember-tribe renders the last three with `CsvFile`, `HtmlFile` and `MdFile`.                                                                           | ember-tribe README, Rendering File Fields |
| Text extraction  | With `TRANSCRIBE_FILE_RECORDS=true`, Tika extracts text from each uploaded `file_record`, with OCR for English and Hindi, into its `transcription` field.                                                                                           | tribe-core README                         |
| Real-time        | Centrifugo channels through the `realtime` service and the `subscribe` modifier                                                                                                                                                                     | ember-tribe README, Real-time Messaging   |
| Custom endpoints | PHP files in `applications/custom/` are served at `/custom/*.php`. Composer packages go in `applications/custom/composer.json`.                                                                                                                     | tribe-core README                         |
| Scheduled jobs   | Cronicle runs jobs on a schedule, for example a job that calls a `/custom/*.php` endpoint                                                                                                                                                           | Cronicle UI on `CRONICLE_PORT`            |
| Analytics        | Plausible at `PLAUSIBLE_BASE_URL` on Loom installs                                                                                                                                                                                                  | Plausible docs                            |

### Deploy targets

After `vite build`, upload `dist/` in Junction → Dist Uploads. Junction shows one tab for each target whose URL is set in `.env`, labelled with its domain.

| Target     | Served from                                 | Shown in Junction when |
| ---------- | ------------------------------------------- | ---------------------- |
| `dist`     | `uploads/sites/dist` on `DIST_PORT`         | `DIST_URL` is set      |
| `dist-php` | `uploads/sites/dist-php` on `DIST_PHP_PORT` | `DIST_PHP_URL` is set  |

Both targets work the same way. The uploaded files decide how the site is served:

- With `index.php`, for example after `node php-dist`, the site runs on PHP and unknown paths load `index.php`. If the site also has a `composer.json`, `php_dist` runs `composer install` after the deploy.
- Without `index.php`, unknown paths load `index.html`, and Composer does not run.

These targets do not serve `/uploads/*`. Link uploaded files with `TRIBE_API_URL`.

## Setup

1. Generate `.env` at https://tribe-framework.org/env.
2. Run `docker compose up -d`.
3. Create an Ember app in `applications/<name>` with `config/ember/ember-init.sh`.

`docker-compose.yml` includes `config/docker-compose.tribe.yml`. For a multi-tenant server, also include `config/docker-compose.loom.yml` for the shared services and use `node loomd` to provision Threads from `config/docker-compose.thread.yml`: `sudo node loomd install` once, then `sudo node loomd create <name>`, and `sudo node loomd start|stop|restart <thread>`. `node vhost` creates the nginx sites and certificates for the public URLs in `.env`. The full steps are at https://tribe-framework.org.

## License

This project is licensed under the [GNU GPL v3 License](LICENSE.md).

## Support

- Documentation: https://tribe-framework.org