# Gamavis Machine Data Collector

Reads MTConnect data from the Mazak machines at Shubham Flexible Packaging and
forwards it to the PMS server. Runs as a Windows Service on the Thinvent
industrial PC.

```
Mazak adapter -> MTConnect agent -> [ this collector ] -> HTTPS -> PMS ingest -> dashboard
```

## What it guarantees

- **No missed state changes.** It follows MTConnect sequence numbers rather than
  polling for snapshots, so nothing can slip past between reads.
- **No data lost to a network outage.** Everything is written to a local SQLite
  spool first and only deleted once the server has acknowledged it.
- **Recovers by itself.** Agent restarts, buffer overruns, server outages and
  machine power cuts are all handled without anyone touching it.
- **Read-only.** It never writes to a machine. There is no code path that can.

## Install on the industrial PC

1. Install **Node.js 24 LTS or newer** (`node --version` to confirm).
   SQLite comes from Node itself, so there is nothing to compile and no build
   tools are needed.
2. Copy this folder to `C:\gamavis\collector`.
3. From that folder, in a normal prompt:

   ```
   npm install
   npm run build
   copy config.example.json config.json
   ```

4. Edit `config.json` - set `agents[].url` to the agent address and `uplink.apiKey`
   to the key issued for the site.
5. Test it in the foreground first and watch the log:

   ```
   npm start
   ```

   You should see `probe ok`, then a `baseline` line, then regular `sent N records`.
   Press `Ctrl+C` to stop.

6. Install it as a service, **from an Administrator prompt**:

   ```
   npm run install-service
   ```

   It then appears in `services.msc` as **Gamavis Machine Data Collector**, starts
   at boot and restarts on failure.

To remove it: `npm run uninstall-service` (also as Administrator).

## Configuration

| Key | Meaning |
|---|---|
| `site` | Site identifier sent with every batch |
| `collectorId` | Usually the PC name; identifies this collector in logs |
| `agents[]` | One entry per MTConnect agent. One agent can serve several machines - they are discovered from `/probe`. |
| `uplink.url` | The PMS ingest endpoint |
| `uplink.apiKey` | Per-site key. Keep it out of version control. |
| `uplink.batchSize` | Records per POST (500 is a good default) |
| `poll.sampleCount` | Max records fetched per `/sample` call |
| `poll.idleDelayMs` | Pause when the agent has nothing new (1000 = one second) |
| `downsample.*` | Thins continuous samples. Events and conditions are **never** thinned. |
| `spool.retentionHours` | How long undelivered data is kept before it is dropped. 168 = one week. |

### Downsampling

Spindle load and axis positions arrive many times a second and would be gigabytes
a day for no benefit. With the defaults, a numeric sample is stored when it moves
by more than 1% or when a second has passed, whichever comes first.

**Events and conditions are always stored in full** - those are what OEE, downtime
and the alarm Pareto are built from. Set `downsample.enabled` to `false` to keep
raw sample rates during a diagnostic exercise.

## Testing without a machine

Two helpers let the whole chain run on any PC:

```
node tools/mock-agent.mjs 5000      # serves the real Shubham /probe plus a fake machine
node tools/test-sink.mjs 8099       # stands in for the PMS ingest endpoint
```

Point `config.json` at `http://127.0.0.1:5000` and `http://127.0.0.1:8099`, then
`npm start`. Stop the sink with Ctrl+C for a summary of what it received.

## Where things are

| Path | Contents |
|---|---|
| `config.json` | Site configuration (not in version control) |
| `data/spool.db` | Local buffer. Do not delete while the service is running. |
| `logs/collector-YYYY-MM-DD.log` | Daily log, 14 days kept |
| `dist/` | Build output - what the service actually runs |

## Related documents

- `docs/INGEST-API.md` - the server-side contract and database schema
- `docs/OPERATIONS.md` - day-to-day checks and troubleshooting
