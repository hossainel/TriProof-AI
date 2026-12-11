'use strict';

const http = require('http');
const readline = require('readline');
const { forward, rpcError } = require('./client');

const SERVER_VERSION = '2.2.0';
const PROTOCOL_VERSION = '2025-03-26';

function toolError(id, message) {
  return {
    jsonrpc: '2.0',
    id: id ?? null,
    result: {
      content: [{ type: 'text', text: JSON.stringify({ error: message }) }],
      isError: true,
    },
  };
}

function rpcSuccess(id, result) {
  return { jsonrpc: '2.0', id: id ?? null, result };
}

async function handleDomainMessage(message, config, forwardMessage = forward) {
  if (!message || typeof message !== 'object') return rpcError(null, -32600, 'Invalid Request');
  if (message.jsonrpc !== '2.0') return rpcError(message.id ?? null, -32600, 'Invalid Request: jsonrpc must be 2.0.');

  const method = message.method;
  const id = message.id ?? null;

  if (typeof method === 'string' && method.startsWith('notifications/')) return null;
  if (method === 'ping') return rpcSuccess(id, {});

  if (method === 'initialize') {
    return rpcSuccess(id, {
      protocolVersion: PROTOCOL_VERSION,
      capabilities: { tools: { listChanged: false } },
      serverInfo: { name: config.name, version: SERVER_VERSION },
    });
  }

  if (method === 'tools/list') {
    try {
      const upstream = await forwardMessage(message);
      const tools = Array.isArray(upstream?.result?.tools) ? upstream.result.tools : [];
      const allowed = new Set(config.allowedTools);

      return rpcSuccess(id, {
        ...(upstream?.result ?? {}),
        tools: tools.filter((tool) => allowed.has(tool?.name)),
      });
    } catch (error) {
      return rpcError(id, -32603, error instanceof Error ? error.message : 'Bridge error');
    }
  }

  if (method === 'tools/call') {
    const name = message?.params?.name;
    if (typeof name !== 'string') return rpcError(id, -32602, 'Invalid params: params.name is required.');
    if (!config.allowedTools.includes(name)) {
      return toolError(id, `Tool not exposed by ${config.name}: ${name}`);
    }

    try {
      const upstream = await forwardMessage(message);
      if (upstream?.error) return rpcError(id, upstream.error.code ?? -32603, upstream.error.message ?? 'Upstream error');
      return rpcSuccess(id, upstream?.result ?? { content: [], isError: false });
    } catch (error) {
      return rpcError(id, -32603, error instanceof Error ? error.message : 'Bridge error');
    }
  }

  return rpcError(id, -32601, 'Method not found.');
}

function startStdio(config) {
  const rl = readline.createInterface({ input: process.stdin, crlfDelay: Infinity });

  (async () => {
    for await (const line of rl) {
      const trimmed = line.trim();
      if (trimmed === '') continue;

      let message;
      try {
        message = JSON.parse(trimmed);
      } catch {
        process.stdout.write(`${JSON.stringify(rpcError(null, -32700, 'Parse error'))}\n`);
        continue;
      }

      const result = await handleDomainMessage(message, config);
      if (result === null) continue;
      process.stdout.write(`${JSON.stringify(result)}\n`);
    }
  })().catch((error) => {
    process.stderr.write(`${config.name} stdio error: ${error instanceof Error ? error.message : String(error)}\n`);
    process.exitCode = 1;
  });
}

function startHttp(config, transport) {
  const port = Number(process.env.MCP_HTTP_PORT || process.env.MCP_PORT || 8787);
  const host = process.env.MCP_HTTP_HOST || '127.0.0.1';

  const server = http.createServer(async (request, response) => {
    if (request.method === 'GET' && request.url === '/sse' && transport === 'sse') {
      response.writeHead(200, { 'Content-Type': 'text/event-stream', 'Cache-Control': 'no-store' });
      response.write('event: endpoint\ndata: /mcp\n\n');
      response.end();
      return;
    }

    if (request.method !== 'POST' || !['/mcp', '/messages'].includes(request.url || '')) {
      response.writeHead(404, { 'Content-Type': 'application/json' });
      response.end(JSON.stringify({ error: 'Not found' }));
      return;
    }

    let body = '';
    request.setEncoding('utf8');
    for await (const chunk of request) body += chunk;

    let message;
    try {
      message = JSON.parse(body || '{}');
    } catch {
      const error = rpcError(null, -32700, 'Parse error');
      respond(response, error, transport);
      return;
    }

    const result = await handleDomainMessage(message, config);
    if (result === null) {
      response.writeHead(202);
      response.end();
      return;
    }

    respond(response, result, transport);
  });

  server.listen(port, host, () => {
    process.stderr.write(`${config.name} listening on ${host}:${port} (${transport})\n`);
  });
}

function respond(response, result, transport) {
  if (transport === 'sse') {
    response.writeHead(200, { 'Content-Type': 'text/event-stream', 'Cache-Control': 'no-store' });
    response.end(`event: message\ndata: ${JSON.stringify(result)}\n\n`);
    return;
  }

  response.writeHead(200, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
  response.end(JSON.stringify(result));
}

function startDomainServer(config) {
  const transport = (process.env.MCP_TRANSPORT || 'stdio').toLowerCase();

  if (['http', 'streamable-http', 'streamable_http', 'sse'].includes(transport)) {
    startHttp(config, transport === 'sse' ? 'sse' : 'http');
    return;
  }

  startStdio(config);
}

module.exports = {
  SERVER_VERSION,
  handleDomainMessage,
  startDomainServer,
};
