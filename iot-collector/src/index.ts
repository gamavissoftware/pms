import { randomUUID } from 'node:crypto';
import { loadConfig } from './config.js';
import { configureLogger, log } from './logger.js';
import { AgentCollector } from './collector.js';
import { Spool } from './spool.js';
import { backoffMs, logSend, sendBatch } from './uplink.js';

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

// node:sqlite still prints an ExperimentalWarning on some Node versions. It is
// noise in a service log that runs for months; every other warning is kept.
process.removeAllListeners('warning');
process.on('warning', (w) => {
  if (w.name === 'ExperimentalWarning' && /SQLite/i.test(w.message)) return;
  console.warn(`${w.name}: ${w.message}`);
});

async function main(): Promise<void> {
  const cfg = loadConfig(process.argv[2]);
  configureLogger(cfg.log);

  log.info('main', `Gamavis MTConnect collector starting - site "${cfg.site}", collector "${cfg.collectorId}"`);
  log.info('main', `agents: ${cfg.agents.map((a) => `${a.key} -> ${a.url}`).join(', ')}`);
  log.info('main', `uplink: ${cfg.uplink.url}`);

  const spool = new Spool(cfg.spool.path);
  log.info('main', `spool at ${cfg.spool.path}, ${spool.pending()} records already queued`);

  const collectors = cfg.agents.map((a) => new AgentCollector(cfg, a, spool));
  for (const c of collectors) await c.start();

  let running = true;
  let attempt = 0;

  // Uplink pump: drains the spool, and never deletes a row the server has not taken.
  const pump = (async () => {
    while (running) {
      const rows = spool.peek(cfg.uplink.batchSize);
      if (rows.length === 0) { await sleep(cfg.uplink.intervalMs); continue; }

      const res = await sendBatch(cfg, rows.map((r) => r.record), randomUUID());
      const pendingBefore = spool.pending();

      if (res.ok) {
        spool.ack(rows[rows.length - 1].id);
        attempt = 0;
        logSend(res, rows.length, spool.pending());
        // Straight on to the next batch while a backlog remains.
        if (pendingBefore > rows.length) continue;
        await sleep(cfg.uplink.intervalMs);
      } else {
        logSend(res, rows.length, pendingBefore);
        // 4xx other than 429 means the server will never accept this batch as-is;
        // keep it queued but back off hard rather than hammering a rejected request.
        const wait = backoffMs(++attempt, cfg.uplink.intervalMs);
        log.info('uplink', `retrying in ${Math.round(wait / 1000)}s (attempt ${attempt})`);
        await sleep(wait);
      }
    }
  })();

  // Housekeeping and a one-line heartbeat, so the log shows life even on a quiet shift.
  const housekeeping = setInterval(() => {
    spool.prune(cfg.spool.maxRows, cfg.spool.retentionHours);
    const s = collectors.map((c) => {
      const st = c.snapshotStats();
      return `${c.key}: read ${st.read}, kept ${st.kept}, gaps ${st.gaps}, errors ${st.errors}`;
    });
    log.info('heartbeat', `${spool.pending()} queued | ${s.join(' | ')}`);
  }, 60_000);

  const shutdown = async (signal: string) => {
    log.info('main', `${signal} received, stopping`);
    running = false;
    clearInterval(housekeeping);
    for (const c of collectors) c.stop();
    await Promise.race([pump, sleep(5000)]);
    spool.close();
    log.info('main', 'stopped cleanly');
    process.exit(0);
  };

  process.on('SIGINT', () => void shutdown('SIGINT'));
  process.on('SIGTERM', () => void shutdown('SIGTERM'));
  process.on('uncaughtException', (err) => log.error('main', `uncaught: ${err.message}`, err.stack));
  process.on('unhandledRejection', (err) => log.error('main', `unhandled rejection: ${String(err)}`));
}

main().catch((err) => {
  console.error(`collector failed to start: ${(err as Error).message}`);
  process.exit(1);
});
