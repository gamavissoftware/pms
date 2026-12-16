import { gzipSync } from 'node:zlib';
import { log } from './logger.js';
import type { Config } from './config.js';
import type { Reading } from './types.js';

export interface SendResult { ok: boolean; accepted?: number; duplicates?: number; status?: number; error?: string }

/** POSTs one batch. Retries are the caller's job - the spool keeps the data safe. */
export async function sendBatch(cfg: Config, records: Reading[], batchId: string): Promise<SendResult> {
  const body = JSON.stringify({
    site: cfg.site,
    collectorId: cfg.collectorId,
    collectorVersion: '1.0.0',
    batchId,
    sentAt: new Date().toISOString(),
    records,
  });

  const headers: { [k: string]: string } = {
    'Content-Type': 'application/json',
    'X-Api-Key': cfg.uplink.apiKey,
    'X-Collector-Id': cfg.collectorId,
  };

  let payload: Buffer | string = body;
  if (cfg.uplink.gzip) {
    payload = gzipSync(Buffer.from(body, 'utf8'));
    headers['Content-Encoding'] = 'gzip';
  }

  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), cfg.uplink.timeoutMs);
  try {
    const res = await fetch(cfg.uplink.url, {
      method: 'POST', headers, body: payload as any, signal: ctrl.signal,
    });
    const text = await res.text();
    if (!res.ok) {
      return { ok: false, status: res.status, error: text.slice(0, 300) };
    }
    let parsed: any = {};
    try { parsed = JSON.parse(text); } catch { /* server may answer with bare 200 */ }
    return { ok: true, accepted: parsed.accepted, duplicates: parsed.duplicates, status: res.status };
  } catch (err) {
    return { ok: false, error: (err as Error).message };
  } finally {
    clearTimeout(timer);
  }
}

/** Exponential backoff with a ceiling, so a long outage settles into a steady retry. */
export function backoffMs(attempt: number, baseMs: number): number {
  const capped = Math.min(attempt, 8);
  const jitter = 0.75 + Math.random() * 0.5;
  return Math.min(baseMs * 2 ** capped * jitter, 5 * 60_000);
}

export function logSend(res: SendResult, count: number, pending: number): void {
  if (res.ok) {
    log.info('uplink', `sent ${count} records (accepted ${res.accepted ?? '?'}, dup ${res.duplicates ?? 0}), ${pending} still queued`);
  } else {
    log.warn('uplink', `send failed (${res.status ?? 'network'}): ${res.error ?? 'unknown'} - ${pending} queued, will retry`);
  }
}
