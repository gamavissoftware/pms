# Operations

## Is it working?

Open the latest file in `logs\`. A healthy collector writes a heartbeat every minute:

```
heartbeat  0 queued | THINVENT-AGENT: read 48213, kept 9044, gaps 0, errors 0
```

| Field | Healthy | Not healthy |
|---|---|---|
| `queued` | 0, or briefly a few hundred | Climbing steadily - the server is unreachable |
| `read` | Rising | Static while the machine is running - the agent has stopped publishing |
| `gaps` | 0 | Rising - see "Data gaps" below |
| `errors` | 0 | Rising - see the error lines above the heartbeat |

## The device UUID problem

The agent at Shubham currently reports:

```xml
<Device id="d1" name="Mazak" uuid=" ">
```

The UUID is a single space. The collector falls back to the serial number
(`M8013EW237N`) so records are still attributable, and logs a warning at startup.

**This must be fixed in the agent configuration before the second machine is
added**, otherwise the two machines cannot be told apart. The agent runs on the
Thinvent PC, so this is a local config edit - no Mazak involvement.

Set a distinct `uuid` and a meaningful `name` per device:

| | Device 1 | Device 2 |
|---|---|---|
| `name` | `VMC-01` | `VMC-02` |
| `uuid` | `M8013EW237N` | *(that machine's serial)* |

Using the machine serial as the UUID is the cleanest choice: unique, permanent and
already stamped on the machine.

After changing it, restart the agent. The collector detects the new `instanceId`,
re-baselines automatically and carries on - nothing to do on this side.

## Data gaps

A gap is recorded when the collector could not follow the sequence chain:

```
WARN  agent buffer rolled past sequence 128441 - data gap. Re-baselining.
```

This means the collector was stopped or unreachable for longer than the agent's
buffer holds (131072 records, typically some hours). The lost period cannot be
recovered - MTConnect keeps nothing on disk. The collector re-baselines and
continues.

```
WARN  agent restarted (instance A -> B) - sequences reset. Re-baselining.
```

This is normal after a machine or agent restart and is not a fault.

## The server is unreachable

Nothing is lost. Data accumulates in `data\spool.db` and uploads when the link
returns. The log shows the retry schedule backing off to a maximum of five minutes.

The spool holds **one week** of undelivered data by default (`spool.retentionHours`).
Beyond that the oldest rows are dropped and the log says so with an `ERROR` line.

## Common problems

| Symptom | Cause and fix |
|---|---|
| `poll failed: fetch failed` | The agent is not reachable. Check it in a browser: `http://<agent>:5000/probe` |
| `probe did not return an MTConnectDevices document` | Something other than an MTConnect agent is on that port |
| `send failed (401)` | Wrong or missing `uplink.apiKey` |
| `send failed (413)` | Batch too large for the server. Lower `uplink.batchSize`. |
| `queued` climbing, no error | The server is returning 200 but slowly. Check server load. |
| Service will not start | Run `npm start` by hand from the folder - the error prints to the console |
| `npm install` fails on `better-sqlite3` | You are on an old copy. This project has no native dependencies; SQLite comes from Node. Take the current `iot-collector` folder and delete `node_modules` before reinstalling. |
| `'tsc' is not recognized` | `npm install` did not finish. Fix that error first; the build cannot run until it does. |
| Everything reads `UNAVAILABLE` | The agent is running but its adapter is not connected to the machine |

## Routine checks

**Weekly** - open the latest log, confirm `gaps 0` and `errors 0`, and that `queued`
returns to 0.

**After any power cut** - confirm the service came back: `services.msc`, look for
**Gamavis Machine Data Collector** in state *Running*. If it is not, the BIOS
auto-power-on or the service startup type needs attention.

**Before adding a machine** - fix the device UUIDs first (above).

## Upgrading

```
npm run uninstall-service      (Administrator)
...replace the files, keep config.json and data\...
npm install && npm run build
npm run install-service        (Administrator)
```

The spool survives the upgrade, so anything not yet delivered is sent afterwards.
