/// <reference types="node" />

import {
  createHmac,
  createPublicKey,
  randomUUID,
  timingSafeEqual,
  verify as verifyEd25519,
} from 'node:crypto';

export const TP1_PREFIX = 'TP1:';
export const DEFAULT_BASE_URL = 'https://triproofai.xyz';

export type ScanActorType =
  | 'factory_worker'
  | 'iot_station'
  | 'customer_guest'
  | 'customer_registered';

export type NfcStationMode = 'factory_station' | 'retail_kiosk';

export interface ParsedPayload {
  payload: string;
  outer_serial: string;
  inner_serial: string;
  byte_length: number;
}

export interface KeyRingEntry {
  key_version?: string;
  status?: string;
  public_key_base64?: string;
  public_key?: string;
  key_fingerprint?: string;
  key_id?: string;
  [key: string]: unknown;
}

export interface PublicKeyRing {
  issuer?: string;
  algorithm?: string;
  public_key_base64?: string;
  public_key?: string;
  universal_public_key?: string;
  key_ring?: KeyRingEntry[];
  active_keys?: KeyRingEntry[];
  verify_only_keys?: KeyRingEntry[];
  [key: string]: unknown;
}

export interface HealthResponse {
  success?: boolean;
  message?: string;
  data?: Record<string, unknown>;
  [key: string]: unknown;
}

export interface VerifyOnlineLog {
  sync_uuid: string;
  outer_serial: string;
  inner_serial: string;
  device_token: string;
  scan_mode?: string;
  scan_actor_type?: ScanActorType;
  station_context?: string;
  scanned_at?: string;
  gps_lat?: number;
  gps_lng?: number;
  unit_hash?: string;
  factory_id?: string;
  machine_id?: string;
  batch_id?: string;
  prod_date?: string;
  exp_date?: string;
  offline_status?: string;
  offline_verdict?: string;
  scan_seq?: number;
  transfer_ticket?: string;
  [key: string]: unknown;
}

export interface VerifyOnlineParams {
  payload?: string;
  outer_serial?: string;
  inner_serial?: string;
  sync_uuid?: string;
  device_token?: string;
  scan_mode?: string;
  scan_actor_type?: ScanActorType;
  station_context?: string;
  scanned_at?: string;
  gps_lat?: number;
  gps_lng?: number;
  unit_hash?: string;
  transfer_ticket?: string;
  logs?: VerifyOnlineLog[];
}

export interface VerifyOnlineResult {
  success?: boolean;
  data?: Record<string, unknown>;
  [key: string]: unknown;
}

export interface NfcStationParams {
  payload: string;
  device_id?: string;
  deviceId?: string;
  mode?: NfcStationMode;
  station_context?: string;
  stationContext?: string;
  deviceKey?: string;
}

export interface PairingParams {
  outer_serial?: string;
  inner_serial?: string;
  payload?: string;
  station_id?: string;
  stationId?: string;
}

export interface ProductPassport {
  outer_serial?: string;
  found?: boolean;
  verdict?: string;
  verification?: Record<string, unknown>;
  recall?: Record<string, unknown>;
  rework_parent_serial?: string | null;
  [key: string]: unknown;
}

export interface TriProofClientOptions {
  baseUrl?: string;
  token?: string;
  apiKey?: string;
  iotDeviceKey?: string;
  timeoutMs?: number;
  keyRingTtlMs?: number;
  fetchImpl?: typeof fetch;
}

export class TriProofError extends Error {
  readonly status: number;
  readonly body: unknown;

  constructor(message: string, status = 0, body: unknown = null) {
    super(message);
    this.name = 'TriProofError';
    this.status = status;
    this.body = body;
  }
}

interface KeyCandidate {
  keyVersion: string;
  publicKey: string;
}

