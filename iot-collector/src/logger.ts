import fs from 'node:fs';
import path from 'node:path';

type Level = 'debug' | 'info' | 'warn' | 'error';
const ORDER: Record<Level, number> = { debug: 10, info: 20, warn: 30, error: 40 };

let dir = './logs';
let minLevel: Level = 'info';
let maxFiles = 14;
let stream: fs.WriteStream | null = null;
let streamDay = '';

function today(): string {
  return new Date().toISOString().slice(0, 10);
}

function rotate(): void {
  const day = today();
  if (stream && streamDay === day) return;
  stream?.end();
  fs.mkdirSync(dir, { recursive: true });
  stream = fs.createWriteStream(path.join(dir, `collector-${day}.log`), { flags: 'a' });
  streamDay = day;
  prune();
}

function prune(): void {
  try {
    const files = fs.readdirSync(dir)
      .filter((f) => f.startsWith('collector-') && f.endsWith('.log'))
      .sort();
    for (const f of files.slice(0, Math.max(0, files.length - maxFiles))) {
      fs.unlinkSync(path.join(dir, f));
    }
  } catch { /* logging must never throw */ }
}

export function configureLogger(opts: { dir?: string; level?: Level; maxFiles?: number }): void {
  if (opts.dir) dir = opts.dir;
  if (opts.level) minLevel = opts.level;
  if (opts.maxFiles) maxFiles = opts.maxFiles;
  rotate();
}

function write(level: Level, scope: string, msg: string, extra?: unknown): void {
  if (ORDER[level] < ORDER[minLevel]) return;
  const line = `${new Date().toISOString()} ${level.toUpperCase().padEnd(5)} [${scope}] ${msg}` +
    (extra === undefined ? '' : ` ${typeof extra === 'string' ? extra : JSON.stringify(extra)}`);
  // Console first so it is visible when run interactively, file second for the service.
  if (level === 'error' || level === 'warn') console.error(line); else console.log(line);
  try { rotate(); stream?.write(line + '\n'); } catch { /* ignore */ }
}

export const log = {
  debug: (scope: string, msg: string, extra?: unknown) => write('debug', scope, msg, extra),
  info:  (scope: string, msg: string, extra?: unknown) => write('info',  scope, msg, extra),
  warn:  (scope: string, msg: string, extra?: unknown) => write('warn',  scope, msg, extra),
  error: (scope: string, msg: string, extra?: unknown) => write('error', scope, msg, extra),
};
