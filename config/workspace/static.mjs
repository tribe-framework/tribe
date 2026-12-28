import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const SKIP_ROOT = new Set(['dist', 'tmp']);
const RELOAD_PATH = '/__reload';
const RELOAD_SCRIPT = `<script>new EventSource('${RELOAD_PATH}').onmessage = () => location.reload();</script>`;
const TYPES = {
  '.html': 'text/html; charset=utf-8',
  '.htm': 'text/html; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.mjs': 'text/javascript; charset=utf-8',
  '.json': 'application/json',
  '.map': 'application/json',
  '.webmanifest': 'application/manifest+json',
  '.xml': 'application/xml',
  '.txt': 'text/plain; charset=utf-8',
  '.md': 'text/plain; charset=utf-8',
  '.csv': 'text/csv; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.gif': 'image/gif',
  '.webp': 'image/webp',
  '.avif': 'image/avif',
  '.ico': 'image/x-icon',
  '.woff': 'font/woff',
  '.woff2': 'font/woff2',
  '.ttf': 'font/ttf',
  '.otf': 'font/otf',
  '.mp3': 'audio/mpeg',
  '.wav': 'audio/wav',
  '.mp4': 'video/mp4',
  '.webm': 'video/webm',
  '.pdf': 'application/pdf',
  '.wasm': 'application/wasm',
};

export function isPublic(relative) {
  const segments = relative.split('/').filter(Boolean);
  return !SKIP_ROOT.has(segments[0]) && !segments.some((segment) => segment === 'node_modules' || (segment.startsWith('.') && segment !== '.well-known'));
}

async function fingerprint(root, relative = '') {
  const parts = [];
  for (const entry of await fs.promises.readdir(path.join(root, relative), { withFileTypes: true }).catch(() => [])) {
    const name = path.join(relative, entry.name);
    if (!isPublic(name)) continue;
    if (entry.isDirectory()) {
      parts.push(await fingerprint(root, name));
    } else {
      const stat = await fs.promises.stat(path.join(root, name)).catch(() => null);
      parts.push(`${name}:${stat?.mtimeMs}:${stat?.size}`);
    }
  }
  return parts.join('\n');
}

async function findFile(root, pathname) {
  const relative = path.posix.normalize(pathname).replace(/^\/+/, '');
  const candidates = isPublic(relative) ? [relative, path.posix.join(relative, 'index.html'), 'index.html'] : [];
  for (const candidate of candidates) {
    const file = await fs.promises.realpath(path.join(root, candidate)).catch(() => null);
    if (!file?.startsWith(root + path.sep)) continue;
    const stat = await fs.promises.stat(file).catch(() => null);
    if (stat?.isFile()) return { file, size: stat.size };
  }
  return null;
}

function rangeOf(header, size) {
  const [, first, last] = /^bytes=(\d*)-(\d*)$/.exec(header ?? '') ?? [];
  if (!first && !last) return null;
  const start = first ? Number(first) : Math.max(0, size - Number(last));
  const end = first && last ? Math.min(Number(last), size - 1) : size - 1;
  return start <= end ? { start, end } : null;
}

function serveStatic(directory, port) {
  const root = fs.realpathSync(directory);
  const clients = new Set();
  let known = null;

  const watch = async () => {
    if (clients.size) {
      const current = await fingerprint(root);
      if (known !== null && current !== known) for (const client of clients) client.write('data: reload\n\n');
      known = current;
    } else {
      known = null;
    }
    setTimeout(watch, 1000);
  };

  const answer = async (request, response) => {
    if (request.method !== 'GET' && request.method !== 'HEAD') {
      response.writeHead(405).end();
      return;
    }
    const { pathname } = new URL(request.url, 'http://localhost');
    if (pathname === RELOAD_PATH) {
      response.writeHead(200, { 'Content-Type': 'text/event-stream', 'Cache-Control': 'no-cache', 'X-Accel-Buffering': 'no' });
      response.write(':\n\n');
      clients.add(response);
      response.on('close', () => clients.delete(response));
      return;
    }

    const found = await findFile(root, decodeURIComponent(pathname));
    if (!found) {
      response.writeHead(404, { 'Content-Type': 'text/plain' }).end('Not found.\n');
      return;
    }
    const type = TYPES[path.extname(found.file).toLowerCase()] ?? 'application/octet-stream';
    const headers = { 'Content-Type': type, 'Cache-Control': 'no-cache' };
    if (type.startsWith('text/html')) {
      const html = await fs.promises.readFile(found.file, 'utf8');
      const at = html.toLowerCase().lastIndexOf('</body>');
      const body = at === -1 ? html + RELOAD_SCRIPT : html.slice(0, at) + RELOAD_SCRIPT + html.slice(at);
      response.writeHead(200, { ...headers, 'Content-Length': Buffer.byteLength(body) });
      response.end(request.method === 'HEAD' ? undefined : body);
      return;
    }

    const range = rangeOf(request.headers.range, found.size);
    headers['Accept-Ranges'] = 'bytes';
    headers['Content-Length'] = range ? range.end - range.start + 1 : found.size;
    if (range) headers['Content-Range'] = `bytes ${range.start}-${range.end}/${found.size}`;
    response.writeHead(range ? 206 : 200, headers);
    if (request.method === 'HEAD') {
      response.end();
      return;
    }
    fs.createReadStream(found.file, range ?? {})
      .on('error', () => response.destroy())
      .pipe(response);
  };

  http
    .createServer((request, response) => {
      answer(request, response).catch(() => {
        if (response.headersSent) response.destroy();
        else response.writeHead(400).end();
      });
    })
    .listen(port, '127.0.0.1', () => console.log(`Serving ${path.basename(root)}`));
  watch();
}

if (process.argv[1] === fileURLToPath(import.meta.url)) serveStatic(process.argv[2], Number(process.argv[3]));
