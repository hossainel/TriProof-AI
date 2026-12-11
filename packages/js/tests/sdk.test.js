import test from 'node:test';
import assert from 'node:assert/strict';
import { generateKeyPairSync, sign, createHmac } from 'node:crypto';
import { TriProofClient, parsePayload, verifyWebhookSignature } from '../dist/index.js';

const outer = 'K00-DHK04-M01-B01-000001|2026-12-11|2027-12-11';
const inner = 'A'.repeat(88);
const payload = `TP1:${outer}|${inner}`;

test('parsePayload splits at last pipe and preserves DPP outer serials', () => {
  const dppOuter = outer + '|DPP:0123ABCD';
  const parsed = parsePayload(`TP1:${dppOuter}|${inner}`);
  assert.equal(parsed.outer_serial, dppOuter);
  assert.equal(parsed.inner_serial, inner);
  assert.equal(parsed.payload, `TP1:${dppOuter}|${inner}`);
});

test('parsePayload rejects malformed payloads', () => {
  assert.throws(() => parsePayload(inner));
  assert.throws(() => parsePayload('TP1:SERIAL'));
  assert.throws(() => parsePayload(`TP1:|${inner}`));
  assert.throws(() => parsePayload(`TP1:${outer}|`));
});

test('parsePayload accepts URL-wrapped full TP1 smart URLs', () => {
  const parsed = parsePayload(`https://triproofai.xyz/v/${encodeURIComponent(payload)}`);
  assert.equal(parsed.payload, payload);
});

test('verifyOffline verifies real Ed25519 against explicit key', async () => {
  const { publicKey, privateKey } = generateKeyPairSync('ed25519');
  const der = publicKey.export({ format: 'der', type: 'spki' });
  const rawPublicKey = der.subarray(der.length - 32).toString('base64');
  const testOuter = outer;
  const testInner = sign(null, Buffer.from(testOuter, 'utf8'), privateKey).toString('base64');
  const testPayload = `TP1:${testOuter}|${testInner}`;
  const client = new TriProofClient();

  assert.equal(await client.verifyOffline(testPayload, rawPublicKey), true);
  assert.equal(await client.verifyOffline(testPayload.replace('DHK04', 'DHK05'), rawPublicKey), false);
});

test('verifyOffline uses matching versioned key from cached key ring', async () => {
  const { publicKey, privateKey } = generateKeyPairSync('ed25519');
  const der = publicKey.export({ format: 'der', type: 'spki' });
  const rawPublicKey = der.subarray(der.length - 32).toString('base64');
  const testOuter = outer;
  const testInner = sign(null, Buffer.from(testOuter, 'utf8'), privateKey).toString('base64');
  const testPayload = `TP1:${testOuter}|${testInner}`;

  const fetchImpl = async () => new Response(JSON.stringify({
    success: true,
    data: { key_ring: [{ key_version: 'K00', public_key_base64: rawPublicKey, status: 'active' }] },
  }), { status: 200, headers: { 'Content-Type': 'application/json' } });

  const client = new TriProofClient({ fetchImpl });
  assert.equal(await client.verifyOffline(testPayload), true);
  const ring = await client.fetchPublicKeyRing();
  assert.equal(Array.isArray(ring.key_ring), true);
});

