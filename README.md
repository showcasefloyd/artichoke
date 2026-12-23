# Artichoke Comic Book Catalog

A React + TypeScript comic book collection manager with an Express/PHP backend, served via a Docker dev stack.
See [hist/HISTORY.md](hist/HISTORY.md) for background, requirements, and legacy notes.

## Docker Stack

| Service | Port |
|---|---|
| Frontend (webpack-dev-server) | `8093` |
| Backend (Express + PHP) | `3000` |
| MySQL | `3307` |
| Adminer | `8100` |

### Start

```bash
npm run stack:up
```

- App: `http://localhost:8093`
- Adminer: `http://localhost:8100` (user/pass/db: `comicdb`)

The stack starts again by itself after a reboot or a crash. After `npm run stack:down` it stays off until you start it.

### Stop

```bash
npm run stack:down
```

### Backend only (skip webpack)

```bash
docker compose up -d db backend
```

### Reset DB (wipes all data)

```bash
docker compose down -v && docker compose up
```

MySQL data persists in the `db_data` named volume across restarts. Use `-v` only when you want a clean slate.

### Backup DB

```bash
docker compose exec db mysqldump -u root -proot comicdb > comicdb.sql
```

## Dev Commands

| Task | Command |
|---|---|
| Webpack watch (host) | `npm run wp` |
| Production build | `npm run wpprod` |
| PHP tests | `npm run test:php` |

## Tech Stack
- React 18
- TypeScript
- SCSS
- Webpack
- Node.js / Express
- PHP
- MySQL

## Importing from CLZ

[CLZ Comics](https://app.clz.com/comics/) is the master list of the collection. Artichoke is a companion to it.

1. In CLZ, export to CSV with these columns: Series, Issue, Full Title, Variant Description, Publisher, Cover Date, Storage Box, Core ComicID, Core SeriesID.
2. In Artichoke, open **Admin > Import** and choose the file.
3. Check what would change, then click **Import**.

CLZ always wins, but comments, prices and legacy numbers are kept. Comics that are no longer in CLZ move to the `issues_removed` table and come back if they return.

Never commit an export. This repo is public.

## Legacy numbers

**Admin > Legacy** lists the Marvel and DC series from volume 2 on. For each one, enter the legacy number of its #1, or mark it as having none. The catalogue then shows both numbers, like `#10 (legacy #425)`.

These numbers exist only in the database, so back it up before resetting it.

## Future work

- **Fill in the legacy numbers.** Three starting numbers are suggested from CLZ's own data: The Avengers Vol. 3, Fantastic Four Vol. 3 and The Amazing Spider-Man Vol. 2. The rest are still to do.
- **Suggest starting numbers from ComicVine.** Add up the issues in the earlier volumes of a title, and mark the result as a guess until it is approved. This needs a ComicVine API key. `calculate_lgy_number` in the archived [legacy-report](https://github.com/showcasefloyd/legacy-report) repo shows one way to do it.
- **Read a title straight through** by legacy number, across all its volumes.
- **Back up the database on a schedule.**
- **Better missing issue counts.** They now count from #1 to the highest issue owned, because CLZ does not say how long a series ran.
- **Return "not found"** instead of a PHP error for a comic or series that does not exist.
- **Tidy up old branches** and one stash from spring 2026.
