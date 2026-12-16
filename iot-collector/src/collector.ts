import { log } from './logger.js';
import { fetchCurrent, fetchProbe, fetchSample } from './mtconnect.js';
import type { AgentConfig, Config } from './config.js';
import type { DeviceInfo, Reading } from './types.js';
import type { Spool } from './spool.js';

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

interface SampleState { ts: number; value: string; numeric: number | null }

/**
 * Reads one MTConnect agent continuously.
 *
 * Continuity comes from sequence numbers, not from timing: we always ask for
 * everything from the last nextSequence the agent gave us, so nothing can slip
 * past between polls. Two cases break that chain and both are handled:
 *   - the agent restarts   -> instanceId changes, sequences reset
 *   - we fall too far behind -> the ring buffer rolls past us (OUT_OF_RANGE)
 * In both cases we re-baseline from /current and record the gap in the log.
 */
export class AgentCollector {
  private dict = new Map<string, DeviceInfo>();
  private nextSeq = 0;
  private instanceId = '';
  private running = false;
  private lastKept = new Map<string, SampleState>();
  private stats = { read: 0, kept: 0, gaps: 0, errors: 0 };

  constructor(
    private cfg: Config,
    private agent: AgentConfig,
    private spool: Spool,
  ) {}

  get key(): string { return this.agent.key; }
  snapshotStats() { return { ...this.stats }; }

  async start(): Promise<void> {
    this.running = true;
    void this.loop();
  }

  stop(): void { this.running = false; }

  private async loadProbe(): Promise<void> {
    const devices = await fetchProbe(this.agent.url, this.cfg.uplink.timeoutMs);
    this.dict = new Map();
    for (const d of devices) {
      this.dict.set(d.uuid, d);
      this.dict.set(d.name, d);
    }
    const summary = devices.map((d) => `${d.name} (uuid=${JSON.stringify(d.uuid)}, ${d.items.size} items)`);
    log.info(this.key, `probe ok - ${devices.length} device(s): ${summary.join('; ')}`);

    for (const d of devices) {
      if (!d.uuid || d.uuid === 'unknown-device' || d.uuid === d.name) {
        log.warn(this.key,
          `device "${d.name}" has no usable uuid in the agent config. Falling back to "${d.uuid}". ` +
          'Set a distinct uuid per device before adding a second machine.');
      }
    }
  }

  /** Takes every item's present value and resets the sequence cursor. */
  private async baseline(reason: string): Promise<void> {
    const cur = await fetchCurrent(this.agent.url, this.dict, this.cfg.uplink.timeoutMs);
    this.instanceId = cur.instanceId;
    this.nextSeq = cur.nextSequence;
    this.lastKept.clear();
    const kept = this.filter(cur.records, true);
    this.spool.enqueue(kept);
    this.spool.setCursor(this.key, this.nextSeq, this.instanceId);
    this.stats.kept += kept.length;
    log.info(this.key, `baseline (${reason}): ${kept.length} values, resuming at sequence ${this.nextSeq}, instance ${this.instanceId}`);
  }

  /** Events and conditions are always kept; continuous samples are thinned. */
  private filter(records: Reading[], keepAll = false): Reading[] {
    if (keepAll || !this.cfg.downsample.enabled) return records;
    const { minIntervalMs, deadbandPercent } = this.cfg.downsample;
    const out: Reading[] = [];

    for (const r of records) {
      if (r.category !== 'SAMPLE') { out.push(r); continue; }

      const prev = this.lastKept.get(r.itemId);
      const numeric = Number(r.value);
      const isNum = r.value !== '' && Number.isFinite(numeric);
      const t = Date.parse(r.ts) || Date.now();

      if (!prev) { out.push(r); this.lastKept.set(r.itemId, { ts: t, value: r.value, numeric: isNum ? numeric : null }); continue; }

      // Either side non-numeric (UNAVAILABLE, a text value): treat it as a discrete
      // state, so transitions into and out of UNAVAILABLE are never thinned away.
      if (!isNum || prev.numeric === null) {
        if (r.value !== prev.value || t - prev.ts >= minIntervalMs) {
          out.push(r);
          this.lastKept.set(r.itemId, { ts: t, value: r.value, numeric: isNum ? numeric : null });
        }
        continue;
      }

      const span = Math.max(Math.abs(prev.numeric), 1);
      const changedEnough = Math.abs(numeric - prev.numeric) / span * 100 >= deadbandPercent;
      if (changedEnough || t - prev.ts >= minIntervalMs) {
        out.push(r);
        this.lastKept.set(r.itemId, { ts: t, value: r.value, numeric });
      }
    }
    return out;
  }

  private async loop(): Promise<void> {
    while (this.running) {
      try {
        if (this.dict.size === 0) await this.loadProbe();

        const saved = this.spool.getCursor(this.key);
        if (this.nextSeq === 0) {
          if (saved) { this.nextSeq = saved.nextSeq; this.instanceId = saved.instanceId; }
          else { await this.baseline('first run'); }
        }

        const res = await fetchSample(
          this.agent.url, this.nextSeq, this.cfg.poll.sampleCount,
          this.dict, this.cfg.uplink.timeoutMs,
        );

        if (res.outOfRange) {
          this.stats.gaps++;
          log.warn(this.key, `agent buffer rolled past sequence ${this.nextSeq} - data gap. Re-baselining.`);
          await this.baseline('out of range');
          continue;
        }

        if (res.instanceId && this.instanceId && res.instanceId !== this.instanceId) {
          this.stats.gaps++;
          log.warn(this.key, `agent restarted (instance ${this.instanceId} -> ${res.instanceId}) - sequences reset. Re-baselining.`);
          this.dict.clear();
          await this.loadProbe();
          await this.baseline('agent restart');
          continue;
        }

        if (res.records.length > 0) {
          this.stats.read += res.records.length;
          const kept = this.filter(res.records);
          this.spool.enqueue(kept);
          this.stats.kept += kept.length;
          this.nextSeq = res.nextSequence;
          this.instanceId = res.instanceId || this.instanceId;
          this.spool.setCursor(this.key, this.nextSeq, this.instanceId);
          log.debug(this.key, `read ${res.records.length}, kept ${kept.length}, next sequence ${this.nextSeq}`);
        } else if (res.nextSequence > this.nextSeq) {
          this.nextSeq = res.nextSequence;
          this.spool.setCursor(this.key, this.nextSeq, this.instanceId);
        }

        // A full batch means we are behind - keep pulling without pausing.
        if (res.records.length < this.cfg.poll.sampleCount) {
          await sleep(this.cfg.poll.idleDelayMs);
        }
      } catch (err) {
        this.stats.errors++;
        log.error(this.key, `poll failed: ${(err as Error).message}`);
        this.dict.clear();  // force a fresh /probe on the next attempt
        await sleep(this.cfg.poll.errorDelayMs);
      }
    }
    log.info(this.key, 'collector stopped');
  }
}
