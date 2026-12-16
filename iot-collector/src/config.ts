import fs from 'node:fs';
import path from 'node:path';

export interface AgentConfig {
  key: string;
  url: string;
  enabled?: boolean;
}

export interface Config {
  site: string;
  collectorId: string;
  agents: AgentConfig[];
  uplink: {
    url: string; apiKey: string; batchSize: number;
    intervalMs: number; timeoutMs: number; gzip: boolean;
  };
  poll: { sampleCount: number; idleDelayMs: number; errorDelayMs: number };
  downsample: { enabled: boolean; minIntervalMs: number; deadbandPercent: number };
  spool: { path: string; maxRows: number; retentionHours: number };
  log: { dir: string; level: 'debug' | 'info' | 'warn' | 'error'; maxFiles: number };
}

const DEFAULTS = {
  uplink: { batchSize: 500, intervalMs: 5000, timeoutMs: 30000, gzip: true },
  poll: { sampleCount: 2000, idleDelayMs: 1000, errorDelayMs: 5000 },
  downsample: { enabled: true, minIntervalMs: 1000, deadbandPercent: 1.0 },
  spool: { path: './data/spool.db', maxRows: 2_000_000, retentionHours: 168 },
  log: { dir: './logs', level: 'info' as const, maxFiles: 14 },
};

export function loadConfig(file?: string): Config {
  const target = file ?? process.env.COLLECTOR_CONFIG ?? './config.json';
  const resolved = path.resolve(target);
  if (!fs.existsSync(resolved)) {
    throw new Error(`Config file not found: ${resolved}\nCopy config.example.json to config.json and edit it.`);
  }
  const raw = JSON.parse(fs.readFileSync(resolved, 'utf8')) as Partial<Config>;

  if (!raw.site) throw new Error('config: "site" is required');
  if (!Array.isArray(raw.agents) || raw.agents.length === 0) {
    throw new Error('config: at least one entry in "agents" is required');
  }
  if (!raw.uplink?.url) throw new Error('config: "uplink.url" is required');
  if (!raw.uplink?.apiKey || raw.uplink.apiKey === 'CHANGE-ME') {
    throw new Error('config: "uplink.apiKey" must be set to the key issued for this site');
  }
  for (const a of raw.agents) {
    if (!a.key) throw new Error('config: every agent needs a "key"');
    if (!a.url) throw new Error(`config: agent "${a.key}" needs a "url"`);
  }

  /**
   * Relative spool and log paths are anchored to the config file's own folder,
   * never to the current directory. A Windows service does not reliably start
   * in the application folder, and a spool resolved against C:\Windows\System32
   * fails to open - which would show up only once the collector is running as a
   * service, long after it worked by hand.
   */
  const base = path.dirname(resolved);
  const anchor = (p: string) => (path.isAbsolute(p) ? p : path.resolve(base, p));

  const spool = { ...DEFAULTS.spool, ...raw.spool };
  const log = { ...DEFAULTS.log, ...raw.log };

  return {
    site: raw.site,
    collectorId: raw.collectorId ?? process.env.COMPUTERNAME ?? 'collector',
    agents: raw.agents.filter((a) => a.enabled !== false),
    uplink: { ...DEFAULTS.uplink, ...raw.uplink } as Config['uplink'],
    poll: { ...DEFAULTS.poll, ...raw.poll },
    downsample: { ...DEFAULTS.downsample, ...raw.downsample },
    spool: { ...spool, path: anchor(spool.path) },
    log: { ...log, dir: anchor(log.dir) },
  };
}
