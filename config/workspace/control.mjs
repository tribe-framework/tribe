import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import crypto from 'node:crypto';

const MAX_BODY = 4 * 1024 * 1024;
const WWW_DATA = 33;

export class ControlError extends Error {}

export const randomId = (bytes = 6) => crypto.randomBytes(bytes).toString('hex');

export const sha1 = (data) => crypto.createHash('sha1').update(data).digest('hex');

export function sameText(a, b) {
  const digest = (value) => crypto.createHash('sha256').update(String(value)).digest();
  return crypto.timingSafeEqual(digest(a), digest(b));
}

export function readJson(file) {
  try {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
  } catch {
    return null;
  }
}

export function writeJson(file, data) {
  const temporary = `${file}.tmp-${randomId(4)}`;
  fs.writeFileSync(temporary, JSON.stringify(data, null, 2) + '\n');
  fs.renameSync(temporary, file);
}

export function writeSecret(file, value) {
  fs.mkdirSync(path.dirname(file), { recursive: true });
  const temporary = `${file}.tmp-${randomId(4)}`;
  fs.writeFileSync(temporary, value, { mode: 0o640 });
  if (process.getuid() === 0) fs.chownSync(temporary, WWW_DATA, WWW_DATA);
  fs.renameSync(temporary, file);
  return value;
}

export function readOrCreateSecret(file) {
  const value = fs.existsSync(file) ? fs.readFileSync(file, 'utf8').trim() : '';
  return value || writeSecret(file, randomId(24));
}

export async function readBody(request) {
  const chunks = [];
  let size = 0;
  for await (const chunk of request) {
    size += chunk.length;
    if (size > MAX_BODY) throw new ControlError('The request is too large.');
    chunks.push(chunk);
  }
  return Buffer.concat(chunks).toString('utf8');
}

export function listen({ port, secretFile, actions }) {
  const secret = readOrCreateSecret(secretFile);

  const server = http.createServer(async (request, response) => {
    const send = (status, data) => {
      response.writeHead(status, { 'Content-Type': 'application/json' });
      response.end(JSON.stringify(data));
    };

    if (request.method !== 'POST' || !sameText(request.headers['x-control-secret'] ?? '', secret)) {
      send(403, { status: 'error', error_message: 'Forbidden.' });
      return;
    }

    try {
      const body = JSON.parse((await readBody(request)) || '{}');
      if (!Object.hasOwn(actions, body.action)) throw new ControlError('Unknown action.');
      send(200, { status: 'success', ...(await actions[body.action](body)) });
    } catch (error) {
      if (!(error instanceof ControlError)) console.error(error);
      send(422, { status: 'error', error_message: error.message });
    }
  });

  server.requestTimeout = 0;
  server.listen(port, '0.0.0.0', () => console.log(`listening on ${port}`));
  return server;
}
