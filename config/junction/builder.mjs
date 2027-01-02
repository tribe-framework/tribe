import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import crypto from 'node:crypto';
import { spawn } from 'node:child_process';

const VERSIONS_DIR = process.env.VERSIONS_DIR || '/versions';
const BUILD_DIR = path.join(VERSIONS_DIR, 'junction-build');
const OUTPUT_DIR = path.join(VERSIONS_DIR, 'junction-custom');
const TARGETS = {
  own: { plugins: path.join(VERSIONS_DIR, 'plugins', 'sources'), output: OUTPUT_DIR },
  threads: { plugins: path.join(VERSIONS_DIR, 'plugins', 'published'), output: path.join(OUTPUT_DIR, 'threads') },
};
const REPO_URL = 'https://github.com/tribe-framework/junction';
const REQUEST = path.join(BUILD_DIR, 'request.json');
const STATE = path.join(BUILD_DIR, 'state.json');
const LOG = path.join(BUILD_DIR, 'build.log');
const HEARTBEAT = path.join(BUILD_DIR, 'heartbeat');
const SOURCE_DIR = path.join(BUILD_DIR, 'src');
const POLL_MS = 3000;
const TAG_RE = /^[A-Za-z0-9][A-Za-z0-9._-]*$/;
const PLUGIN_RE = /^[a-z][a-z0-9-]{1,63}$/;

class BuildError extends Error {}

function writeJson(file, data) {
  const temporary = `${file}.tmp-${crypto.randomBytes(4).toString('hex')}`;
  fs.writeFileSync(temporary, JSON.stringify(data, null, 2) + '\n');
  fs.renameSync(temporary, file);
}

function readJson(file) {
  try {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
  } catch {
    return null;
  }
}

function log(text) {
  fs.appendFileSync(LOG, text.replace(/\x1b\[[0-9;]*[A-Za-z]/g, ''));
}

function run(command, args, cwd) {
  log(`\n$ ${[command, ...args].join(' ')}\n`);
  return new Promise((resolve, reject) => {
    const child = spawn(command, args, {
      cwd,
      env: {
        ...process.env,
        HOME: process.env.HOME || BUILD_DIR,
        npm_config_cache: path.join(BUILD_DIR, 'npm-cache'),
        npm_config_update_notifier: 'false',
        NODE_OPTIONS: '--max-old-space-size=3072',
        FORCE_COLOR: '0',
        CI: '1',
      },
    });
    child.stdout.on('data', (data) => log(data.toString()));
    child.stderr.on('data', (data) => log(data.toString()));
    child.on('error', (error) => reject(new BuildError(`${command}: ${error.message}`)));
    child.on('close', (code) => (code === 0 ? resolve() : reject(new BuildError(`${command} exited with code ${code}.`))));
  });
}

async function download(url, file) {
  log(`\nDownloading ${url}\n`);
  const response = await fetch(url, { headers: { 'User-Agent': 'tribe-junction-builder' }, redirect: 'follow' });
  if (!response.ok) throw new BuildError(`GitHub responded with ${response.status} for ${url}.`);
  fs.writeFileSync(file, Buffer.from(await response.arrayBuffer()));
  log(`Saved ${(fs.statSync(file).size / 1048576).toFixed(1)} MB\n`);
}

function findSourceRoot(base) {
  const queue = [base];
  while (queue.length) {
    const dir = queue.shift();
    if (fs.existsSync(path.join(dir, 'package.json')) && fs.existsSync(path.join(dir, 'php-dist'))) return dir;
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      if (entry.isDirectory()) queue.push(path.join(dir, entry.name));
    }
  }
  return null;
}

function prepareSource(root, plugins, pluginsDir) {
  fs.mkdirSync(SOURCE_DIR, { recursive: true });
  for (const entry of fs.readdirSync(SOURCE_DIR)) {
    if (entry !== 'node_modules') fs.rmSync(path.join(SOURCE_DIR, entry), { recursive: true, force: true });
  }
  for (const entry of fs.readdirSync(root)) {
    if (entry === 'node_modules') continue;
    fs.cpSync(path.join(root, entry), path.join(SOURCE_DIR, entry), { recursive: true });
  }
  for (const entry of ['dist', 'dist.zip', 'package-lock.json', '.env']) {
    fs.rmSync(path.join(SOURCE_DIR, entry), { recursive: true, force: true });
  }
  for (const name of plugins) {
    const files = path.join(pluginsDir, name, 'junction');
    if (!fs.existsSync(files)) throw new BuildError(`The plugin ${name} has no Junction files.`);
    for (const file of listFiles(files)) {
      const target = path.join(SOURCE_DIR, file);
      log(`${fs.existsSync(target) ? 'Replaced' : 'Added'} ${file} from ${name}\n`);
      fs.mkdirSync(path.dirname(target), { recursive: true });
      fs.copyFileSync(path.join(files, file), target);
    }
  }
}