function normalizeBaseUrl(value: string): string {
  let url = value.trim().replace(/\/+$/, '');
  if (url === '') url = DEFAULT_BASE_URL;
  if (!/^https?:\/\//i.test(url)) url = `https://${url}`;
  if (url.endsWith('/api/v1')) url = url.slice(0, -'/api/v1'.length);
  if (url.endsWith('/api')) url = url.slice(0, -'/api'.length);
  return url;
}

function base64ToBytes(value: string, expectedLength?: number): Buffer {
  const trimmed = value.trim().replace(/\0/g, '');
  const normalized = trimmed.replace(/-/g, '+').replace(/_/g, '/');
  const padded = normalized + '='.repeat((4 - (normalized.length % 4)) % 4);
  const bytes = Buffer.from(padded, 'base64');
  if (bytes.length === 0 || (expectedLength !== undefined && bytes.length !== expectedLength)) {
    throw new TriProofError('Invalid Base64 key or signature length.');
  }
  return bytes;
}

function keyVersionOf(outerSerial: string): string {
  const match = outerSerial.trim().match(/^(K\d{2})-/i);
  return match?.[1]?.toUpperCase() ?? 'K00';
}

function verifyEd25519Signature(message: string, signatureBase64: string, publicKeyBase64: string): boolean {
  try {
    const publicKey = base64ToBytes(publicKeyBase64, 32);
    const signature = base64ToBytes(signatureBase64, 64);
    // Ed25519 SPKI DER prefix + raw 32-byte public key.
    const spki = Buffer.concat([Buffer.from('302a300506032b6570032100', 'hex'), publicKey]);
    const key = createPublicKey({ key: spki, format: 'der', type: 'spki' });
    return verifyEd25519(null, Buffer.from(message, 'utf8'), key, signature);
  } catch {
    return false;
  }
}

function byteLength(value: string): number {
  return Buffer.byteLength(value, 'utf8');
}

/** Parse exact `TP1:<outer_serial>|<inner_signature>`, splitting at the last `|`. */
export function parsePayload(raw: string): ParsedPayload {
  if (typeof raw !== 'string') throw new TriProofError('Payload must be a string.');
  let value = raw.trim().replace(/\0/g, '');

  // Accept `/v/...` smart URLs only when their payload is a complete TP1 payload.
  const smart = value.match(/\/v\/(.+)$/);
  if (smart?.[1]) {
    let extracted = smart[1];
    try { extracted = decodeURIComponent(extracted); } catch { /* leave raw */ }
    if (extracted.startsWith(TP1_PREFIX)) value = extracted;
  }

  if (!value.startsWith(TP1_PREFIX)) throw new TriProofError('Payload must start with TP1:.');
  const body = value.slice(TP1_PREFIX.length);
  const separator = body.lastIndexOf('|');
  if (separator <= 0 || separator === body.length - 1) {
    throw new TriProofError('Payload must contain outer serial and inner signature.');
  }

  const outerSerial = body.slice(0, separator).trim();
  const innerSerial = body.slice(separator + 1).trim();
  if (!outerSerial || !innerSerial) throw new TriProofError('Payload components cannot be empty.');

  const payload = `${TP1_PREFIX}${outerSerial}|${innerSerial}`;
  return { payload, outer_serial: outerSerial, inner_serial: innerSerial, byte_length: byteLength(payload) };
}

export class TriProofClient {
  readonly baseUrl: string;
  readonly token?: string;
  readonly apiKey?: string;
  readonly iotDeviceKey?: string;
  readonly timeoutMs: number;
  readonly keyRingTtlMs: number;
  private readonly fetchImpl: typeof fetch;
  private keyRingCache: { expiresAt: number; value: PublicKeyRing } | null = null;

  constructor(options: TriProofClientOptions = {}) {
    this.baseUrl = normalizeBaseUrl(options.baseUrl ?? DEFAULT_BASE_URL);
    this.token = options.token;
    this.apiKey = options.apiKey;
    this.iotDeviceKey = options.iotDeviceKey ?? options.apiKey;
    this.timeoutMs = options.timeoutMs ?? 15_000;
    this.keyRingTtlMs = options.keyRingTtlMs ?? 300_000;
    const fetchCandidate = options.fetchImpl ?? globalThis.fetch;
    if (typeof fetchCandidate !== 'function') throw new TriProofError('Node 18+ fetch is required.');
    this.fetchImpl = fetchCandidate;
  }

  static parsePayload(raw: string): ParsedPayload { return parsePayload(raw); }
  parsePayload(raw: string): ParsedPayload { return parsePayload(raw); }

  async health(): Promise<HealthResponse> { return this.request<HealthResponse>('GET', '/api/v1/health'); }

  async fetchPublicKeyRing(): Promise<PublicKeyRing> {
    if (this.keyRingCache && this.keyRingCache.expiresAt > Date.now()) return this.keyRingCache.value;

    const envelope = await this.request<{ data?: PublicKeyRing } & PublicKeyRing>('GET', '/.well-known/triproof-key.json');
    const ring: PublicKeyRing = envelope.data ?? envelope;
    this.keyRingCache = { expiresAt: Date.now() + this.keyRingTtlMs, value: ring };
    return ring;
  }

  async verifyOffline(raw: string, publicKeyBase64?: string): Promise<boolean> {
    const parsed = parsePayload(raw);
    let candidates: KeyCandidate[];

    if (publicKeyBase64) {
      candidates = [{ keyVersion: keyVersionOf(parsed.outer_serial), publicKey: publicKeyBase64.trim() }];
    } else {
      const ring = await this.fetchPublicKeyRing();
      candidates = collectKeys(ring);
      const wanted = keyVersionOf(parsed.outer_serial);
      // Versioned keys are selected by serial key version; K00 remains the safe fallback.
      const allowedVersions = new Set([wanted, 'K00']);
      candidates = candidates.filter((candidate) => allowedVersions.has(candidate.keyVersion.toUpperCase()));
    }

    return candidates.some((candidate) => verifyEd25519Signature(parsed.outer_serial, parsed.inner_serial, candidate.publicKey));
  }

  async verifyOnline(params: VerifyOnlineParams): Promise<VerifyOnlineResult> {
    let logs: VerifyOnlineLog[];

    if (params.logs) {
      logs = params.logs;
    } else {
      let outerSerial = params.outer_serial?.trim() ?? '';
      let innerSerial = params.inner_serial?.trim() ?? '';
      if (params.payload) {
        const parsed = parsePayload(params.payload);
        outerSerial ||= parsed.outer_serial;
        innerSerial ||= parsed.inner_serial;
      }
      if (!outerSerial) throw new TriProofError('outer_serial or payload is required.');
      if (!innerSerial) throw new TriProofError('inner_serial or payload is required.');

      logs = [{
        sync_uuid: params.sync_uuid ?? randomUUID(),
        outer_serial: outerSerial,
        inner_serial: innerSerial,
        device_token: params.device_token ?? `triproof-sdk-${randomUUID()}`,
        scan_mode: params.scan_mode ?? 'online_live',
        scan_actor_type: params.scan_actor_type ?? 'customer_guest',
        station_context: params.station_context,
        scanned_at: params.scanned_at ?? new Date().toISOString(),
        gps_lat: params.gps_lat,
        gps_lng: params.gps_lng,
        unit_hash: params.unit_hash,
        transfer_ticket: params.transfer_ticket,
      }];
      // Remove undefined optional fields for strict backend validation.
      const [log] = logs;
      if (log) {
        for (const key of Object.keys(log)) {
          if (log[key] === undefined) delete log[key];
        }
      }
    }

    return this.request<VerifyOnlineResult>('POST', '/api/v1/verify/online-crosscheck', { logs });
  }

  async verifyNfcStation(params: NfcStationParams): Promise<Record<string, unknown>> {
    const headers: Record<string, string> = {};
    const deviceKey = params.deviceKey ?? this.iotDeviceKey;
    if (deviceKey) {
      headers['X-TriProof-Device-Key'] = deviceKey;
      headers['X-TriProof-Api-Key'] = deviceKey;
    }

    return this.request<Record<string, unknown>>('POST', '/api/v1/iot/nfc-verify', {
      payload: params.payload,
      device_id: params.device_id ?? params.deviceId ?? 'triproof-js-sdk',
      mode: params.mode ?? 'factory_station',
      station_context: params.station_context ?? params.stationContext ?? 'qc_check',
    }, headers);
  }

  async pairLabels(params: PairingParams): Promise<Record<string, unknown>> {
    let outerSerial = params.outer_serial?.trim() ?? '';
    let innerSerial = params.inner_serial?.trim() ?? '';
    if (params.payload) {
      const parsed = parsePayload(params.payload);
      outerSerial ||= parsed.outer_serial;
      innerSerial ||= parsed.inner_serial;
    }
    if (!outerSerial || !innerSerial) throw new TriProofError('outer_serial + inner_serial or payload is required.');

    return this.request<Record<string, unknown>>('POST', '/api/v1/factory/pair-labels', {
      outer_serial: outerSerial,
      inner_serial: innerSerial,
      station_id: params.station_id ?? params.stationId ?? 'labeling',
    });
  }

  async getPassport(serial: string): Promise<ProductPassport> {
    if (!serial.trim()) throw new TriProofError('serial is required.');
    const response = await this.request<{
      result?: { content?: Array<{ type?: string; text?: string }>; isError?: boolean };
      error?: { message?: string; code?: number };
    }>('POST', '/api/v1/mcp', {
      jsonrpc: '2.0',
      id: randomUUID(),
      method: 'tools/call',
      params: { name: 'product_passport', arguments: { payload_or_serial: serial.trim() } },
    });

    if (response.error) throw new TriProofError(response.error.message ?? 'MCP error.');
    if (response.result?.isError) {
      const message = response.result.content?.[0]?.text ?? 'Product passport tool failed.';
      throw new TriProofError(message);
    }

    const text = response.result?.content?.find((item) => item.type === 'text')?.text ?? '{}';
    try { return JSON.parse(text) as ProductPassport; }
    catch { throw new TriProofError('Product passport response was not JSON.', 0, text); }
  }

  private async request<T>(method: string, path: string, body?: unknown, extraHeaders: Record<string, string> = {}): Promise<T> {
    const headers: Record<string, string> = { Accept: 'application/json', ...extraHeaders };
    if (body !== undefined) headers['Content-Type'] = 'application/json; charset=UTF-8';
    if (this.token) headers.Authorization = `Bearer ${this.token}`;
    if (this.apiKey && !headers['X-TriProof-Api-Key']) headers['X-TriProof-Api-Key'] = this.apiKey;

    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), this.timeoutMs);
    let response: Response;
    try {
      response = await this.fetchImpl(this.baseUrl + path, {
        method,
        headers,
        body: body === undefined ? undefined : JSON.stringify(body),
        signal: controller.signal,
      });
    } catch (error) {
      throw new TriProofError(error instanceof Error ? error.message : 'Request failed.');
    } finally {
      clearTimeout(timer);
    }

    const text = await response.text();
    let data: unknown = null;
    if (text !== '') {
      try { data = JSON.parse(text); } catch { data = text; }
    }

    if (!response.ok) {
      let message = `TriProof API error HTTP ${response.status}`;
      if (typeof data === 'object' && data !== null) {
        const err = (data as { error?: { message?: string }; message?: string }).error?.message
          ?? (data as { message?: string }).message;
        if (err) message = err;
      }
      throw new TriProofError(message, response.status, data);
    }

    return data as T;
  }
}

