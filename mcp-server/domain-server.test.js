'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { handleDomainMessage } = require('./domain-server');

const config = { name: 'triproof-provenance-mcp', allowedTools: ['verify_serial', 'batch_quota'] };

test('initialize returns domain server identity', async () => {
  const response = await handleDomainMessage({ jsonrpc: '2.0', id: 1, method: 'initialize' }, config);

  assert.equal(response.result.serverInfo.name, 'triproof-provenance-mcp');
  assert.equal(response.result.capabilities.tools.listChanged, false);
});

test('tools/list filters upstream tools to domain allowlist', async () => {
  const upstream = {
    jsonrpc: '2.0',
    id: 2,
    result: {
      tools: [
        { name: 'verify_serial' },
        { name: 'batch_quota' },
        { name: 'iot_station_status' },
        { name: 'unsafe_write' },
      ],
    },
  };

  const response = await handleDomainMessage(
    { jsonrpc: '2.0', id: 2, method: 'tools/list' },
    config,
    async () => upstream
  );

  assert.deepEqual(response.result.tools.map((tool) => tool.name), ['verify_serial', 'batch_quota']);
});

test('tools/call only forwards exposed read-only tools', async () => {
  let calls = 0;
  const response = await handleDomainMessage(
    { jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: 'unsafe_write', arguments: {} } },
    config,
    async () => {
      calls++;
      return { jsonrpc: '2.0', id: 3, result: { isError: false, content: [] } };
    }
  );

  assert.equal(calls, 0);
  assert.equal(response.result.isError, true);
});

test('tools/call forwards an exposed tool and returns result', async () => {
  let forwardedName = '';
  const response = await handleDomainMessage(
    { jsonrpc: '2.0', id: 4, method: 'tools/call', params: { name: 'verify_serial', arguments: { payload_or_serial: 'x' } } },
    config,
    async (message) => {
      forwardedName = message.params.name;
      return { jsonrpc: '2.0', id: 4, result: { isError: false, content: [{ type: 'text', text: '{}' }] } };
    }
  );

  assert.equal(forwardedName, 'verify_serial');
  assert.equal(response.result.isError, false);
  assert.equal(response.result.content[0].text, '{}');
});

test('notifications do not produce responses', async () => {
  const response = await handleDomainMessage({ jsonrpc: '2.0', method: 'notifications/initialized' }, config);
  assert.equal(response, null);
});
