# Machine monitoring — server-side deployment

Receives MTConnect data from the Gamavis collector on the Thinvent industrial PC
at the Shubham plant. Additive only: nothing here changes an existing PMS table.

## 1. Create the tables

```
mysql -u <user> -p <database> < Database/iot_machine_data_001.sql
```

Creates `iot_machine`, `iot_event`, `iot_current`, `iot_state`, `iot_batch_log`.
Safe to re-run — every statement is `CREATE TABLE IF NOT EXISTS`.

## 2. Set the ingest key

```
cp application/config/iot.php.sample application/config/iot.php
php -r "echo bin2hex(random_bytes(24));"
```

Put that value in `iot.php` as `$config['ingest_api_key']`, and the **same** value
in the collector's `config.json` as `uplink.apiKey`. `iot.php` is gitignored — it
must never be committed. Use a different key per site.

## 3. Check it

```
curl -s -H "X-Api-Key: <key>" https://pms.shubhampack.in/index.php/api/iot/health
```

Expect `{"ok":true,...}` with a `machines` array (empty until the collector runs)
and a `last24h` summary.

Without the key it must answer `401`. If it answers `200`, stop — the key is not
being read and the endpoint is open.

## 4. Point the collector at it

In the collector's `config.json`:

```json
"uplink": {
  "url": "https://pms.shubhampack.in/index.php/api/iot/ingest",
  "apiKey": "<the same key>"
}
```

Start the collector and watch its log for `sent N records (accepted N, dup 0)`.
Then re-run the health check — `machines` should list the Mazak and `last24h`
should be counting.

## Why `index.php` is in the URL

This host's `.htaccess` has no CodeIgniter rewrite rule, so `/api/iot/ingest`
never reaches the application and returns the hosting platform's 404 page.
Every route in this PMS is reached through `index.php`. Do not add a rewrite
rule to "tidy" the URL - that changes routing for the whole live application.

## What lands where

| Table | Holds | Grows |
|---|---|---|
| `iot_event` | The raw stream, permanent record | Fast — the only table that needs watching |
| `iot_current` | Latest value per item | Fixed, ~118 rows per machine |
| `iot_state` | Derived run/idle/stop intervals | Slow — one row per execution change |
| `iot_machine` | Registry | One row per machine |
| `iot_batch_log` | Ingest audit | One row per batch (~17k/day) |

The dashboard should read `iot_current` and `iot_state`, **not** `iot_event`.
`iot_event` exists so the derived tables can be rebuilt if the logic ever changes.

## Housekeeping

`iot_event` and `iot_batch_log` grow continuously. Once the dashboard is live, add
a monthly cron to archive or trim rows older than the retention the client agrees
— the derived tables carry the history that matters.

## Security

The endpoint only ever receives. There is no code path from here back to a machine,
and the plant opens the connection outbound — no inbound port at the factory.
