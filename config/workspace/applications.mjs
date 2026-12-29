import fs from 'node:fs';
import http from 'node:http';
import net from 'node:net';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { ControlError, listen, randomId, readJson, sha1, writeJson } from './control.mjs';
import { isPublic } from './static.mjs';

const APPS_DIR = process.env.APPS_DIR || '/applications';
const STATE_DIR = process.env.STATE_DIR || '/state';
const SITES_DIR = process.env.SITES_DIR || '/sites';
const EMBER_DIR = process.env.EMBER_DIR || '/ember';
const STATIC_SERVER = path.join(import.meta.dirname, 'static.mjs');
const STATIC_STARTER = path.join(import.meta.dirname, 'static', 'index.html');
const CONTROL_PORT = Number(process.env.CONTROL_PORT || 4000);
const SERVE_PORT = Number(process.env.SERVE_CONTAINER_PORT || 4200);
const VITE_PORT = SERVE_PORT + 1;
const IDLE_MINUTES = Number(process.env.SERVE_IDLE_MINUTES || 30);
const SLOTS_FILE = path.join(STATE_DIR, 'slots.json');
const TARGETS = ['dist', 'dist-php'];
const RESERVED = new Set(['custom', 'junction', 'node_modules', 'vendor', 'test', 'ember', 'app', 'public']);
const NAME_RE = /^[a-z][a-z0-9-]{1,63}$/;
const INCOMING_RE = /^\.incoming-[a-f0-9]{12}$/;
const MAX_VERSIONS = 7;
const MAX_LOG = 1024 * 1024;
const MAX_TAIL = 6000;
const SERVE_TIMEOUT = 180000;

process.umask(0o002);

class Log {
  text = '';
  trimmed = 0;

