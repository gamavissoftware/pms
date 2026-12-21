/** A single normalised reading pulled from an MTConnect agent. */
export interface Reading {
  deviceUuid: string;
  deviceName: string;
  instanceId: string;
  seq: number;
  ts: string;            // ISO 8601, as reported by the agent
  itemId: string;        // MTConnect dataItemId, e.g. "exec"
  name: string | null;   // friendly name from /probe, e.g. "execution"
  category: 'EVENT' | 'SAMPLE' | 'CONDITION';
  type: string;          // e.g. "EXECUTION"
  subType: string | null;
  component: string | null; // component path, e.g. "Controller/Path:path"
  units: string | null;
  value: string;         // always a string on the wire; numbers parsed server-side
  nativeCode: string | null;     // CONDITION only - Mazak alarm number
  nativeSeverity: string | null; // CONDITION only
  message: string | null;        // CONDITION only - the control's alarm wording
}

/** One entry of the data dictionary built from /probe. */
export interface DataItemDef {
  itemId: string;
  name: string | null;
  category: 'EVENT' | 'SAMPLE' | 'CONDITION';
  type: string;
  subType: string | null;
  units: string | null;
  component: string | null;
}

export interface DeviceInfo {
  uuid: string;
  name: string;
  instanceId: string;
  items: Map<string, DataItemDef>;
}

export interface SampleResult {
  records: Reading[];
  nextSequence: number;
  instanceId: string;
  /** true when the agent could not serve the requested sequence (buffer rolled past us) */
  outOfRange: boolean;
}
