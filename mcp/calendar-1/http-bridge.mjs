import http from 'node:http';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const PORT = Number(process.env.BRIDGE_PORT ?? 8081);
const HOST = process.env.BRIDGE_HOST ?? '127.0.0.1';
const PROTOCOL_VERSION = '2025-06-18';
const serverPath = path.join(path.dirname(fileURLToPath(import.meta.url)), 'server.mjs');

let child;
let buffer = '';
let nextId = 1;
const pending = new Map();
let ready;
let readyResolve;
let readyReject;

function resetReady() {
  ready = new Promise((resolve, reject) => {
    readyResolve = resolve;
    readyReject = reject;
  });
}

function startMcp() {
  resetReady();
  pending.clear();
  buffer = '';
  child = spawn(process.execPath, [serverPath], {
    stdio: ['pipe', 'pipe', 'pipe'],
    env: process.env,
  });

  child.stdout.setEncoding('utf8');
  child.stdout.on('data', (chunk) => {
    buffer += chunk;
    let index;
    while ((index = buffer.indexOf('\n')) !== -1) {
      const line = buffer.slice(0, index).trim();
      buffer = buffer.slice(index + 1);
      if (!line) continue;
      let message;
      try {
        message = JSON.parse(line);
      } catch {
        continue;
      }
      if (message.id !== undefined && pending.has(message.id)) {
        const { resolve, reject } = pending.get(message.id);
        pending.delete(message.id);
        if (message.error) reject(new Error(message.error.message));
        else resolve(message.result);
      }
    }
  });

  child.stderr.on('data', (chunk) => process.stderr.write(chunk));
  child.on('exit', (code) => {
    readyReject?.(new Error(`MCP server завершился (код ${code})`));
    for (const { reject } of pending.values()) reject(new Error('MCP server завершился'));
    pending.clear();
    child = undefined;
  });
}

function send(message) {
  child.stdin.write(JSON.stringify(message) + '\n');
}

function rpc(method, params) {
  return new Promise((resolve, reject) => {
    const id = nextId++;
    pending.set(id, { resolve, reject });
    send({ jsonrpc: '2.0', id, method, ...(params ? { params } : {}) });
  });
}

function notify(method, params) {
  send({ jsonrpc: '2.0', method, ...(params ? { params } : {}) });
}

async function ensureReady() {
  if (!child) startMcp();
  await ready;
}

async function init() {
  const result = await rpc('initialize', {
    protocolVersion: PROTOCOL_VERSION,
    capabilities: {},
    clientInfo: { name: 'calendar-http-bridge', version: '1.0.0' },
  });
  notify('notifications/initialized', {});
  return result;
}

function start() {
  startMcp();
  init().then(readyResolve, readyReject);
}

start();

function json(res, status, body) {
  res.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8', 'Access-Control-Allow-Origin': '*' });
  res.end(JSON.stringify(body));
}

function readBody(req) {
  return new Promise((resolve, reject) => {
    let data = '';
    req.setEncoding('utf8');
    req.on('data', (chunk) => (data += chunk));
    req.on('end', () => {
      if (!data) return resolve({});
      try {
        resolve(JSON.parse(data));
      } catch (error) {
        reject(new Error('Некорректный JSON в теле запроса'));
      }
    });
    req.on('error', reject);
  });
}

const httpServer = http.createServer(async (req, res) => {
  const url = new URL(req.url, `http://${req.headers.host}`);
  if (req.method === 'OPTIONS') {
    res.writeHead(204, {
      'Access-Control-Allow-Origin': '*',
      'Access-Control-Allow-Methods': 'GET,POST,OPTIONS',
      'Access-Control-Allow-Headers': 'Content-Type',
    });
    return res.end();
  }

  try {
    if (req.method === 'GET' && url.pathname === '/health') {
      return json(res, 200, { ok: true, server: ready ? 'initializing' : 'unknown' });
    }

    if (req.method === 'GET' && url.pathname === '/tools') {
      await ensureReady();
      const result = await rpc('tools/list', {});
      return json(res, 200, result);
    }

    if (req.method === 'POST' && url.pathname === '/rpc') {
      const body = await readBody(req);
      await ensureReady();
      if (!body.method) return json(res, 400, { error: 'Нужно поле method' });
      const isNotification = body.method.startsWith('notifications/');
      const result = isNotification ? (notify(body.method, body.params), { ok: true }) : await rpc(body.method, body.params);
      return json(res, 200, { result });
    }

    const match = url.pathname.match(/^\/tools\/([A-Za-z0-9_.-]+)$/);
    if (req.method === 'POST' && match) {
      const aliases = { persons: 'list_persons', children: 'list_persons' };
      const name = aliases[match[1]] ?? match[1];
      const body = await readBody(req);
      await ensureReady();
      const result = await rpc('tools/call', { name, arguments: body });
      return json(res, 200, result);
    }

    json(res, 404, { error: 'Не найдено' });
  } catch (error) {
    json(res, 500, { error: error.message });
  }
});

httpServer.listen(PORT, HOST, () => {
  console.log(`calendar-1 HTTP bridge: http://${HOST}:${PORT}`);
});