  append(text) {
    this.text += text
      .replace(/\x1b\[[0-9;?]*[A-Za-z]/g, '')
      .replace(/^.*\(yndH\).*\n?|^>> Yes, overwrite.*\n?|^ *➜ .*\n?/gm, '');
    if (this.text.length > MAX_LOG) {
      const cut = this.text.length - MAX_LOG;
      this.text = this.text.slice(cut);
      this.trimmed += cut;
    }
  }

  read(offset) {
    const end = this.trimmed + this.text.length;
    const reset = offset > end || offset < this.trimmed;
    return { log: this.text.slice(reset ? 0 : offset - this.trimmed), offset: end, reset };
  }
}

let job = null;
let batch = [];
let served = null;

const appDir = (name) => path.join(APPS_DIR, name);

function slots() {
  const stored = readJson(SLOTS_FILE) ?? {};
  return Object.fromEntries(
    TARGETS.map((target) => {
      const slot = stored[target];
      return [target, slot && fs.existsSync(appDir(slot.name)) ? slot : null];
    }),
  );
}

function setSlot(target, slot) {
  writeJson(SLOTS_FILE, { ...slots(), [target]: slot });
}

function isEmberTribe(dir) {
  const manifest = readJson(path.join(dir, 'package.json'));
  return Boolean(manifest?.devDependencies?.['ember-tribe'] ?? manifest?.dependencies?.['ember-tribe']);
}

function typeOf(dir) {
  if (isEmberTribe(dir)) return 'ember';
  return fs.existsSync(path.join(dir, 'index.html')) && !fs.existsSync(path.join(dir, 'package.json')) ? 'static' : null;
}

function applications() {
  return fs
    .readdirSync(APPS_DIR, { withFileTypes: true })
    .filter((entry) => entry.isDirectory() && NAME_RE.test(entry.name) && !RESERVED.has(entry.name) && typeOf(appDir(entry.name)))
    .map((entry) => entry.name)
    .sort();
}

function assertName(name) {
  if (typeof name !== 'string' || !NAME_RE.test(name) || RESERVED.has(name)) {
    throw new ControlError('Use 2 to 64 lowercase letters, digits and hyphens for the folder name, starting with a letter. Some names, such as custom and junction, are reserved.');
  }
}

function assertTarget(target) {
  if (!TARGETS.includes(target)) throw new ControlError('The target must be dist or dist-php.');
}

function assertIdle() {
  if (job?.state === 'running') throw new ControlError(`${job.name} is still being ${job.kind === 'create' ? 'created' : 'deployed'}.`);
}

function assertAssignable(name, target, replace) {
  assertName(name);
  assertTarget(target);
  const current = slots();
  const other = TARGETS.find((entry) => entry !== target && current[entry]?.name === name);
  if (other) throw new ControlError(`${name} is already assigned to ${other}.`);
  const occupant = current[target]?.name ?? null;
  if (occupant !== null && occupant !== name && replace !== occupant) {
    throw new ControlError(`${target} already holds ${occupant}. Confirm that ${occupant} may be deleted.`);
  }
  return occupant;
}

async function deleteDirectory(dir) {
  await fs.promises.rm(dir, { recursive: true, force: true, maxRetries: 3 });
}

async function deleteApplication(name) {
  if (served?.name === name) await stopServing();
  const trash = path.join(APPS_DIR, `.incoming-${randomId()}`);
  fs.renameSync(appDir(name), trash);
  await deleteDirectory(trash);
}

async function assign(name, target, occupant) {
  if (occupant === name) return;
  setSlot(target, { name, php: target === 'dist-php', deployed_at: null });
  if (occupant !== null) await deleteApplication(occupant);
}

function childEnv(extra = {}) {
  return {
    PATH: process.env.PATH,
    HOME: process.env.HOME || STATE_DIR,
    LANG: 'C.UTF-8',
    CI: '1',
    FORCE_COLOR: '0',
    NODE_OPTIONS: '--max-old-space-size=3072',
    npm_config_cache: path.join(STATE_DIR, 'home', 'npm-cache'),
    npm_config_update_notifier: 'false',
    npm_config_fund: 'false',
    npm_config_audit: 'false',
    ...Object.fromEntries(['HTTPS_PROXY', 'HTTP_PROXY', 'NO_PROXY', 'NODE_EXTRA_CA_CERTS'].filter((key) => process.env[key]).map((key) => [key, process.env[key]])),
    ...extra,
  };
}

function start(owner, command, args, cwd, { input = null, env = {} } = {}) {
  if (owner.stopped) throw new ControlError('Stopped.');
  owner.log.append(`\n$ ${[command, ...args].join(' ')}\n`);
  const child = spawn(command, args, { cwd, env: childEnv(env), detached: true, stdio: [input === null ? 'ignore' : 'pipe', 'pipe', 'pipe'] });
  owner.child = child;
  child.stdout.setEncoding('utf8').on('data', (data) => owner.log.append(data));
  child.stderr.setEncoding('utf8').on('data', (data) => owner.log.append(data));
  if (input !== null) child.stdin.on('error', () => {}).end(input);
  child.finished = new Promise((resolve) => {
    child.on('error', (error) => {
      owner.log.append(`${error.message}\n`);
      resolve(127);
    });
    child.on('close', (code) => resolve(code ?? 1));
  });
  return child;
}

async function run(owner, command, args, cwd, options) {
  const code = await start(owner, command, args, cwd, options).finished;
  if (owner.stopped) throw new ControlError('Stopped.');
  if (code !== 0) throw new ControlError(`${[command, ...args].join(' ')} exited with code ${code}.`);
}

function installStamp(dir) {
  return sha1(['package.json', 'package-lock.json'].map((name) => {
    const file = path.join(dir, name);
    return fs.existsSync(file) ? fs.readFileSync(file, 'utf8') : '';
  }).join('\0'));
}

const stampFile = (dir) => path.join(dir, 'node_modules', '.junction-install');

const markInstalled = (dir) => fs.writeFileSync(stampFile(dir), installStamp(dir));

async function install(owner, dir) {
  if (fs.existsSync(stampFile(dir)) && fs.readFileSync(stampFile(dir), 'utf8') === installStamp(dir)) return;
  fs.rmSync(stampFile(dir), { force: true });
  let installed = false;
  if (fs.existsSync(path.join(dir, 'package-lock.json'))) {
    installed = await run(owner, 'npm', ['ci', '--loglevel=error'], dir).then(() => true, (error) => {
      if (owner.stopped) throw error;
      return false;
    });
  }
  if (!installed) await run(owner, 'npm', ['install', '--loglevel=error'], dir);
  markInstalled(dir);
}

function startJob(kind, name, target, work) {
  assertIdle();
  const current = { id: randomId(), kind, name, target, state: 'running', error: null, started_at: Date.now(), finished_at: null, log: new Log(), child: null, stopped: false };
  job = current;
  current.done = work(current)
    .then(() => {
      current.state = 'success';
      current.log.append('\n✓ Done.\n');
    })
    .catch((error) => {
      current.state = 'error';
      current.error = error.message;
      current.log.append(`\n✗ ${error.message}\n`);
      if (!(error instanceof ControlError)) console.error(error);
    })
    .finally(() => {
      current.finished_at = Date.now();
    });
}

const summary = (entry) => {
  if (!entry) return null;
  const { log, child, stopped, done, ...rest } = entry;
  return rest;
};

function create({ name, target, replace, type }) {
  assertIdle();
  const occupant = assertAssignable(name, target, replace);
  if (fs.existsSync(appDir(name))) throw new ControlError(`applications/${name} already exists.`);

  startJob('create', name, target, async (current) => {
    const work = path.join(APPS_DIR, `.incoming-${randomId()}`);
    try {
      fs.mkdirSync(path.join(work, 'applications'), { recursive: true });
      const created = path.join(work, 'applications', name);
      if (type === 'static') {
        fs.mkdirSync(created);
        fs.writeFileSync(path.join(created, 'index.html'), fs.readFileSync(STATIC_STARTER));
        current.log.append(`Created applications/${name}/index.html\n`);
      } else {
        fs.mkdirSync(path.join(work, 'config'), { recursive: true });
        fs.cpSync(EMBER_DIR, path.join(work, 'config', 'ember'), { recursive: true });
        fs.writeFileSync(path.join(work, '.flame'), '');
        await run(current, 'bash', ['-c', 'chmod +x ./config/ember/ember-init.sh; bash ./config/ember/ember-init.sh;'], work, { input: `${name}\n` });

        if (!isEmberTribe(created)) throw new ControlError('ember-init.sh did not create an ember-tribe application.');
        fs.rmSync(path.join(created, '.git'), { recursive: true, force: true });
        if (fs.existsSync(path.join(created, 'node_modules'))) markInstalled(created);
      }
      if (fs.existsSync(appDir(name))) throw new ControlError(`applications/${name} already exists.`);
      fs.renameSync(created, appDir(name));
      await assign(name, target, occupant);
    } finally {
      await deleteDirectory(work);
    }
  });
  return status();
}

async function adopt({ incoming, name, target, replace }) {
  if (typeof incoming !== 'string' || !INCOMING_RE.test(incoming)) throw new ControlError('Invalid upload.');
  const source = path.join(APPS_DIR, incoming);
  try {
    assertIdle();
    const occupant = assertAssignable(name, target, replace);
    if (!typeOf(source)) throw new ControlError('This folder is not an application. An Ember application lists ember-tribe in package.json. A static application has index.html and no package.json.');
    if (fs.existsSync(appDir(name))) {
      if (occupant !== name || replace !== name) throw new ControlError(`applications/${name} already exists.`);
      await deleteApplication(name);
    }
    fs.renameSync(source, appDir(name));
    await assign(name, target, occupant);
  } finally {
    await deleteDirectory(source);
  }
  return status();
}

async function assignExisting({ name, target, replace }) {
  assertIdle();
  const occupant = assertAssignable(name, target, replace);
  if (!applications().includes(name)) throw new ControlError(`applications/${name} is not an Ember or static application.`);
  if (occupant !== name) await assign(name, target, occupant);
  return status();
}

async function remove({ name }) {
  assertIdle();
  assertName(name);
  if (!applications().includes(name)) throw new ControlError(`applications/${name} is not an Ember or static application.`);
  await deleteApplication(name);
  writeJson(SLOTS_FILE, slots());
  return status();
}

function setPhp({ target, enabled }) {
  assertTarget(target);
  const slot = slots()[target];
  if (!slot) throw new ControlError(`${target} has no application.`);
  if (typeof enabled !== 'boolean') throw new ControlError('enabled must be true or false.');
  setSlot(target, { ...slot, php: enabled });
  return status();
}

function serveHost() {
  try {
    return new URL(process.env.SERVE_URL).hostname;
  } catch {
    return '';
  }
}

const answers = () =>
  new Promise((resolve) => {
    const request = http.get({ host: '127.0.0.1', port: VITE_PORT, path: '/', timeout: 20000 }, (response) => {
      response.resume();
      resolve(true);
    });
    request.on('timeout', () => request.destroy());
    request.on('error', () => resolve(false));
  });

async function changedAt(dir, top = true) {
  let latest = 0;
  for (const entry of await fs.promises.readdir(dir, { withFileTypes: true }).catch(() => [])) {
    if (entry.name === 'node_modules' || entry.name === '.git' || (top && (entry.name === 'dist' || entry.name === 'tmp'))) continue;
    const file = path.join(dir, entry.name);
    if (entry.isDirectory()) {
      latest = Math.max(latest, await changedAt(file, false));
    } else {
      const stat = await fs.promises.stat(file).catch(() => null);
      latest = Math.max(latest, stat?.mtimeMs ?? 0);
    }
  }
  return latest;
}

async function stopWhenIdle() {
  const current = served;
  const limit = IDLE_MINUTES * 60000;
  if (current?.state !== 'running' || Date.now() - current.used_at < limit) return;
  current.used_at = Math.max(current.used_at, await changedAt(appDir(current.name)));
  if (served !== current || current.stopped || Date.now() - current.used_at < limit) return;
  await stopServing();
  if (served) return;
  current.state = 'error';
  current.error = `Stopped after ${IDLE_MINUTES} minutes without use. Press Serve to start it again.`;
  current.log.append(`\n${current.error}\n`);
  served = current;
}

function proxy(request, response) {
  if (served?.state !== 'running') {
    response.writeHead(503, { 'Content-Type': 'text/plain' });
    response.end('The dev server is not running. Press Serve in Junction to start it.\n');
    return;
  }
  served.used_at = Date.now();
  const upstream = http.request({ host: '127.0.0.1', port: VITE_PORT, method: request.method, path: request.url, headers: request.headers }, (answer) => {
    response.writeHead(answer.statusCode, answer.headers);
    answer.pipe(response);
  });
  upstream.on('error', () => {
    if (response.headersSent) response.destroy();
    else response.writeHead(502).end();
  });
  response.on('close', () => upstream.destroy());
  request.pipe(upstream);
}

function proxySocket(request, socket, head) {
  socket.on('error', () => {});
  if (served?.state !== 'running') {
    socket.destroy();
    return;
  }
  const upstream = net.connect(VITE_PORT, '127.0.0.1', () => {
    const headers = [];
    for (let i = 0; i < request.rawHeaders.length; i += 2) headers.push(`${request.rawHeaders[i]}: ${request.rawHeaders[i + 1]}`);
    upstream.write(`${request.method} ${request.url} HTTP/1.1\r\n${headers.join('\r\n')}\r\n\r\n`);
    upstream.write(head);
    upstream.pipe(socket).pipe(upstream);
  });
  upstream.on('error', () => socket.destroy());
  upstream.on('close', () => socket.destroy());
  socket.on('close', () => upstream.destroy());
}

async function startServer(current, dir) {
  if (typeOf(dir) === 'static') return start(current, 'node', [STATIC_SERVER, dir, String(VITE_PORT)], dir);
  await install(current, dir);
  const vite = path.join(dir, 'node_modules', '.bin', 'vite');
  if (!fs.existsSync(vite)) throw new ControlError('Vite is not installed in this application.');

  return start(current, vite, ['--host', '127.0.0.1', '--port', String(VITE_PORT), '--strictPort'], dir, {
    env: { __VITE_ADDITIONAL_SERVER_ALLOWED_HOSTS: serveHost() },
  });
}

async function runServer(current) {
  const child = await startServer(current, appDir(current.name));
  let exited = false;
  child.finished.then(() => {
    exited = true;
  });

  const deadline = Date.now() + SERVE_TIMEOUT;
  while (!exited && !(await answers())) {
    if (Date.now() > deadline) throw new ControlError('The dev server did not answer in time.');
    await new Promise((resolve) => setTimeout(resolve, 500));
  }
  if (!exited) {
    current.used_at = Date.now();
    current.state = 'running';
  }
  const code = await child.finished;
  if (!current.stopped) throw new ControlError(`The dev server exited with code ${code}.`);
}

function beginServing(name) {
  const current = { name, state: 'starting', error: null, started_at: Date.now(), used_at: Date.now(), log: new Log(), child: null, stopped: false };
  served = current;
  current.done = runServer(current).catch((error) => {
    kill(current.child);
    if (current.stopped) return;
    current.state = 'error';
    current.error = error.message;
    current.log.append(`\n✗ ${error.message}\n`);
  });
}

function kill(child, signal = 'SIGTERM') {
  if (!child?.pid) return;
  try {
    process.kill(-child.pid, signal);
  } catch {
    return;
  }
}

function terminate(owner) {
  owner.stopped = true;
  const { child } = owner;
  if (!child) return;
  kill(child);
  const timer = setTimeout(() => kill(child, 'SIGKILL'), 5000);
  child.finished.then(() => clearTimeout(timer));
}

async function stopServing() {
  const current = served;
  if (!current) return;
  terminate(current);
  await current.done;
  if (served === current) served = null;
}

function cancel() {
  if (job?.state === 'running') terminate(job);
  return status();
}

async function serve({ name }) {
  if (!Object.values(slots()).some((slot) => slot?.name === name)) throw new ControlError('Assign this application to dist or dist-php first.');
  if (job?.state === 'running' && job.name === name) throw new ControlError(`${name} is being deployed.`);
  await stopServing();
  beginServing(name);
  return status();
}

async function stop() {
  await stopServing();
  return status();
}

function versions(target) {
  const prefix = `${target}-`;
  return fs
    .readdirSync(SITES_DIR)
    .filter((entry) => entry.startsWith(prefix) && /^\d+$/.test(entry.slice(prefix.length)))
    .sort((a, b) => Number(b.slice(prefix.length)) - Number(a.slice(prefix.length)));
}

async function publish(target, dist, filter = () => true) {
  const staged = path.join(SITES_DIR, `.deploy-${target}`);
  const live = path.join(SITES_DIR, target);
  await deleteDirectory(staged);
  await fs.promises.cp(dist, staged, { recursive: true, filter });
  if (fs.existsSync(live)) {
    let timestamp = Math.floor(Date.now() / 1000);
    while (fs.existsSync(path.join(SITES_DIR, `${target}-${timestamp}`))) timestamp += 1;
    fs.renameSync(live, path.join(SITES_DIR, `${target}-${timestamp}`));
  }
  fs.renameSync(staged, live);
  for (const entry of versions(target).slice(MAX_VERSIONS)) await deleteDirectory(path.join(SITES_DIR, entry));
}

async function deploy({ target }) {
  assertIdle();
  assertTarget(target);
  const slot = slots()[target];
  if (!slot) throw new ControlError(`${target} has no application.`);

  startJob('deploy', slot.name, target, async (current) => {
    const dir = appDir(slot.name);
    const dist = path.join(dir, 'dist');
    const isStatic = typeOf(dir) === 'static';
    const resume = !isStatic && served?.name === slot.name && served.state !== 'error';
    if (resume) {
      current.log.append('The dev server pauses during the build.\n');
      await stopServing();
    }
    try {
      if (isStatic) {
        await publish(target, dir, (source) => isPublic(path.relative(dir, source)));
      } else {
        await install(current, dir);
        await deleteDirectory(dist);
        await run(current, 'npm', ['run', 'build'], dir);
        if (!fs.existsSync(path.join(dist, 'index.html'))) throw new ControlError('The build did not create dist/index.html.');
        if (slot.php) {
          if (!fs.existsSync(path.join(dir, 'php-dist'))) throw new ControlError('This application has no php-dist script. Turn off PHP or add the script.');
          await run(current, 'node', ['php-dist'], dir);
        }
        await publish(target, dist);
      }
      setSlot(target, { ...slots()[target], deployed_at: Math.floor(Date.now() / 1000) });
      current.log.append(`\nPublished to uploads/sites/${target}\n`);
    } finally {
      if (resume && !served) beginServing(slot.name);
    }
  });
  return status();
}

function check({ names }) {
  assertIdle();
  if (batch.some((entry) => entry.state === 'waiting')) throw new ControlError('Other applications are still being deployed.');
  const unknown = names.filter((name) => !Object.values(slots()).some((slot) => slot?.name === name));
  if (unknown.length) throw new ControlError(`${unknown.join(', ')} is not assigned to dist or dist-php. Assign it under Applications in Junction. Nothing was changed.`);
  return {};
}

async function runBatch(entries) {
  for (const entry of entries) {
    if (entry.state !== 'waiting') continue;
    entry.state = 'running';
    try {
      await deploy({ target: entry.target });
      const current = job;
      await current.done;
      entry.state = current.state;
      entry.error = current.error;
      if (current.state === 'error') entry.log = current.log.text.slice(-MAX_TAIL);
      if (current.stopped) for (const other of entries) if (other.state === 'waiting') Object.assign(other, { state: 'error', error: 'Stopped.' });
    } catch (error) {
      entry.state = 'error';
      entry.error = error.message;
    }
    entry.finished_at = Math.floor(Date.now() / 1000);
  }
}

function deployAll({ names }) {
  const current = slots();
  const targets = TARGETS.filter((target) => names.includes(current[target]?.name));
  if (targets.length) {
    batch = targets.map((target) => ({ name: current[target].name, target, state: 'waiting', error: null, finished_at: null }));
    runBatch(batch);
  }
  return { started: targets.length > 0, unassigned: names.filter((name) => !targets.some((target) => current[target].name === name)) };
}

function status() {
  const current = slots();
  const assigned = new Set(Object.values(current).map((slot) => slot?.name));
  const serving = summary(served);
  return {
    slots: Object.fromEntries(Object.entries(current).map(([target, slot]) => [target, slot && { ...slot, type: typeOf(appDir(slot.name)) }])),
    unassigned: applications().filter((name) => !assigned.has(name)),
    job: summary(job),
    serve: serving,
  };
}

function log({ stream, offset }) {
  const owner = stream === 'serve' ? served : job;
  return { ...status(), ...(owner ? owner.log.read(Number(offset) || 0) : { log: '', offset: 0, reset: true }) };
}

function cleanUp() {
  for (const entry of fs.readdirSync(APPS_DIR)) {
    const file = path.join(APPS_DIR, entry);
    if (INCOMING_RE.test(entry) && Date.now() - fs.statSync(file).mtimeMs > 3600000) {
      deleteDirectory(file).catch((error) => console.error(error));
    }
  }
}

fs.mkdirSync(path.join(STATE_DIR, 'home'), { recursive: true });
cleanUp();
listen({
  port: CONTROL_PORT,
  secretFile: path.join(STATE_DIR, 'secret'),
  actions: { status, log, create, adopt, assign: assignExisting, remove, php: setPhp, serve, stop, deploy, cancel, check, deploy_all: deployAll, builds: () => ({ builds: batch }) },
});

http
  .createServer(proxy)
  .on('upgrade', proxySocket)
  .listen(SERVE_PORT, '0.0.0.0');

setInterval(() => stopWhenIdle().catch((error) => console.error(error)), Math.min(60000, IDLE_MINUTES * 15000));

for (const signal of ['SIGTERM', 'SIGINT']) {
  process.on(signal, async () => {
    kill(job?.child);
    await stopServing();
    process.exit(0);
  });
}