function collectKeys(ring: PublicKeyRing): KeyCandidate[] {
  const candidates: KeyCandidate[] = [];
  const seen = new Set<string>();
  const add = (publicKey: unknown, keyVersion = 'K00') => {
    if (typeof publicKey !== 'string' || publicKey.trim() === '') return;
    const value = publicKey.trim();
    if (seen.has(`${keyVersion}:${value}`)) return;
    seen.add(`${keyVersion}:${value}`);
    candidates.push({ keyVersion, publicKey: value });
  };

  add(ring.public_key_base64, 'K00');
  add(ring.public_key, 'K00');
  add(ring.universal_public_key, 'K00');

  for (const group of [ring.key_ring, ring.active_keys, ring.verify_only_keys]) {
    if (!Array.isArray(group)) continue;
    for (const entry of group) {
      const publicKey = entry.public_key_base64 ?? entry.public_key;
      const keyVersion = typeof entry.key_version === 'string' ? entry.key_version.toUpperCase() : 'K00';
      add(publicKey, keyVersion);
    }
  }

  return candidates;
}

/** Verify `X-TriProof-Signature: sha256=<hex>` HMAC-SHA256 over raw body bytes. */
export function verifyWebhookSignature(
  rawBody: string | Uint8Array,
  signatureHeader: string,
  secret: string,
): boolean {
  if (typeof rawBody !== 'string' && !(rawBody instanceof Uint8Array)) return false;
  if (typeof signatureHeader !== 'string' || secret === '') return false;

  const header = signatureHeader.trim().replace(/^sha256=/i, '').trim().toLowerCase();
  if (!/^[a-f0-9]{64}$/.test(header)) return false;

  const hmac = createHmac('sha256', secret);
  hmac.update(rawBody);
  const expected = hmac.digest('hex');
  const receivedBuffer = Buffer.from(header, 'utf8');
  const expectedBuffer = Buffer.from(expected, 'utf8');
  return receivedBuffer.length === expectedBuffer.length && timingSafeEqual(receivedBuffer, expectedBuffer);
}

export default TriProofClient;
