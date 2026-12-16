/**
 * Mock MTConnect agent for testing the collector without a machine.
 * Serves the REAL /probe captured from Shubham's Mazak, plus a synthetic
 * stream of events on the same dataItemIds.
 *   node tools/mock-agent.mjs [port] [probeFile]
 */
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const PORT = Number(process.argv[2] || 5000);
const HERE = path.dirname(fileURLToPath(import.meta.url));
const PROBE_FILE = process.argv[3] || path.join(HERE, 'fixtures', 'mazak-vmc01-probe.xml');
const INSTANCE = process.env.MOCK_INSTANCE || '1797404714';
const BUFFER = 131072;

let probeXml = fs.readFileSync(PROBE_FILE, 'utf8');
probeXml = probeXml.slice(probeXml.indexOf('<MTConnectDevices'));
if (!probeXml.startsWith('<?xml')) probeXml = '<?xml version="1.0" encoding="UTF-8"?>\n' + probeXml;

/* ---- synthetic machine ---- */
const ring = [];           // { seq, section, tag, attrs, value }
let seq = 1;
let partCount = 0;
let exec = 'READY';
let rpm = 0;

const push = (section, tag, dataItemId, value, extra = {}) => {
  ring.push({ seq: seq++, section, tag, dataItemId, value,
              ts: new Date().toISOString(), extra });
  while (ring.length > 5000) ring.shift();
};

// Baseline so /current always has something for every key item.
push('Events', 'Availability', 'avail', 'AVAILABLE');
push('Events', 'Execution', 'exec', exec);
push('Events', 'ControllerMode', 'mode', 'AUTOMATIC');
push('Events', 'Program', 'pgm', 'O1234');
push('Events', 'PartCount', 'pc', String(partCount));
push('Events', 'EmergencyStop', 'estop', 'ARMED');
push('Condition', 'Normal', 'system', '', { type: 'SYSTEM' });
push('Condition', 'Normal', 'logic', '', { type: 'LOGIC_PROGRAM' });
push('Samples', 'RotaryVelocity', 'cs', '0');
push('Samples', 'Load', 'sl', '0');
push('Samples', 'PathFeedrate', 'pf', '0');

let tick = 0;
setInterval(() => {
  tick++;
  // Flip between cutting and idle every ~12s, with a part completed each cycle.
  if (tick % 12 === 0) {
    exec = exec === 'ACTIVE' ? 'READY' : 'ACTIVE';
    push('Events', 'Execution', 'exec', exec);
    if (exec === 'READY') { partCount++; push('Events', 'PartCount', 'pc', String(partCount)); }
  }
  rpm = exec === 'ACTIVE' ? 7800 + Math.round(Math.sin(tick / 3) * 400) : 0;
  push('Samples', 'RotaryVelocity', 'cs', String(rpm));
  push('Samples', 'Load', 'sl', String(exec === 'ACTIVE' ? (38 + Math.round(Math.random() * 14)) : 0));
  push('Samples', 'PathFeedrate', 'pf', String(exec === 'ACTIVE' ? 2400 + Math.round(Math.random() * 60) : 0));
  // An occasional alarm, so the condition path gets exercised.
  if (tick % 47 === 0) push('Condition', 'Fault', 'system', 'SPINDLE OVERLOAD',
                            { type: 'SYSTEM', nativeCode: '1234', nativeSeverity: '2' });
  if (tick % 47 === 20) push('Condition', 'Normal', 'system', '', { type: 'SYSTEM' });
}, 1000);

const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

function renderStreams(items, nextSequence) {
  const bySection = { Events: [], Samples: [], Condition: [] };
  for (const it of items) {
    const attrs = [`dataItemId="${it.dataItemId}"`, `timestamp="${it.ts}"`, `sequence="${it.seq}"`];
    for (const [k, v] of Object.entries(it.extra || {})) attrs.push(`${k}="${esc(v)}"`);
    const body = it.value === '' ? '' : esc(it.value);
    bySection[it.section].push(
      body === '' ? `<${it.tag} ${attrs.join(' ')}/>` : `<${it.tag} ${attrs.join(' ')}>${body}</${it.tag}>`);
  }
  const first = ring.length ? ring[0].seq : 1;
  const last = ring.length ? ring[ring.length - 1].seq : 1;
  const sections = Object.entries(bySection)
    .filter(([, v]) => v.length)
    .map(([k, v]) => `<${k}>${v.join('')}</${k}>`).join('');
  return `<?xml version="1.0" encoding="UTF-8"?>
<MTConnectStreams xmlns="urn:mtconnect.org:MTConnectStreams:1.3">
<Header creationTime="${new Date().toISOString()}" sender="MOCK-THINVENT-PC" instanceId="${INSTANCE}" version="1.4.0.10" bufferSize="${BUFFER}" nextSequence="${nextSequence}" firstSequence="${first}" lastSequence="${last}"/>
<Streams><DeviceStream name="Mazak" uuid=" ">
<ComponentStream component="Path" name="path" componentId="path">${sections}</ComponentStream>
</DeviceStream></Streams></MTConnectStreams>`;
}

function mtError(code, msg) {
  return `<?xml version="1.0" encoding="UTF-8"?>
<MTConnectError xmlns="urn:mtconnect.org:MTConnectError:1.3">
<Header creationTime="${new Date().toISOString()}" sender="MOCK" instanceId="${INSTANCE}" bufferSize="${BUFFER}"/>
<Errors><Error errorCode="${code}">${esc(msg)}</Error></Errors></MTConnectError>`;
}

http.createServer((req, res) => {
  const url = new URL(req.url, 'http://x');
  const send = (body, type = 'application/xml') => {
    res.writeHead(200, { 'Content-Type': type }); res.end(body);
  };
  if (url.pathname.endsWith('/probe')) return send(probeXml);

  if (url.pathname.endsWith('/current')) {
    const latest = new Map();
    for (const it of ring) latest.set(it.dataItemId, it);
    return send(renderStreams([...latest.values()].sort((a, b) => a.seq - b.seq), seq));
  }

  if (url.pathname.endsWith('/sample')) {
    const from = Number(url.searchParams.get('from') || 1);
    const count = Number(url.searchParams.get('count') || 100);
    const first = ring.length ? ring[0].seq : 1;
    if (from < first) return send(mtError('OUT_OF_RANGE', `from=${from} is before firstSequence=${first}`));
    const items = ring.filter((i) => i.seq >= from).slice(0, count);
    const next = items.length ? items[items.length - 1].seq + 1 : seq;
    return send(renderStreams(items, next));
  }
  res.writeHead(404); res.end('not found');
}).listen(PORT, () => console.log(`mock MTConnect agent on http://127.0.0.1:${PORT}  (probe: ${PROBE_FILE})`));
