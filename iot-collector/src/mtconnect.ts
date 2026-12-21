import { XMLParser } from 'fast-xml-parser';
import type { DataItemDef, DeviceInfo, Reading, SampleResult } from './types.js';

const parser = new XMLParser({
  ignoreAttributes: false,
  attributeNamePrefix: '@_',
  textNodeName: '#text',
  removeNSPrefix: true,
  parseAttributeValue: false,
  parseTagValue: false,
  trimValues: true,
});

const CATEGORIES = new Set(['EVENT', 'SAMPLE', 'CONDITION']);
/** Condition element names carry the state; everything else carries a text value. */
const CONDITION_STATES = new Set(['Normal', 'Warning', 'Fault', 'Unavailable']);

async function get(url: string, timeoutMs: number): Promise<string> {
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), timeoutMs);
  try {
    const res = await fetch(url, { signal: ctrl.signal, headers: { Accept: 'application/xml' } });
    const body = await res.text();
    // An MTConnect agent reports errors as 200 + MTConnectError, or as 4xx/5xx with a body.
    if (!res.ok && !body.includes('MTConnectError')) {
      throw new Error(`HTTP ${res.status} from ${url}`);
    }
    return body;
  } finally {
    clearTimeout(timer);
  }
}

const CONTROL = /[\u0000-\u001F\u007F-\u009F]/g;
const NUMERIC_REF = /&#(x[0-9a-f]+|[0-9]+);/gi;

/**
 * Decodes numeric character references. The parser is configured with parseAttributeValue
 * false and leaves "&#13;" in an attribute as that literal five-character text, so a
 * carriage-return uuid never looks like whitespace until this runs.
 */
function decodeRefs(s: string): string {
  return s.replace(NUMERIC_REF, (_m, code: string) => {
    const n = code[0].toLowerCase() === 'x' ? parseInt(code.slice(1), 16) : parseInt(code, 10);
    return Number.isFinite(n) && n >= 0 && n <= 0x10ffff ? String.fromCodePoint(n) : '';
  });
}

/**
 * Normalises an identifier (uuid, serial). Decodes numeric refs, drops every whitespace and
 * control character, then rejects whatever has no alphanumeric content left - so a uuid of
 * " ", "\r" or "&#13;" all collapse to '' and the serial fallback can engage.
 */
function clean(v: unknown): string {
  const out = decodeRefs(String(v ?? '')).replace(CONTROL, '').replace(/\s+/g, '');
  return /[a-z0-9]/i.test(out) ? out : '';
}

/** Normalises a human-readable name: keeps internal spaces, collapsed to one. */
function cleanName(v: unknown): string {
  const out = decodeRefs(String(v ?? '')).replace(CONTROL, ' ').replace(/\s+/g, ' ').trim();
  return /[a-z0-9]/i.test(out) ? out : '';
}

function asArray<T>(v: T | T[] | undefined): T[] {
  if (v === undefined || v === null) return [];
  return Array.isArray(v) ? v : [v];
}

/** Returns the MTConnect errorCode if the body is an MTConnectError document. */
function errorCode(doc: any): string | null {
  const err = doc?.MTConnectError;
  if (!err) return null;
  const list = asArray(err.Errors?.Error ?? err.Error);
  return list[0]?.['@_errorCode'] ?? 'UNKNOWN';
}

/* ------------------------------------------------------------------ probe */

/** Walks a Device subtree collecting every DataItem with its component path. */
function collectItems(node: any, compPath: string, out: Map<string, DataItemDef>): void {
  for (const di of asArray(node?.DataItems?.DataItem)) {
    const category = di['@_category'];
    if (!CATEGORIES.has(category)) continue;
    out.set(di['@_id'], {
      itemId: di['@_id'],
      name: di['@_name'] ?? null,
      category,
      type: di['@_type'],
      subType: di['@_subType'] ?? null,
      units: di['@_units'] ?? null,
      component: compPath || null,
    });
  }
  const comps = node?.Components;
  if (!comps) return;
  for (const [tag, value] of Object.entries(comps)) {
    if (tag.startsWith('@_') || tag === '#text') continue;
    for (const child of asArray(value as any)) {
      const label = child['@_name'] ?? child['@_id'] ?? tag;
      collectItems(child, compPath ? `${compPath}/${tag}:${label}` : `${tag}:${label}`, out);
    }
  }
}

export async function fetchProbe(agentUrl: string, timeoutMs = 30000): Promise<DeviceInfo[]> {
  const doc = parser.parse(await get(`${agentUrl.replace(/\/$/, '')}/probe`, timeoutMs));
  const code = errorCode(doc);
  if (code) throw new Error(`agent returned MTConnectError on /probe: ${code}`);

  const root = doc.MTConnectDevices;
  if (!root) throw new Error('/probe did not return an MTConnectDevices document');
  const instanceId = String(root.Header?.['@_instanceId'] ?? '');

  const devices: DeviceInfo[] = [];
  for (const dev of asArray(root.Devices?.Device)) {
    const items = new Map<string, DataItemDef>();
    collectItems(dev, '', items);
    const rawUuid = clean(dev['@_uuid']);
    const name = cleanName(dev['@_name']);
    // The Shubham agents ship uuid=" " on one machine and uuid="&#13;" on the other, and the
    // second arrives as that literal text, not as a control character - hence clean()
    // decoding numeric refs rather than just trimming. Fall back to serial, then name, so
    // records stay attributable; see docs/OPERATIONS.md for fixing this in the agent config.
    const serial = clean(dev.Description?.['@_serialNumber']);
    devices.push({
      uuid: rawUuid || serial || name || 'unknown-device',
      name: name || rawUuid || serial || 'unknown-device',
      instanceId,
      items,
    });
  }
  if (devices.length === 0) throw new Error('/probe returned no devices');
  return devices;
}

