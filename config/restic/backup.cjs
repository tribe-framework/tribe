'use strict';

const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const KEY_FILE = '/etc/restic/password';
const PULLED_DIR = '/var/lib/restic';
const TIME_RE = /^([01]\d|2[0-3]):[0-5]\d$/;
const ID_RE = /^[0-9a-f]{8,64}$/;
const WEEK = 7 * 24 * 3600 * 1000;
const MAX_SNAPSHOTS = 60;

module.exports = ({ PROJECTS_DIR, STATE_DIR, LoomError, loomEnv, capture, run, must, append, launch, jobSummary }) => {
  const STATE = path.join(STATE_DIR, 'backup.json');
  const jobs = new Map();
  let current = null;
  let saving = false;

  const read = () => {
    let saved = {};
    try { saved = JSON.parse(fs.readFileSync(STATE, 'utf8')); } catch {}
    return { folder: '', daily: true, at: '03:00', day: '', last: null, pruned_at: 0, ...saved };
  };

  const write = (change) => {
    const temporary = `${STATE}.tmp`;
    fs.writeFileSync(temporary, `${JSON.stringify({ ...read(), ...change }, null, 2)}\n`, { mode: 0o600 });
    fs.renameSync(temporary, STATE);
  };

  const repository = (folder) => path.join(folder, `${path.basename(PROJECTS_DIR)}-backup`);
  const restic = (folder, args) => capture('restic', ['-r', repository(folder), '--password-file', KEY_FILE, ...args]);

  function clock() {
    const format = (timeZone) => new Intl.DateTimeFormat('sv-SE', { timeZone, dateStyle: 'short', timeStyle: 'short' }).format(new Date()).split(' ');
    const zone = loomEnv().DEFAULT_TIMEZONE || 'Asia/Kolkata';
    try {
      const [day, time] = format(zone);
      return { zone, day, time };
    } catch {
      const [day, time] = format('UTC');
      return { zone: 'UTC', day, time };
    }
  }

  async function version() {
    const match = (await capture('restic', ['version'])).out.match(/^restic (\d+)\.(\d+)\.\d+/);
    return { version: match ? match[0].slice(7) : null, is_usable: Boolean(match) && (Number(match[1]) > 0 || Number(match[2]) >= 17) };
  }

  async function assertRestic() {
    if (!(await version()).is_usable) throw new LoomError('Install or update restic first. Backups need restic 0.17 or later.');
  }

  function assertIdle() {
    if (current || saving) throw new LoomError('A backup job is still running.');
  }

  function configured() {
    const state = read();
    if (!state.folder) throw new LoomError('Choose a backup folder first.');
    return state;
  }

  async function open(folder) {
    const { code, err } = await restic(folder, ['cat', 'config', '--no-lock']);
    if (code === 10) throw new LoomError(`${folder} no longer holds the backup. If it is on a separate disk, check that the disk is mounted.`);
    if (code === 12) throw new LoomError(`The key in ${KEY_FILE} does not open the backup in ${folder}.`);
    if (code !== 0) throw new LoomError(`Could not open the backup in ${folder}. ${err.trim()}`);
  }

  function cleanFolder(value) {
    const raw = typeof value === 'string' ? value.trim() : '';
    if (!raw.startsWith('/') || /[\x00-\x1f]/.test(raw)) throw new LoomError('The backup folder must be an absolute path, such as /mnt/backup.');
    const folder = path.resolve(raw);
    const parent = path.dirname(folder);
    if (folder === '/') throw new LoomError('The backup folder cannot be the root of the server.');
    if (!fs.existsSync(parent)) throw new LoomError(`${parent} does not exist on the server. Create it or mount the disk first.`);
    const real = fs.existsSync(folder) ? fs.realpathSync(folder) : path.join(fs.realpathSync(parent), path.basename(folder));
    const projects = fs.realpathSync(PROJECTS_DIR);
    if (real === projects || real.startsWith(projects + path.sep)) throw new LoomError(`The backup folder cannot be inside ${PROJECTS_DIR}, because that is what is backed up.`);
    if (fs.existsSync(folder) && !fs.statSync(folder).isDirectory()) throw new LoomError(`${folder} is not a folder.`);
    return folder;
  }

  async function prepare(folder) {
    if (!fs.existsSync(KEY_FILE)) {
      fs.mkdirSync(path.dirname(KEY_FILE), { recursive: true });
      fs.writeFileSync(KEY_FILE, `${crypto.randomBytes(32).toString('base64url')}\n`, { mode: 0o600, flag: 'wx' });
    }
    fs.mkdirSync(folder, { recursive: true, mode: 0o700 });
    if ((await restic(folder, ['cat', 'config', '--no-lock'])).code !== 10) return open(folder);
    const { code, err } = await restic(folder, ['init']);
    if (code !== 0) throw new LoomError(`Could not create the backup in ${folder}. ${err.trim()}`);
  }

  async function set({ folder: wanted, daily, at }) {
    assertIdle();
    if (typeof daily !== 'boolean' || !TIME_RE.test(at)) throw new LoomError('Choose a time between 00:00 and 23:59.');
    saving = true;
    try {
      await assertRestic();
      const folder = cleanFolder(wanted);
      const isNew = folder !== read().folder;
      await (isNew ? prepare(folder) : open(folder));
      const { day, time } = clock();
      write({ folder, daily, at, day: time >= at ? day : '', ...(isNew ? { last: null, pruned_at: Date.now() } : {}) });
    } finally {
      saving = false;
    }
    return status();
  }

  function start(kind, work) {
    assertIdle();
    current = launch(jobs, kind, loomEnv().PROJECT_NAME, work, () => { current = null; });
    return { job: jobSummary(current) };
  }

  async function assertDatabase() {
    const loom = loomEnv();
    const host = loom.DB_HOST || `${loom.PROJECT_NAME}_mysql`;
    const { out } = await capture('docker', ['inspect', '-f', '{{.State.Running}}', host]);
    if (out.trim() !== 'true') throw new LoomError(`${host} is not running, so the database cannot be backed up.`);
  }

  const script = (name) => path.join(__dirname, name);

  async function backup(job) {
    const { folder, pruned_at: prunedAt } = configured();
    const last = { state: 'running', started_at: Date.now(), finished_at: null, error: null, warning: null };
    const finish = (change) => write({ last: Object.assign(last, { finished_at: Date.now() }, change) });
    write({ last });
    try {
      await assertRestic();
      await assertDatabase();
      await open(folder);
      await restic(folder, ['unlock']);
      const code = await run(job, 'bash', [script('restic-backup.sh'), PROJECTS_DIR, folder], __dirname);
      if (code !== 0 && code !== 3) throw new LoomError(`The backup stopped with code ${code}. The log shows why.`);
      finish({ state: 'success', warning: code === 3 ? 'Some files could not be read and are missing from the snapshot.' : null });
    } catch (e) {
      finish({ state: 'error', error: e.message });
      throw e;
    }
    if (Date.now() - prunedAt < WEEK) return;
    try {
      await must(job, 'bash', [script('restic-prune.sh'), PROJECTS_DIR, folder], __dirname);
      write({ pruned_at: Date.now() });
    } catch (e) {
      const warning = 'The snapshot was saved, but the weekly cleanup and check failed.';
      finish({ warning: [last.warning, warning].filter(Boolean).join(' ') });
      throw new LoomError(`${warning} ${e.message}`);
    }
  }

  const snapshotOf = (s) => ({
    id: s.short_id,
    time: Date.parse(s.time),
    paths: s.paths,
    size: s.summary?.total_bytes_processed ?? null,
    added: s.summary?.data_added_packed ?? null,
  });

  async function snapshots(folder, id) {
    await open(folder);
    const { code, out, err } = await restic(folder, ['snapshots', '--json', '--no-lock', ...(id ? [id] : [])]);
    if (code !== 0) throw new LoomError(`Could not list the snapshots. ${err.trim()}`);
    return JSON.parse(out).map(snapshotOf).sort((a, b) => b.time - a.time);
  }

  async function findSnapshot(folder, id) {
    if (typeof id !== 'string' || !ID_RE.test(id)) throw new LoomError('Invalid snapshot.');
    const [snapshot] = await snapshots(folder, id);
    if (!snapshot) throw new LoomError('This snapshot no longer exists.');
    return snapshot;
  }

  async function contents({ snapshot: id }) {
    const { folder } = configured();
    const { paths: [root] } = await findSnapshot(folder, id);
    const { code, out, err } = await restic(folder, ['ls', '--json', '--no-lock', id, root]);
    if (code !== 0) throw new LoomError(`Could not read the snapshot. ${err.trim()}`);
    const names = out.split('\n').filter(Boolean).map((line) => JSON.parse(line))
      .filter((node) => node.type === 'dir' && path.dirname(node.path ?? '') === root)
      .map((node) => node.name);
    return { names };
  }

  function restore({ snapshot: id, name = '' }) {
    const { folder } = configured();
    if (typeof name !== 'string' || name === '.' || name === '..' || /[\/\x00-\x1f]/.test(name)) throw new LoomError('Invalid folder name.');
    return start('restore', async (job) => {
      const { paths: [root] } = await findSnapshot(folder, id);
      const target = fs.mkdtempSync(path.join(folder, `restored-${id}-`));
      await must(job, 'restic', ['-r', repository(folder), '--password-file', KEY_FILE, 'restore', `${id}:${path.posix.join(root, name)}`, '--target', target], folder);
      append(job, `\nRestored to ${target}\nThe live projects were not changed.\n`);
    });
  }

  const update = () => start('restic', (job) => must(job, 'bash', [script('install-restic.sh')], __dirname));

  function pulls() {
    try {
      return fs.readdirSync(PULLED_DIR).filter((file) => file.endsWith('.pulled')).map((file) => {
        const [, at, code, source] = fs.readFileSync(path.join(PULLED_DIR, file), 'utf8').trim().match(/^(\d+) (\d+) (.+)$/);
        return { source, at: Number(at) * 1000, is_complete: code === '0' };
      });
    } catch {
      return [];
    }
  }

  function disk(folder) {
    try {
      const { bavail, bsize } = fs.statfsSync(folder);
      return { free: bavail * bsize, is_shared: fs.statSync(folder).dev === fs.statSync(PROJECTS_DIR).dev };
    } catch {
      return null;
    }
  }

  async function status() {
    const { folder, daily, at, last } = read();
    const tool = await version();
    const data = {
      restic: tool, folder, daily, at, last,
      zone: clock().zone, source: PROJECTS_DIR, key_file: KEY_FILE, pulls: pulls(),
      disk: folder ? disk(folder) : null, snapshots: [], total: 0, snapshots_error: null,
      job: jobSummary(current) || jobSummary([...jobs.values()].pop() || null),
    };
    if (!folder || !tool.is_usable) return data;
    try {
      const all = await snapshots(folder);
      return { ...data, snapshots: all.slice(0, MAX_SNAPSHOTS), total: all.length };
    } catch (e) {
      return { ...data, snapshots_error: e.message };
    }
  }

  function tick() {
    const { folder, daily, at, day: done } = read();
    if (!folder || !daily || current || saving) return;
    const { day, time } = clock();
    if (day === done || time < at) return;
    write({ day });
    start('backup', backup);
  }

  function schedule() {
    const { last } = read();
    if (last?.state === 'running') write({ last: { ...last, state: 'error', error: 'loomd restarted during the backup.', finished_at: Date.now() } });
    setInterval(() => {
      try { tick(); } catch (e) { console.error(e.message); }
    }, 30000);
  }

  async function handle(req) {
    switch (req.task) {
      case 'status': return status();
      case 'set': return set(req);
      case 'run': configured(); return start('backup', backup);
      case 'contents': return contents(req);
      case 'restore': return restore(req);
      case 'update': return update();
      case 'job': {
        const job = jobs.get(req.id);
        if (!job) throw new LoomError('Unknown job.');
        return { job: jobSummary(job, Number.isInteger(req.offset) ? req.offset : 0) };
      }
      default: throw new LoomError('Unknown task.');
    }
  }

  return { handle, schedule, tick };
};