function dosDateTime(date) {
  const time = (date.getHours() << 11) | (date.getMinutes() << 5) | Math.floor(date.getSeconds() / 2);
  const day = ((Math.max(date.getFullYear(), 1980) - 1980) << 9) | ((date.getMonth() + 1) << 5) | date.getDate();
  return { time, day };
}

function listFiles(dir, relative = '') {
  const files = [];
  for (const entry of fs.readdirSync(path.join(dir, relative), { withFileTypes: true })) {
    const rel = relative ? `${relative}/${entry.name}` : entry.name;
    if (entry.isDirectory()) files.push(...listFiles(dir, rel));
    else if (entry.isFile()) files.push(rel);
  }
  return files.sort();
}

export function writeZip(sourceDir, zipFile) {
  const fd = fs.openSync(zipFile, 'w');
  const central = [];
  let offset = 0;
  const write = (buffer) => {
    fs.writeSync(fd, buffer);
    offset += buffer.length;
  };

  try {
    for (const rel of listFiles(sourceDir)) {
      const file = path.join(sourceDir, rel);
      const stat = fs.statSync(file);
      const data = fs.readFileSync(file);
      const deflated = zlib.deflateRawSync(data, { level: 9 });
      const stored = deflated.length >= data.length;
      const body = stored ? data : deflated;
      const name = Buffer.from(rel, 'utf8');
      const crc = zlib.crc32(data);
      const { time, day } = dosDateTime(stat.mtime);
      const method = stored ? 0 : 8;

      const local = Buffer.alloc(30);
      local.writeUInt32LE(0x04034b50, 0);
      local.writeUInt16LE(20, 4);
      local.writeUInt16LE(0x0800, 6);
      local.writeUInt16LE(method, 8);
      local.writeUInt16LE(time, 10);
      local.writeUInt16LE(day, 12);
      local.writeUInt32LE(crc, 14);
      local.writeUInt32LE(body.length, 18);
      local.writeUInt32LE(data.length, 22);
      local.writeUInt16LE(name.length, 26);
      local.writeUInt16LE(0, 28);

      const header = Buffer.alloc(46);
      header.writeUInt32LE(0x02014b50, 0);
      header.writeUInt16LE((3 << 8) | 20, 4);
      header.writeUInt16LE(20, 6);
      header.writeUInt16LE(0x0800, 8);
      header.writeUInt16LE(method, 10);
      header.writeUInt16LE(time, 12);
      header.writeUInt16LE(day, 14);
      header.writeUInt32LE(crc, 16);
      header.writeUInt32LE(body.length, 20);
      header.writeUInt32LE(data.length, 24);
      header.writeUInt16LE(name.length, 28);
      header.writeUInt32LE((((stat.mode & 0o777) | 0o100000) << 16) >>> 0, 38);
      header.writeUInt32LE(offset, 42);
      central.push(Buffer.concat([header, name]));

      write(local);
      write(name);
      write(body);
    }

    const directory = Buffer.concat(central);
    const end = Buffer.alloc(22);
    end.writeUInt32LE(0x06054b50, 0);
    end.writeUInt16LE(central.length, 8);
    end.writeUInt16LE(central.length, 10);
    end.writeUInt32LE(directory.length, 12);
    end.writeUInt32LE(offset, 16);
    write(directory);
    write(end);
  } finally {
    fs.closeSync(fd);
  }
}

const isValidBuild = ({ target, plugins, plugins_hash: hash }) =>
  Object.hasOwn(TARGETS, target) && Array.isArray(plugins) && plugins.length > 0 && plugins.every((name) => PLUGIN_RE.test(name)) && /^[0-9a-f]{64}$/.test(hash);