test('health verifyOnline verifyNfcStation pairLabels and getPassport call exact backend routes', async () => {
  const requests = [];
  const fetchImpl = async (url, init = {}) => {
    requests.push({ url: String(url), init });
    const body = JSON.parse(String(init.body ?? '{}'));

    if (String(url).endsWith('/api/v1/mcp')) {
      return jsonResponse({
        jsonrpc: '2.0',
        id: body.id,
        result: { isError: false, content: [{ type: 'text', text: JSON.stringify({ found: true, outer_serial: outer }) }] },
      });
    }
    if (String(url).endsWith('/api/v1/iot/nfc-verify')) {
      return jsonResponse({ ok: true, status: 'verified_clean', led: 'green', beeps: 1, serial: outer, affects_ownership: false });
    }
    if (String(url).endsWith('/api/v1/factory/pair-labels')) {
      return jsonResponse({ success: true, data: { matched: true, affects_ownership: false } });
    }
    if (String(url).endsWith('/api/v1/health')) return jsonResponse({ success: true, data: { status: 'ok' } });
    if (String(url).endsWith('/api/v1/verify/online-crosscheck')) return jsonResponse({ success: true, data: { results: [] } });
    return jsonResponse({ success: true });
  };

  const client = new TriProofClient({ baseUrl: 'https://triproofai.xyz/api/v1', token: 'Bearerless-token', apiKey: 'mcp-key', iotDeviceKey: 'iot-key', fetchImpl });

  await client.health();
  await client.verifyOnline({ payload, scan_actor_type: 'factory_worker', station_context: 'qc_check' });
  await client.verifyNfcStation({ payload, device_id: 'nodemcu-01', mode: 'factory_station' });
  await client.pairLabels({ payload, station_id: 'labeling' });
  const passport = await client.getPassport(outer);
  assert.equal(passport.found, true);

  const crosscheck = requests.find((request) => request.url.endsWith('/api/v1/verify/online-crosscheck'));
  const logs = JSON.parse(crosscheck.init.body).logs;
  assert.equal(logs[0].outer_serial, outer);
  assert.equal(logs[0].inner_serial, inner);
  assert.equal(logs[0].scan_actor_type, 'factory_worker');
  assert.equal(logs[0].station_context, 'qc_check');
  assert.equal(crosscheck.init.headers.Authorization, 'Bearer Bearerless-token');
  assert.equal(requests[0].url, 'https://triproofai.xyz/api/v1/health');

  const iot = requests.find((request) => request.url.endsWith('/api/v1/iot/nfc-verify'));
  assert.equal(iot.init.headers['X-TriProof-Device-Key'], 'iot-key');
  const iotBody = JSON.parse(iot.init.body);
  assert.equal(iotBody.affects_ownership, undefined); // station endpoint itself forces ownership false.
  assert.equal(iotBody.mode, 'factory_station');

  const pairing = requests.find((request) => request.url.endsWith('/api/v1/factory/pair-labels'));
  const pairBody = JSON.parse(pairing.init.body);
  assert.equal(pairBody.outer_serial, outer);
  assert.equal(pairBody.inner_serial, inner);
  assert.equal(pairBody.station_id, 'labeling');
});

test('versioned key selection uses requested KNN + K00 fallback, never unrelated versions', async () => {
  const requestedVersion = 'K05';
  const testOuter = outer.replace(/^K00-/, `${requestedVersion}-`);
  const makeKeys = () => {
    const { publicKey, privateKey } = generateKeyPairSync('ed25519');
    const der = publicKey.export({ format: 'der', type: 'spki' });
    return { rawPublicKey: der.subarray(der.length - 32).toString('base64'), privateKey };
  };
  const requestedKeys = makeKeys();
  const k00Keys = makeKeys();
  const unrelatedKeys = makeKeys();
  const makeClient = (keyVersion, keys) => new TriProofClient({
    fetchImpl: async () => jsonResponse({ data: { key_ring: [{ key_version: keyVersion, public_key_base64: keys.rawPublicKey }] } }),
  });
  const signedBy = (keys) => `TP1:${testOuter}|${sign(null, Buffer.from(testOuter, 'utf8'), keys.privateKey).toString('base64')}`;

  assert.equal(await makeClient(requestedVersion, requestedKeys).verifyOffline(signedBy(requestedKeys)), true);
  assert.equal(await makeClient('K00', k00Keys).verifyOffline(signedBy(k00Keys)), true); // K00 fallback
  assert.equal(await makeClient('K01', unrelatedKeys).verifyOffline(signedBy(unrelatedKeys)), false); // unrelated K01 rejected
});

test('verifyWebhookSignature checks HMAC-SHA256 sha256= over exact raw body', () => {
  const rawBody = '{"event":"clone_detected","context":{"batch_id":"B01","summary_bn":"ক্লোন"}}';
  const secret = 'webhook-test-secret';
  const digest = createHmac('sha256', secret).update(rawBody).digest('hex');

  assert.equal(verifyWebhookSignature(rawBody, `sha256=${digest}`, secret), true);
  assert.equal(verifyWebhookSignature(rawBody + ' ', `sha256=${digest}`, secret), false);
  assert.equal(verifyWebhookSignature(rawBody, digest, secret), true); // sha256= prefix optional
  assert.equal(verifyWebhookSignature(rawBody, `sha256=${'0'.repeat(64)}`, secret), false);
});

function jsonResponse(value) {
  return new Response(JSON.stringify(value), { status: 200, headers: { 'Content-Type': 'application/json' } });
}
