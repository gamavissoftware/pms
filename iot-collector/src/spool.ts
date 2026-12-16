import Database from 'better-sqlite3';
import fs from 'node:fs';
import path from 'node:path';
import { log } from './logger.js';
import type { Reading } from './types.js';

export interface SpoolRow { id: number; record: Reading }

/**
 * Local durable buffer. Everything read from an agent lands here before anything
 * else happens, so a network outage, a server restart or a collector crash cannot
 * lose production data. Rows leave only once the server has acknowledged them.
 */
export class Spool {
  private db: Database.Database;

  constructor(file: string) {
    fs.mkdirSync(path.dirname(path.resolve(file)), { recursive: true });
    this.db = new Database(file);
    this.db.pragma('journal_mode = WAL');
    this.db.pragma('synchronous = NORMAL');
    this.db.exec(`
      CREATE TABLE IF NOT EXISTS records (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        payload    TEXT    NOT NULL,
        created_at INTEGER NOT NULL
      );
      CREATE INDEX IF NOT EXISTS idx_records_created ON records(created_at);
      CREATE TABLE IF NOT EXISTS cursors (
        agent_key   TEXT PRIMARY KEY,
        next_seq    INTEGER NOT NULL,
        instance_id TEXT    NOT NULL,
        updated_at  INTEGER NOT NULL
      );
    `);
  }

  enqueue(records: Reading[]): number {
    if (records.length === 0) return 0;
    const stmt = this.db.prepare('INSERT INTO records (payload, created_at) VALUES (?, ?)');
    const now = Date.now();
    const tx = this.db.transaction((rows: Reading[]) => {
      for (const r of rows) stmt.run(JSON.stringify(r), now);
    });
    tx(records);
    return records.length;
  }

  peek(limit: number): SpoolRow[] {
    const rows = this.db
      .prepare('SELECT id, payload FROM records ORDER BY id LIMIT ?')
      .all(limit) as { id: number; payload: string }[];
    const out: SpoolRow[] = [];
    for (const r of rows) {
      try {
        out.push({ id: r.id, record: JSON.parse(r.payload) as Reading });
      } catch {
        // A corrupt row must never block the queue behind it.
        log.warn('spool', `dropping unparseable row ${r.id}`);
        this.db.prepare('DELETE FROM records WHERE id = ?').run(r.id);
      }
    }
    return out;
  }

  /** Rows are taken in id order, so deleting up to the last sent id is exact. */
  ack(uptoId: number): number {
    return this.db.prepare('DELETE FROM records WHERE id <= ?').run(uptoId).changes;
  }

  pending(): number {
    return (this.db.prepare('SELECT COUNT(*) AS n FROM records').get() as { n: number }).n;
  }

  getCursor(agentKey: string): { nextSeq: number; instanceId: string } | null {
    const row = this.db
      .prepare('SELECT next_seq, instance_id FROM cursors WHERE agent_key = ?')
      .get(agentKey) as { next_seq: number; instance_id: string } | undefined;
    return row ? { nextSeq: row.next_seq, instanceId: row.instance_id } : null;
  }

  setCursor(agentKey: string, nextSeq: number, instanceId: string): void {
    this.db.prepare(`
      INSERT INTO cursors (agent_key, next_seq, instance_id, updated_at)
      VALUES (?, ?, ?, ?)
      ON CONFLICT(agent_key) DO UPDATE SET
        next_seq = excluded.next_seq,
        instance_id = excluded.instance_id,
        updated_at = excluded.updated_at
    `).run(agentKey, nextSeq, instanceId, Date.now());
  }

  /**
   * Last-resort guard. If the server has been unreachable for a very long time the
   * spool must not fill the disk - drop the oldest rows and say so loudly.
   */
  prune(maxRows: number, retentionHours: number): void {
    const cutoff = Date.now() - retentionHours * 3600_000;
    const aged = this.db.prepare('DELETE FROM records WHERE created_at < ?').run(cutoff).changes;
    if (aged > 0) log.warn('spool', `pruned ${aged} rows older than ${retentionHours}h - these were never delivered`);

    const n = this.pending();
    if (n > maxRows) {
      const excess = n - maxRows;
      const dropped = this.db.prepare(
        'DELETE FROM records WHERE id IN (SELECT id FROM records ORDER BY id LIMIT ?)',
      ).run(excess).changes;
      log.error('spool', `spool over ${maxRows} rows - dropped ${dropped} oldest undelivered rows`);
    }
  }

  close(): void { this.db.close(); }
}