async function build(request) {
  if (!Array.isArray(request.builds) || !request.builds.length || !request.builds.every(isValidBuild)) {
    throw new BuildError('The build request has no valid plugins.');
  }

  const work = path.join(BUILD_DIR, 'work');
  fs.rmSync(work, { recursive: true, force: true });
  fs.mkdirSync(work, { recursive: true });

  try {
    const archive = path.join(work, 'junction.tar.gz');
    await download(`${REPO_URL}/archive/refs/tags/${encodeURIComponent(request.tag)}.tar.gz`, archive);
    fs.mkdirSync(path.join(work, 'extracted'));
    await run('tar', ['-xzf', archive, '-C', path.join(work, 'extracted')], work);
    const root = findSourceRoot(path.join(work, 'extracted'));
    if (!root) throw new BuildError(`The ${request.tag} archive does not contain the Junction source.`);
    const versions = [];
    for (const item of request.builds) versions.push(await buildTarget(root, request.tag, item));
    return versions.join(', ');
  } finally {
    fs.rmSync(work, { recursive: true, force: true });
  }
}

async function buildTarget(root, tag, { target, plugins, plugins_hash: hash, private: isPrivate }) {
  const { plugins: pluginsDir, output } = TARGETS[target];
  log(target === 'threads' ? '\nBuilding for the Threads of this Loom\n' : '\nBuilding for this installation\n');
  prepareSource(root, plugins, pluginsDir);

  await run('npm', ['install', '--no-audit', '--no-fund', '--loglevel=error'], SOURCE_DIR);
  await run('npm', ['run', 'build'], SOURCE_DIR);
  if (!fs.existsSync(path.join(SOURCE_DIR, 'dist', 'index.php'))) {
    throw new BuildError(`The ${tag} build did not create dist/index.php. Custom builds need Junction v2.3.1 or later.`);
  }

  fs.mkdirSync(output, { recursive: true });
  const zipFile = path.join(output, 'dist.zip');
  const temporary = `${zipFile}.tmp-${crypto.randomBytes(4).toString('hex')}`;
  log('\nWriting dist.zip\n');
  try {
    writeZip(path.join(SOURCE_DIR, 'dist'), temporary);
    fs.renameSync(temporary, zipFile);
  } finally {
    fs.rmSync(temporary, { force: true });
  }

  const meta = {
    tag,
    plugins_hash: hash,
    version: `${tag}+custom.${hash.slice(0, 8)}`,
    plugins,
    private: isPrivate === true,
    built_at: Math.floor(Date.now() / 1000),
  };
  writeJson(path.join(output, 'dist.json'), meta);
  log(`Prepared ${meta.version} (${(fs.statSync(zipFile).size / 1048576).toFixed(1)} MB)\n`);
  return meta.version;
}

let busy = false;

async function runRequest() {
  const request = readJson(REQUEST) || {};
  fs.rmSync(REQUEST, { force: true });
  const state = {
    id: typeof request.id === 'string' ? request.id : crypto.randomBytes(6).toString('hex'),
    tag: typeof request.tag === 'string' ? request.tag : null,
    state: 'running',
    error: null,
    version: null,
    started_at: Math.floor(Date.now() / 1000),
    finished_at: null,
  };
  fs.writeFileSync(LOG, `Building a custom Junction from ${state.tag}\n`);
  writeJson(STATE, state);

  try {
    if (!state.tag || !TAG_RE.test(state.tag)) throw new BuildError('The build request has no valid Junction tag.');
    state.version = await build({ ...request, tag: state.tag });
    state.state = 'success';
    log('\n✓ Done.\n');
  } catch (error) {
    state.state = 'error';
    state.error = error.message;
    log(`\n✗ ${error.message}\n`);
    if (!(error instanceof BuildError)) console.error(error);
  } finally {
    state.finished_at = Math.floor(Date.now() / 1000);
    writeJson(STATE, state);
  }
}

function poll() {
  fs.writeFileSync(HEARTBEAT, String(Date.now()));
  if (busy || !fs.existsSync(REQUEST)) return;
  busy = true;
  runRequest()
    .catch((error) => console.error(error))
    .finally(() => {
      busy = false;
    });
}

function start() {
  fs.mkdirSync(BUILD_DIR, { recursive: true });
  fs.mkdirSync(OUTPUT_DIR, { recursive: true });
  const state = readJson(STATE);
  if (state && state.state === 'running') {
    writeJson(STATE, { ...state, state: 'error', error: 'The builder restarted during the build.', finished_at: Math.floor(Date.now() / 1000) });
  }
  console.log(`junction builder watching ${REQUEST}`);
  const tick = () => {
    try {
      poll();
    } catch (error) {
      console.error(error);
    }
    setTimeout(tick, POLL_MS);
  };
  tick();
}

if (import.meta.url === `file://${process.argv[1]}`) start();
