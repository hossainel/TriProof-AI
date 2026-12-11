'use strict';

const BASE_URL = (process.env.TRIPROOF_BASE_URL || process.env.TRIPROOF_MCP_BASE_URL || 'http://localhost').replace(/\/+$/, '');
const API_KEY = process.env.TRIPROOF_MCP_API_KEY || '';
const ENDPOINT_SUFFIX = '/api/v1/mcp';

function rpcError(id, code, message) {
  return { jsonrpc: '2.0', id: id ?? null, error: { code, message } };
}

async function forward(message, options = {}) {
  const baseUrl = (options.baseUrl || BASE_URL).replace(/\/+$/, '');
  const apiKey = options.apiKey ?? API_KEY;
  const endpoint = `${baseUrl}${ENDPOINT_SUFFIX}`;

  const response = await fetch(endpoint, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json, text/event-stream',
      ...(apiKey ? { 'X-TriProof-Api-Key': apiKey } : {}),
    },
    body: JSON.stringify(message),
  });

  const text = await response.text();
  let parsed;
  try {
    parsed = JSON.parse(text);
  } catch {
    return rpcError(message?.id ?? null, -32603, `Upstream returned HTTP ${response.status}`);
  }

  return parsed;
}

module.exports = { BASE_URL, API_KEY, forward, rpcError };