/* ------------------------------------------------- current and sample */

interface StreamParse {
  records: Reading[];
  nextSequence: number;
  instanceId: string;
}

function parseStreams(doc: any, dict: Map<string, DeviceInfo>): StreamParse {
  const root = doc.MTConnectStreams;
  if (!root) throw new Error('response was not an MTConnectStreams document');
  const header = root.Header ?? {};
  const nextSequence = Number(header['@_nextSequence'] ?? 0);
  const instanceId = String(header['@_instanceId'] ?? '');

  const records: Reading[] = [];
  for (const ds of asArray(root.Streams?.DeviceStream)) {
    const streamUuid = String(ds['@_uuid'] ?? '').trim();
    const streamName = String(ds['@_name'] ?? '').trim();
    const info = dict.get(streamUuid) ?? dict.get(streamName) ?? [...dict.values()][0];
    if (!info) continue;

    for (const cs of asArray(ds.ComponentStream)) {
      for (const section of ['Events', 'Samples', 'Condition'] as const) {
        const block = cs[section];
        if (!block) continue;
        const isCondition = section === 'Condition';

        for (const [tag, value] of Object.entries(block)) {
          if (tag.startsWith('@_') || tag === '#text') continue;
          for (const el of asArray(value as any)) {
            const itemId = el['@_dataItemId'];
            if (!itemId) continue;
            const def = info.items.get(itemId);
            const seq = Number(el['@_sequence'] ?? 0);
            if (!seq) continue;

            let val: string;
            let message: string | null = null;
            if (isCondition) {
              // For conditions the element name IS the state - <Fault>, <Warning>.
              // The control's own alarm wording is the element's TEXT, and it was
              // being thrown away here, which is why the dashboard could only ever
              // show "FAULT / PRESSURE / 202" and never "AIR PRESSURE DROP".
              val = CONDITION_STATES.has(tag) ? tag.toUpperCase() : String(el['#text'] ?? tag).trim();
              const body = el['#text'];
              if (body !== undefined && body !== null) {
                const t = String(body).trim();
                // Do not repeat the state back as its own description.
                if (t && t.toUpperCase() !== val) { message = t.slice(0, 255); }
              }
            } else {
              const text = el['#text'];
              val = text === undefined || text === null ? 'UNAVAILABLE' : String(text).trim();
            }

            records.push({
              deviceUuid: info.uuid,
              deviceName: info.name,
              instanceId,
              seq,
              ts: String(el['@_timestamp'] ?? new Date().toISOString()),
              itemId,
              name: def?.name ?? el['@_name'] ?? null,
              category: def?.category ?? (isCondition ? 'CONDITION' : 'EVENT'),
              type: def?.type ?? el['@_type'] ?? tag.toUpperCase(),
              subType: def?.subType ?? el['@_subType'] ?? null,
              component: def?.component ?? null,
              units: def?.units ?? null,
              value: val,
              nativeCode: isCondition ? (el['@_nativeCode'] ?? null) : null,
              nativeSeverity: isCondition ? (el['@_nativeSeverity'] ?? null) : null,
              message,
            });
          }
        }
      }
    }
  }
  records.sort((a, b) => a.seq - b.seq);
  return { records, nextSequence, instanceId };
}

/** Baseline: every item's present value, plus the sequence to resume from. */
export async function fetchCurrent(
  agentUrl: string, dict: Map<string, DeviceInfo>, timeoutMs = 30000,
): Promise<StreamParse> {
  const doc = parser.parse(await get(`${agentUrl.replace(/\/$/, '')}/current`, timeoutMs));
  const code = errorCode(doc);
  if (code) throw new Error(`agent returned MTConnectError on /current: ${code}`);
  return parseStreams(doc, dict);
}

/**
 * Everything the agent holds from `from` onwards, up to `count` items.
 * Sequence numbers make this lossless: as long as we keep asking from the last
 * nextSequence we were given, no change can slip past between calls.
 */
export async function fetchSample(
  agentUrl: string, from: number, count: number,
  dict: Map<string, DeviceInfo>, timeoutMs = 30000,
): Promise<SampleResult> {
  const url = `${agentUrl.replace(/\/$/, '')}/sample?from=${from}&count=${count}`;
  const doc = parser.parse(await get(url, timeoutMs));
  const code = errorCode(doc);
  if (code) {
    if (code === 'OUT_OF_RANGE') {
      return { records: [], nextSequence: from, instanceId: '', outOfRange: true };
    }
    throw new Error(`agent returned MTConnectError on /sample: ${code}`);
  }
  const parsed = parseStreams(doc, dict);
  return { ...parsed, outOfRange: false };
}
