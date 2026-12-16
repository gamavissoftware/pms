import { DatabaseSync } from 'node:sqlite';
import fs from 'node:fs';
import path from 'node:path';
import { log } from './logger.js';
import type { Reading } from './types.js';

export interface SpoolRow { id: number; record: Reading }

/**
 * Local durable buffer. Everything read from an agent lands here before anything
 * else happens, so a network outage, a server restart or a collector crash cannot
 * lose production data. Rows leave only once the server has acknowledged them.
 *
 * WHY node:sqlite AND NOT better-sqlite3
 * --------------------------------------
 * better-sqlite3 is a native addon: on a machine without a matching prebuilt
 * binary it falls back to compiling with node-gyp, which needs Visual Studio
 * build tools. On the plant PC that failed outright - Node 26 was newer than any
 * published prebuild. SQLite is built into Node itself, so there is nothing to
 * compile, nothing to download and nothing that can break on the next Node
 * upgrade. An industrial PC we cannot easily get to is the wrong place for a
 * dependency that might need a compiler.
 */
export class Spool {
  private db: DatabaseSync;

  constructor(file: string) {
    fs.mkdirSync(path.dirname(path.resolve(file)), { recursive: true });
    this.db = new DatabaseSync(file);
    // WAL survives an unclean shutdown, which on this machine means a power cut.
    this.db.exec('PRAGMA journal_mode = WAL');
    this.db.exec('PRAGMA synchronous = NORMAL');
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
    this.db.exec('BEGIN');
    try {
      for (const r of records) stmt.run(JSON.stringify(r), now);
      this.db.exec('COMMIT');
    } catch (err) {
      this.db.exec('ROLLBACK');
      throw err;
    }
    return records.length;
  }

  peek(limit: number): SpoolRow[] {
    const rows = this.db
      .prepare('SELECT id, payload FROM records ORDER BY id LIMIT ?')
      .all(limit) as unknown as { id: number; payload: string }[];
    const out: SpoolRow[] = [];
    for (const r of rows) {
      try {
        out.push({ id: Number(r.id), record: JSON.parse(r.payload) as Reading });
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
    const res = this.db.prepare('DELETE FROM records WHERE id <= ?').run(uptoId);
    return Number(res.changes);
  }

  pending(): number {
    const row = this.db.prepare('SELECT COUNT(*) AS n FROM records').get() as unknown as { n: number };
    return Number(row.n);
  }

  getCursor(agentKey: string): { nextSeq: number; instanceId: string } | null {
    const row = this.db
      .prepare('SELECT next_seq, instance_id FROM cursors WHERE agent_key = ?')
      .get(agentKey) as unknown as { next_seq: number; instance_id: string } | undefined;
    return row ? { nextSeq: Number(row.next_seq), instanceId: String(row.instance_id) } : null;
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
    const aged = Number(this.db.prepare('DELETE FROM records WHERE created_at < ?').run(cutoff).changes);
    if (aged > 0) log.warn('spool', `pruned ${aged} rows older than ${retentionHours}h - these were never delivered`);

    const n = this.pending();
    if (n > maxRows) {
      const dropped = Number(this.db.prepare(
        'DELETE FROM records WHERE id IN (SELECT id FROM records ORDER BY id LIMIT ?)',
      ).run(n - maxRows).changes);
      log.error('spool', `spool over ${maxRows} rows - dropped ${dropped} oldest undelivered rows`);
    }
  }

  close(): void { this.db.close(); }
}
