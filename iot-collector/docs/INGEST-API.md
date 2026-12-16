# Ingest API contract

The collector is the only client. Implement this on the PMS server (PHP/CodeIgniter
on the current Hostinger hosting, or Node on a VPS - the collector does not care).

## Endpoint

```
POST https://pms.shubhampack.in/index.php/api/iot/ingest
```

`index.php` is in the path deliberately. The PMS `.htaccess` on this host has no
CodeIgniter rewrite rule, so `/api/iot/ingest` is served by the hosting platform
and returns its own 404 page - the request never reaches the application. Every
route in this app is reached the same way. Do not "fix" this by adding a rewrite
rule to `.htaccess`: that changes URL handling for the whole live PMS.

The health check is the same shape:

```
GET https://pms.shubhampack.in/index.php/api/iot/health
```

### Request headers

| Header | Value |
|---|---|
| `Content-Type` | `application/json` |
| `Content-Encoding` | `gzip` (when `uplink.gzip` is true - it is by default) |
| `X-Api-Key` | the key issued for this site |
| `X-Collector-Id` | the collector's machine name, e.g. `THINVENT-PC` |

### Request body

```json
{
  "site": "shubham-faridabad",
  "collectorId": "THINVENT-PC",
  "collectorVersion": "1.0.0",
  "batchId": "0b8f...-uuid",
  "sentAt": "2026-12-16T08:14:02.311Z",
  "records": [
    {
      "deviceUuid": "M8013EW237N",
      "deviceName": "VMC-01",
      "instanceId": "1797404714",
      "seq": 128441,
      "ts": "2026-12-16T08:14:01.922Z",
      "itemId": "exec",
      "name": "execution",
      "category": "EVENT",
      "type": "EXECUTION",
      "subType": null,
      "component": "Controller:controller/Path:path",
      "units": null,
      "value": "ACTIVE",
      "nativeCode": null,
      "nativeSeverity": null
    }
  ]
}
```

`value` is **always a string**. Parse numerics server-side using `category`/`units`;
a value may legitimately be `UNAVAILABLE` on any item at any time.

### Response

`200` with:

```json
{ "ok": true, "accepted": 498, "duplicates": 2 }
```

Any non-2xx leaves the batch in the collector's local spool and it is retried with
exponential backoff. **Never return 200 for a batch you did not store** - that is the
one thing that loses data.

## Idempotency - required

The collector retries on timeout, so the same batch can arrive twice. Enforce a
unique key on:

```
(device_uuid, instance_id, seq, item_id)
```

and treat a clash as a duplicate, not an error.

`instanceId` must be part of the key: when the MTConnect agent restarts it resets
its sequence numbers to zero, so `seq` alone is not unique over time.

## Suggested MySQL schema (Option A - existing Hostinger hosting)

```sql
CREATE TABLE iot_machines (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  device_uuid   VARCHAR(64)  NOT NULL UNIQUE,
  device_name   VARCHAR(128) NOT NULL,
  display_name  VARCHAR(128) NULL,
  created_at    DATETIME     NOT NULL
);

CREATE TABLE iot_events (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  machine_id  INT          NOT NULL,
  instance_id VARCHAR(32)  NOT NULL,
  seq         BIGINT       NOT NULL,
  ts          DATETIME(3)  NOT NULL,
  item_id     VARCHAR(64)  NOT NULL,
  category    ENUM('EVENT','SAMPLE','CONDITION') NOT NULL,
  type        VARCHAR(64)  NOT NULL,
  sub_type    VARCHAR(32)  NULL,
  value_text  VARCHAR(255) NULL,
  value_num   DOUBLE       NULL,
  native_code VARCHAR(32)  NULL,
  UNIQUE KEY uq_record (machine_id, instance_id, seq, item_id),
  KEY idx_machine_ts (machine_id, ts),
  KEY idx_type_ts (machine_id, type, ts),
  CONSTRAINT fk_events_machine FOREIGN KEY (machine_id) REFERENCES iot_machines(id)
);

-- Derived by the aggregation job; this is what the dashboard reads.
CREATE TABLE iot_states (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  machine_id  INT         NOT NULL,
  state       VARCHAR(32) NOT NULL,   -- ACTIVE / READY / STOPPED / UNAVAILABLE
  mode        VARCHAR(32) NULL,       -- AUTOMATIC / MANUAL / MDI
  started_at  DATETIME(3) NOT NULL,
  ended_at    DATETIME(3) NULL,
  seconds     INT         NULL,
  reason_code VARCHAR(32) NULL,       -- filled in from the operator screen
  KEY idx_machine_started (machine_id, started_at)
);
```

Use `INSERT ... ON DUPLICATE KEY UPDATE id=id` for a cheap idempotent insert.

## Security

- Reject any request without a valid `X-Api-Key`, and use a different key per site.
- Serve over HTTPS only.
- Rate-limit by API key. A healthy collector sends roughly one batch every 5 seconds.
- The endpoint only ever accepts data. It must never send anything back to the plant.
