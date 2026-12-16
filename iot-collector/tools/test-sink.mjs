/** Local stand-in for the PMS ingest endpoint. node tools/test-sink.mjs [port] */
import http from 'node:http';
import { gunzipSync } from 'node:zlib';

const PORT = Number(process.argv[2] || 8099);
const seen = new Set();
let batches = 0, total = 0, dupes = 0;
const byType = new Map();

http.createServer((req, res) => {
  if (req.method !== 'POST') { res.writeHead(405); return res.end(); }
  const chunks = [];
  req.on('data', (c) => chunks.push(c));
  req.on('end', () => {
    try {
      let buf = Buffer.concat(chunks);
      if (req.headers['content-encoding'] === 'gzip') buf = gunzipSync(buf);
      const body = JSON.parse(buf.toString('utf8'));
      let accepted = 0, duplicates = 0;
      for (const r of body.records) {
        const k = `${r.deviceUuid}|${r.instanceId}|${r.seq}|${r.itemId}`;
        if (seen.has(k)) { duplicates++; dupes++; continue; }
        seen.add(k); accepted++; total++;
        byType.set(r.type, (byType.get(r.type) || 0) + 1);
      }
      batches++;
      console.log(`batch ${batches} from ${body.collectorId}: ${body.records.length} records -> accepted ${accepted}, dup ${duplicates} | running total ${total}, dupes ${dupes}`);
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ ok: true, accepted, duplicates }));
    } catch (e) {
      console.error('bad batch:', e.message);
      res.writeHead(400); res.end(JSON.stringify({ ok: false, error: e.message }));
    }
  });
}).listen(PORT, () => console.log(`test sink on http://127.0.0.1:${PORT}`));

process.on('SIGINT', () => {
  console.log('\n--- summary ---');
  console.log(`batches ${batches}, unique records ${total}, duplicates rejected ${dupes}`);
  console.log([...byType.entries()].sort((a, b) => b[1] - a[1])
    .map(([t, n]) => `  ${t.padEnd(24)} ${n}`).join('\n'));
  process.exit(0);
});
