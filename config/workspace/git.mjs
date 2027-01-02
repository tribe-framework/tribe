import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { isUtf8 } from 'node:buffer';
import { spawn } from 'node:child_process';
import { ControlError, listen, randomId, readJson, readOrCreateSecret, sameText, sha1, writeJson, writeSecret } from './control.mjs';

const PROJECT_DIR = process.env.PROJECT_DIR || '/project';
const GIT_DIR = process.env.GIT_STATE_DIR || '/versions/git';
const PROJECT_NAME = process.env.PROJECT_NAME || 'tribe';
const JUNCTION_NAME = (process.env.JUNCTION_SLUG || 'junction').replace(/[-_]+/g, ' ').trim().replace(/(^| )\S/g, (c) => c.toUpperCase());
const CONTROL_PORT = Number(process.env.CONTROL_PORT || 4000);
const HTTP_PORT = Number(process.env.HTTP_PORT || 3000);
const REPO_NAME = `${PROJECT_NAME.replaceAll('_', '-')}.git`;
const OLD_REPO_NAME = `${PROJECT_NAME}.git`;
const REPO = path.join(GIT_DIR, REPO_NAME);
const TOKEN_FILES = { deploy: path.join(GIT_DIR, 'token'), read: path.join(GIT_DIR, 'token-read') };
const PLUGIN_FILE = path.join(PROJECT_DIR, 'config/tribe/app/git.php');
const DATA_FILE = path.join(GIT_DIR, 'data-branches.json');
const DATA_DIR = process.env.DATA_STATE_DIR || '/versions/data';
const DATA_BRANCH = /^data\/[a-z0-9][a-z0-9-]{0,80}$/;
const EMPTY_TREE = '4b825dc642cb6eb9a060e54bf8d69288fbee4904';
const GLOBAL_CONFIG = path.join(os.tmpdir(), 'tribe-gitconfig');
const WWW_DATA = 33;
const MAX_DIFF = 400 * 1024;
const MAX_LIST = 500;
const MAX_FILES = 2000;
const MAX_FILE = 2 * 1024 * 1024;
const MAX_READ = 60000;
const MAX_MATCHES = 200;
const MAX_EDITS = 30;
const LOG_FORMAT = '%H%x1f%an%x1f%at%x1f%s';
const HOSTED_PATHS = ['/*', '!/applications/', '!/AGENTS.md', '!/.gitignore'];
const HTTP_ROUTES = new Set(['info/refs', 'git-upload-pack', 'git-receive-pack']);
const CONFIG = {
  'safe.directory': '*',
  'core.hooksPath': '/dev/null',
  'core.fsmonitor': 'false',
  'core.quotePath': 'false',
  'commit.gpgSign': 'false',
  'receive.shallowUpdate': 'true',
  'receive.denyDeletes': 'true',
  'receive.denyNonFastForwards': 'true',
};

process.umask(0o002);
fs.writeFileSync(GLOBAL_CONFIG, '[safe]\n\tdirectory = *\n');

const isInstalled = () => fs.existsSync(PLUGIN_FILE);
const readTokens = () => (isInstalled() ? Object.fromEntries(Object.entries(TOKEN_FILES).map(([level, file]) => [level, readOrCreateSecret(file)])) : {});
if (!fs.existsSync(REPO) && fs.existsSync(path.join(GIT_DIR, OLD_REPO_NAME))) fs.renameSync(path.join(GIT_DIR, OLD_REPO_NAME), REPO);
let queue = Promise.resolve();

const exclusive = (work) => (body) => {
  const result = queue.then(() => work(body));
  queue = result.catch(() => {});
  return result;
};

function identity() {
  if (process.getuid() !== 0) return {};
  const own = path.join(PROJECT_DIR, '.git');
  return { uid: fs.statSync(fs.existsSync(own) ? own : PROJECT_DIR).uid, gid: WWW_DATA };
}

function gitEnv(extra = {}) {
  const entries = Object.entries(CONFIG);
  return {
    PATH: process.env.PATH,
    HOME: os.tmpdir(),
    LANG: 'C.UTF-8',
    GIT_TERMINAL_PROMPT: '0',
    GIT_CONFIG_NOSYSTEM: '1',
    GIT_CONFIG_GLOBAL: GLOBAL_CONFIG,
    GIT_OPTIONAL_LOCKS: '0',
    GIT_CONFIG_COUNT: String(entries.length),
    ...Object.fromEntries(entries.flatMap(([key, value], index) => [[`GIT_CONFIG_KEY_${index}`, key], [`GIT_CONFIG_VALUE_${index}`, value]])),
    GIT_AUTHOR_NAME: JUNCTION_NAME,
    GIT_AUTHOR_EMAIL: process.env.CONTACT_EMAIL || 'junction@localhost',
    GIT_COMMITTER_NAME: JUNCTION_NAME,
    GIT_COMMITTER_EMAIL: process.env.CONTACT_EMAIL || 'junction@localhost',
    ...extra,
  };
}

function exec(args, { cwd = PROJECT_DIR, env = {}, input = null, limit = Infinity } = {}) {
  return new Promise((resolve) => {
    const child = spawn('git', args, { cwd, env: gitEnv(env), stdio: [input === null ? 'ignore' : 'pipe', 'pipe', 'pipe'], ...identity() });
    const out = [];
    let size = 0;
    let err = '';
    child.stdout.on('data', (data) => {
      if (size < limit) out.push(data);
      size += data.length;
    });
    child.stderr.on('data', (data) => (err += data));
    child.on('error', (error) => resolve({ code: 127, out: '', err: error.message, truncated: false }));
    child.on('close', (code) => resolve({ code: code ?? 1, out: Buffer.concat(out).toString('utf8').slice(0, limit), err, truncated: size > limit }));
    if (input !== null) child.stdin.on('error', () => {}).end(input);
  });
}

async function git(args, options) {
  const { code, out, err } = await exec(args, options);
  if (code !== 0) throw new ControlError(`git ${args[0]} failed. ${(err || out).trim()}`);
  return out;
}

const line = async (args, options) => (await git(args, options)).trim();

const fields = (text) => text.split('\0').filter((entry) => entry !== '');

async function revision(name, cwd = PROJECT_DIR) {
  const { code, out } = await exec(['rev-parse', '--verify', '--quiet', `${name}^{commit}`], { cwd });
  return code === 0 ? out.trim() : null;
}

async function currentBranch() {
  const { code, out } = await exec(['symbolic-ref', '--quiet', '--short', 'HEAD']);
  if (code !== 0) throw new ControlError('The installation has no branch checked out. Run git checkout <branch> in the Tribe folder first.');
  return out.trim();
}

function assertOwnRepository() {
  const own = path.join(PROJECT_DIR, '.git');
  if (fs.existsSync(own) && !fs.statSync(own).isDirectory()) {
    throw new ControlError('The Tribe folder is a git worktree or submodule of another repository, which is not supported.');
  }
  return fs.existsSync(own);
}

function assertNoOperation() {
  for (const name of ['MERGE_HEAD', 'rebase-merge', 'rebase-apply', 'CHERRY_PICK_HEAD', 'REVERT_HEAD']) {
    if (fs.existsSync(path.join(PROJECT_DIR, '.git', name))) {
      throw new ControlError('A git merge or rebase is unfinished in the Tribe folder. Finish or abort it on the host first.');
    }
  }
}

const isReady = () => assertOwnRepository() && fs.existsSync(path.join(REPO, 'HEAD'));

function nestedRepositories() {
  const dir = path.join(PROJECT_DIR, 'applications');
  if (!fs.existsSync(dir)) return [];
  return fs
    .readdirSync(dir)
    .filter((name) => fs.existsSync(path.join(dir, name, '.git')))
    .map((name) => `applications/${name}`);
}

async function changes() {
  const entries = fields(await git(['status', '--porcelain=v1', '-z', '--untracked-files=all', '--no-renames']));
  return entries.map((entry) => {
    const code = entry.slice(0, 2);
    const state = code === '??' || code.includes('A') ? 'added' : code.includes('D') ? 'deleted' : 'modified';
    return { path: entry.slice(3), state };
  });
}

async function commits(range, limit = MAX_LIST) {
  const out = await git(['log', `--max-count=${limit}`, `--format=${LOG_FORMAT}`, range, '--']);
  return out
    .split('\n')
    .filter(Boolean)
    .map((entry) => {
      const [sha, author, time, ...subject] = entry.split('\x1f');
      return { sha, short: sha.slice(0, 7), author, time: Number(time), subject: subject.join('\x1f') };
    });
}

async function fetchHosted(branch) {
  const ref = `refs/remotes/tribe/${branch}`;
  if (await revision(`refs/heads/${branch}`, REPO)) {
    await git(['fetch', '--quiet', '--no-tags', '--no-write-fetch-head', REPO, `+refs/heads/${branch}:${ref}`]);
    return revision(ref);
  }
  return null;
}

async function withSnapshot(work) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'snapshot-'));
  try {
    const objects = path.join(dir, 'objects');
    fs.mkdirSync(objects);
    const index = path.join(dir, 'index');
    const live = path.join(PROJECT_DIR, '.git', 'index');
    if (fs.existsSync(live)) fs.copyFileSync(live, index);
    const { uid, gid } = identity();
    if (uid !== undefined) for (const file of [dir, objects, index]) if (fs.existsSync(file)) fs.chownSync(file, uid, gid);
    const env = {
      GIT_INDEX_FILE: index,
      GIT_OBJECT_DIRECTORY: objects,
      GIT_ALTERNATE_OBJECT_DIRECTORIES: path.join(PROJECT_DIR, '.git', 'objects'),
    };
    await git(['add', '--all'], { env });
    const tree = await line(['write-tree'], { env });
    const commit = await line(['commit-tree', tree, '-p', 'HEAD', '-m', 'snapshot'], { env });
    return await work(commit, env);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
}

async function mergeTree(ours, theirs, env = {}) {
  const { code, out, err } = await exec(['merge-tree', '--write-tree', '--allow-unrelated-histories', '--no-messages', '-z', ours, theirs], { env });
  if (code !== 0 && code !== 1) throw new ControlError(`git merge-tree failed. ${(err || out).trim()}`);
  const [tree, ...entries] = fields(out);
  const files = new Map();
  for (const entry of entries) {
    const tab = entry.indexOf('\t');
    const [mode, oid, stage] = entry.slice(0, tab).split(' ');
    const file = entry.slice(tab + 1);
    if (!files.has(file)) files.set(file, { path: file, server: null, remote: null });
    if (stage === '2') files.get(file).server = { mode, oid };
    if (stage === '3') files.get(file).remote = { mode, oid };
  }
  const all = [...files.values()];
  return {
    tree,
    gone: all.filter((file) => !file.server && !file.remote).map((file) => file.path),
    conflicts: all.filter((file) => file.server || file.remote),
  };
}

const conflictId = (theirs, conflicts) => sha1(JSON.stringify([theirs, conflicts]));

async function editTree(tree, removed, kept, flag) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'tree-'));
  try {
    const { uid, gid } = identity();
    if (uid !== undefined) fs.chownSync(dir, uid, gid);
    const env = { GIT_INDEX_FILE: path.join(dir, 'index') };
    await git(['read-tree', tree], { env });
    const records = [...removed.map((file) => `0 ${'0'.repeat(40)}\t${file}`), ...kept.map(({ mode, oid, path: file }) => `${mode} ${oid} 0\t${file}`)];
    await git(['update-index', '-z', flag, '--index-info'], { env, input: records.map((record) => `${record}\0`).join('') });
    return await line(['write-tree'], { env });
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
}

async function resolveTree({ tree, gone, conflicts }, resolutions) {
  if (!conflicts.length && !gone.length) return tree;
  const sides = conflicts.map((file) => ({ ...file[resolutions[file.path]], path: file.path }));
  return editTree(tree, [...gone, ...sides.filter((side) => !side.oid).map((side) => side.path)], sides.filter((side) => side.oid), '--replace');
}

async function outsideFiles(theirs) {
  const { code, out } = await exec(['merge-base', 'HEAD', theirs]);
  const files = fields(await git(['diff', '--name-only', '--no-renames', '-z', code === 0 ? out.trim() : 'HEAD', theirs, '--']));
  return files.filter((file) => !file.startsWith('applications/'));
}

function publicConflicts(conflicts) {
  return conflicts.map((file) => ({ path: file.path, server: Boolean(file.server), remote: Boolean(file.remote) }));
}

async function status() {
  const tokens = readTokens();
  const hosted = { repository: REPO_NAME, token: tokens.deploy, read_token: tokens.read };
  if (!isReady()) return { ...hosted, ready: false, branch: null };

  const branch = await currentBranch();
  const theirs = await fetchHosted(branch);
  const pending = await changes();
  const [ahead, behind] = theirs ? (await line(['rev-list', '--left-right', '--count', `HEAD...${theirs}`])).split(/\s+/).map(Number) : [0, 0];

  let conflicts = [];
  let id = null;
  if (behind > 0 && (ahead > 0 || pending.length)) {
    conflicts = await withSnapshot(async (ours, env) => (await mergeTree(ours, theirs, env)).conflicts);
    if (conflicts.length) id = conflictId(theirs, conflicts);
  }
  const outside = behind ? await outsideFiles(theirs) : [];

  return {
    ...hosted,
    ready: true,
    branch,
    ahead,
    behind,
    changes: pending.slice(0, MAX_LIST),
    changes_total: pending.length,
    incoming: behind ? await commits(`HEAD..${theirs}`) : [],
    outgoing: ahead && theirs ? await commits(`${theirs}..HEAD`) : [],
    history: await commits('HEAD', 30),
    conflicts: publicConflicts(conflicts),
    conflict_id: id,
    outside: outside.slice(0, MAX_LIST),
    outside_id: outside.length ? theirs : null,
    nested: nestedRepositories(),
  };
}

async function setup() {
  if (isReady()) return status();
  if (fs.existsSync(REPO)) throw new ControlError(`uploads/.versions/git/${REPO_NAME} already exists. Remove it on the host to start over.`);
  assertNoOperation();

  const { uid, gid } = identity();
  if (uid !== undefined) fs.chownSync(GIT_DIR, uid, gid);
  const own = path.join(PROJECT_DIR, '.git');
  const id = randomId();
  const fresh = `${own}.new-${id}`;
  const old = `${own}.old-${id}`;
  const staged = `${REPO}.tmp-${id}`;
  try {
    await git(['init', '--quiet', '--initial-branch=master', fresh]);
    fs.mkdirSync(path.join(fresh, '.git', 'info'), { recursive: true });
    fs.writeFileSync(path.join(fresh, '.git', 'info', 'exclude'), `${HOSTED_PATHS.join('\n')}\n`);
    const env = { GIT_DIR: path.join(fresh, '.git'), GIT_WORK_TREE: PROJECT_DIR };
    await git(['add', '--all'], { env });
    await git(['commit', '--quiet', '--allow-empty', '--no-verify', '-m', `Initial commit from ${JUNCTION_NAME}`], { env });

    await git(['init', '--quiet', '--bare', '--shared=group', '--initial-branch=master', staged], { cwd: GIT_DIR });
    for (const [key, value] of Object.entries({ 'receive.denyNonFastForwards': 'true', 'receive.shallowUpdate': 'true' })) {
      await git(['config', key, value], { cwd: staged });
    }
    await git(['push', '--quiet', staged, 'HEAD:refs/heads/master'], { env });

    if (fs.existsSync(own)) fs.renameSync(own, old);
    try {
      fs.renameSync(path.join(fresh, '.git'), own);
      fs.renameSync(staged, REPO);
    } catch (error) {
      if (fs.existsSync(old)) {
        fs.rmSync(own, { recursive: true, force: true });
        fs.renameSync(old, own);
      }
      throw error;
    }
  } finally {
    for (const dir of [fresh, staged]) fs.rmSync(dir, { recursive: true, force: true });
  }
  fs.rmSync(old, { recursive: true, force: true });
  return status();
}

async function assertKeepsIgnored(from, to) {
  const added = fields(await git(['diff', '--name-only', '--no-renames', '--diff-filter=A', '-z', from, to]));
  const present = added.filter((file) => fs.existsSync(path.join(PROJECT_DIR, file)));
  if (present.length) {
    throw new ControlError(`The incoming commits add files that exist here and are ignored by git: ${present.slice(0, 10).join(', ')}. Remove them from the incoming commits. Nothing was overwritten.`);
  }
}

const changedApplications = (files) => [...new Set(files.map((file) => file.match(/^applications\/([^/]+)\//)?.[1]).filter((name) => name && name !== 'custom' && name !== 'junction'))];

function advice(files, deploys) {
  const list = [];
  const some = (test) => files.some(test);
  if (some((file) => /^(docker-compose\.yml|config\/(?!tribe\/app\/|ember\/|junction\/dist\/|metadata\/|restic\/|ubuntu\/))/.test(file))) {
    list.push('Configuration files changed. Run docker compose up -d --force-recreate on the host to apply them.');
  }
  if (some((file) => file === 'applications/custom/composer.json' || file === 'config/tribe/app/composer.json')) {
    list.push('Composer packages changed. Run docker compose restart php_tribe on the host to install them.');
  }
  const deployed = changedApplications(files);
  if (deployed.length && !deploys) list.push(`Deploy ${deployed.join(' and ')} from Applications to publish the new code.`);
  return list;
}

async function sync({ message, resolutions, conflict_id: resolvedId, accepted, expected }) {
  if (!isReady()) throw new ControlError('Set up git first.');
  assertNoOperation();
  const branch = await currentBranch();
  const theirs = await fetchHosted(branch);
  const chosen = resolutions && typeof resolutions === 'object' ? resolutions : {};
  if (expected && expected !== theirs) {
    if ((await exec(['merge-base', '--is-ancestor', expected, 'HEAD'])).code === 0) return { message: 'This commit was already live.', advice: [], applications: [] };
    throw new ControlError('This commit is not the newest one in the hosted git. Pull, push, and send the new commit. Nothing was changed.');
  }

  const unresolved = (merged) =>
    merged.conflicts.length > 0 &&
    (resolvedId !== conflictId(theirs, merged.conflicts) || merged.conflicts.some((file) => !['server', 'remote'].includes(chosen[file.path])));

  const start = await revision('HEAD');
  const needsMerge = theirs !== null && (await exec(['merge-base', '--is-ancestor', theirs, 'HEAD'])).code !== 0;
  if (needsMerge) {
    if (accepted !== theirs && (await outsideFiles(theirs)).length) {
      throw new ControlError('The pushed commits change files outside the applications folder. Review them, then sync again. Nothing was changed.');
    }
    await withSnapshot(async (ours, env) => {
      if (unresolved(await mergeTree(ours, theirs, env))) {
        throw new ControlError('The server and the hosted git changed the same files. Choose a version for each file, then sync again. Nothing was changed.');
      }
    });
  }

  const pending = await changes();
  if (pending.length) {
    await git(['add', '--all']);
    if ((await exec(['diff', '--cached', '--quiet'])).code !== 0) {
      const text = typeof message === 'string' && message.trim() ? message.trim() : `Update from ${JUNCTION_NAME}: ${pending.length} ${pending.length === 1 ? 'file' : 'files'}`;
      await git(['commit', '--quiet', '--no-verify', '-F', '-'], { input: text });
    }
  }

  const ours = await revision('HEAD');
  let files = [];
  if (needsMerge) {
    let target = theirs;
    if ((await exec(['merge-base', '--is-ancestor', ours, theirs])).code !== 0) {
      const merged = await mergeTree(ours, theirs);
      if (unresolved(merged)) throw new ControlError('Files changed during the sync. Sync again.');
      const tree = await resolveTree(merged, chosen);
      target = await line(['commit-tree', tree, '-p', ours, '-p', theirs, '-m', `Merge pushed commits into ${branch}`]);
    }
    await assertKeepsIgnored(ours, target);
    files = fields(await git(['diff', '--name-only', '--no-renames', '-z', ours, target]));
    await git(['merge', '--quiet', '--ff-only', '--no-verify', target]);
  }

  const push = await exec(['push', '--quiet', REPO, `HEAD:refs/heads/${branch}`]);
  if (push.code !== 0) throw new ControlError(`The live files are up to date, but publishing to the hosted git failed. Sync again. ${push.err.trim()}`);

  const end = await revision('HEAD');
  return {
    ...(await status()),
    message: end === start && !files.length ? 'Everything is in sync.' : `Synced. ${pending.length} local ${pending.length === 1 ? 'change' : 'changes'} published, ${files.length} live ${files.length === 1 ? 'file' : 'files'} updated.`,
    advice: advice(files, Boolean(expected)),
    applications: changedApplications(files),
  };
}

function codePath(file) {
  const parts = typeof file === 'string' ? file.split('/') : [];
  const valid =
    parts.length > 2 &&
    parts[0] === 'applications' &&
    parts[1] !== 'junction' &&
    !/[\x00-\x1f\x7f\\]/.test(file) &&
    parts.every((part) => part && part !== '.' && part !== '..' && part.toLowerCase() !== '.git');
  if (!valid) throw new ControlError('Every path must be a file inside a folder of applications, such as applications/live/app/router.js.');
  return file;
}

function codeFolder(folder) {
  if (!folder || folder === 'applications') return 'applications';
  return codePath(`${String(folder).replace(/\/+$/, '')}/x`).slice(0, -2);
}

function liveStat(file) {
  try {
    return fs.lstatSync(path.join(PROJECT_DIR, file));
  } catch {
    return null;
  }
}

async function liveFiles(folder) {
  const files = fields(await git(['ls-files', '-z', '--cached', '--others', '--exclude-standard', '--', `:(literal)${folder}`]));
  return [...new Set(files)].filter((file) => !file.startsWith('applications/junction/') && liveStat(file)?.isFile());
}

async function liveFile(file) {
  const full = path.join(PROJECT_DIR, codePath(file));
  if (!(await liveFiles(file)).includes(file)) return null;
  if (fs.realpathSync(full) !== path.join(fs.realpathSync(PROJECT_DIR), file)) throw new ControlError(`${file} is behind a symbolic link.`);
  if (fs.statSync(full).size > MAX_FILE) throw new ControlError(`${file} is too large.`);
  const data = fs.readFileSync(full);
  if (!isUtf8(data) || data.includes(0)) throw new ControlError(`${file} is not a text file.`);
  return { content: data.toString('utf8'), version: sha1(data).slice(0, 12) };
}

async function codeList({ path: folder }) {
  if (!isReady()) throw new ControlError('Set up git first.');
  const files = await liveFiles(codeFolder(folder));
  return { files: files.slice(0, MAX_FILES), total: files.length };
}

async function codeRead({ path: file, start_line: start }) {
  if (!isReady()) throw new ControlError('Set up git first.');
  const live = await liveFile(file);
  if (!live) throw new ControlError(`${file} does not exist.`);
  const lines = live.content.split('\n');
  const first = Math.max(1, Number(start) || 1);
  let last = first - 1;
  let size = 0;
  while (last < lines.length && (last < first || size + lines[last].length < MAX_READ)) size += lines[last++].length + 1;
  return {
    path: file,
    version: live.version,
    total_lines: lines.length,
    next_line: last < lines.length ? last + 1 : null,
    content: lines.slice(first - 1, last).join('\n').slice(0, MAX_READ),
  };
}

async function codeSearch({ q, path: folder }) {
  if (!isReady()) throw new ControlError('Set up git first.');
  if (typeof q !== 'string' || !q.trim() || q.includes('\n')) throw new ControlError('Send q as one line of text.');
  const { code, out, err } = await exec(['grep', '--untracked', '--line-number', '-I', '-F', '-i', '-e', q, '--', `:(literal)${codeFolder(folder)}`, ':(exclude)applications/junction'], { limit: MAX_DIFF });
  if (code > 1) throw new ControlError(`git grep failed. ${err.trim()}`);
  const matches = out.split('\n').filter(Boolean);
  return { matches: matches.slice(0, MAX_MATCHES).map((match) => match.slice(0, 300)), more: matches.length > MAX_MATCHES };
}

function assertFree(file) {
  const parts = file.split('/');
  for (let count = 1; count <= parts.length; count++) {
    const stat = liveStat(parts.slice(0, count).join('/'));
    if (stat && (count === parts.length || !stat.isDirectory())) throw new ControlError(`${parts.slice(0, count).join('/')} exists and cannot be replaced. Nothing was changed.`);
  }
}

async function editedFile(change) {
  const file = codePath(change?.path);
  const live = await liveFile(file);
  if (change.delete === true) {
    if (!live) throw new ControlError(`${file} does not exist. Nothing was changed.`);
    return { path: file, content: null };
  }
  if (typeof change.content === 'string') {
    if (!live) assertFree(file);
    if (live && change.version !== live.version) throw new ControlError(`${file} exists. Read it, then send its current version with the new content. Nothing was changed.`);
    return { path: file, content: change.content };
  }
  if (typeof change.old_text !== 'string' || !change.old_text || typeof change.new_text !== 'string') {
    throw new ControlError(`Send content, old_text with new_text, or delete for ${file}. Nothing was changed.`);
  }
  if (!live) throw new ControlError(`${file} does not exist. Nothing was changed.`);
  const parts = live.content.split(change.old_text);
  if (parts.length !== 2) throw new ControlError(`old_text occurs ${parts.length - 1} times in ${file}. It must occur exactly once. Nothing was changed.`);
  return { path: file, content: parts.join(change.new_text) };
}

async function editedFiles(changes) {
  if (!isReady()) throw new ControlError('Set up git first.');
  if (!Array.isArray(changes) || !changes.length || changes.length > MAX_EDITS) throw new ControlError(`Send 1 to ${MAX_EDITS} changes.`);
  const files = [];
  for (const change of changes) files.push(await editedFile(change));
  if (new Set(files.map((file) => file.path)).size !== files.length) throw new ControlError('Send at most one change for each file. Nothing was changed.');
  const { code, out } = await exec(['check-ignore', '-z', '--stdin'], { input: files.map((file) => `${file.path}\0`).join('') });
  if (code === 0) throw new ControlError(`git ignores these files, so they cannot be edited: ${fields(out).join(', ')}. Nothing was changed.`);
  return files;
}

async function publish(message, build) {
  if (!isReady()) throw new ControlError('Set up git first.');
  assertNoOperation();
  const branch = await currentBranch();
  const theirs = await fetchHosted(branch);
  if (theirs && (await exec(['merge-base', '--is-ancestor', theirs, 'HEAD'])).code !== 0) {
    throw new ControlError(`The hosted git has commits that are not live. Ask the user to press Sync on the Git page in ${JUNCTION_NAME} first. Nothing was changed.`);
  }
  await sync({});

  const head = await revision('HEAD');
  const tree = await build(head);
  if (tree === (await line(['rev-parse', `${head}^{tree}`]))) throw new ControlError('The files already have this content. Nothing was changed.');
  const commit = await line(['commit-tree', tree, '-p', head, '-F', '-'], { input: `${message}\n\nUpdated-by: ${JUNCTION_NAME}\n` });
  await assertKeepsIgnored(head, commit);
  const files = fields(await git(['diff', '--name-only', '--no-renames', '-z', head, commit]));
  await git(['merge', '--quiet', '--ff-only', '--no-verify', commit]);

  const push = await exec(['push', '--quiet', REPO, `HEAD:refs/heads/${branch}`]);
  if (push.code !== 0) throw new ControlError(`The change is live, but publishing it to the hosted git failed. Sync on the Git page. ${push.err.trim()}`);
  return { commit, files, advice: advice(files, true), applications: changedApplications(files) };
}

async function codeCheck({ changes: list }) {
  return { files: (await editedFiles(list)).filter((file) => file.content !== null && file.path.endsWith('.php')) };
}

async function codeEdit({ message, changes: list }) {
  if (typeof message !== 'string' || !message.trim()) throw new ControlError('Send a message that describes the change.');
  const files = await editedFiles(list);
  return publish(message.trim(), async (head) => {
    const kept = [];
    for (const file of files.filter((entry) => entry.content !== null)) {
      const mode = (await git(['ls-tree', head, '--', `:(literal)${file.path}`])).split(' ')[0] || '100644';
      kept.push({ mode, path: file.path, oid: await line(['hash-object', '-w', '--no-filters', '--stdin'], { input: file.content }) });
    }
    return editTree(head, files.filter((file) => file.content === null).map((file) => file.path), kept, '--add');
  });
}

async function codeUndo({ commit }) {
  if (typeof commit !== 'string' || !/^[a-f0-9]{40}$/.test(commit) || (await exec(['merge-base', '--is-ancestor', commit, 'HEAD'])).code !== 0) throw new ControlError('This commit is not live.');
  const parents = (await line(['rev-list', '--parents', '-n', '1', commit])).split(' ').slice(1);
  if (parents.length !== 1) throw new ControlError('This commit cannot be undone from here.');
  const files = fields(await git(['diff', '--name-only', '--no-renames', '-z', parents[0], commit]));
  files.forEach(codePath);
  return publish(`Undo ${await line(['log', '-1', '--format=%s', commit])}`, async (head) => {
    const { code, out, err } = await exec(['merge-tree', '--write-tree', '--no-messages', `--merge-base=${commit}`, head, parents[0]]);
    if (code === 1) throw new ControlError('Later changes edited the same lines, so this change cannot be undone automatically. Nothing was changed.');
    if (code !== 0) throw new ControlError(`git merge-tree failed. ${err.trim()}`);
    return out.trim();
  });
}

const dataEntries = () => readJson(DATA_FILE) ?? [];

function dataEntry(name) {
  const entry = dataEntries().find((item) => item.name === name);
  if (!entry) throw new ControlError('Unknown data branch.');
  return entry;
}

function updateEntry(name, values) {
  writeJson(
    DATA_FILE,
    dataEntries().map((entry) => (entry.name === name ? { ...entry, ...values } : entry)),
  );
}

async function dataTip(name) {
  const tip = await revision(`refs/heads/${name}`, REPO);
  if (!tip) throw new ControlError('This branch no longer exists in the hosted git.');
  return tip;
}

function stagedDir(id) {
  if (typeof id !== 'string' || !/^[a-f0-9]{12}$/.test(id)) throw new ControlError('Invalid staging folder.');
  return path.join(DATA_DIR, id);
}

async function storeTree(id, { from = null, removed = [] } = {}) {
  const staged = stagedDir(id);
  const files = fs
    .readdirSync(staged, { recursive: true, withFileTypes: true })
    .filter((entry) => entry.isFile())
    .map((entry) => path.join(entry.parentPath, entry.name));
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'data-'));
  try {
    const { uid, gid } = identity();
    if (uid !== undefined) fs.chownSync(dir, uid, gid);
    const options = { cwd: REPO, env: { GIT_INDEX_FILE: path.join(dir, 'index') } };
    await git(['read-tree', from ?? '--empty'], options);
    const oids = files.length ? (await git(['hash-object', '-w', '--no-filters', '--stdin-paths'], { cwd: REPO, input: `${files.join('\n')}\n` })).trim().split('\n') : [];
    const records = [...removed.map((file) => `0 ${'0'.repeat(40)}\t${file}`), ...files.map((file, index) => `100644 ${oids[index]} 0\t${path.relative(staged, file)}`)];
    await git(['update-index', '-z', '--add', '--replace', '--index-info'], { ...options, input: records.map((record) => `${record}\0`).join('') });
    return await line(['write-tree'], options);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
}

const commitTree = (tree, message, parent) => line(['commit-tree', tree, ...(parent ? ['-p', parent] : []), '-F', '-'], { cwd: REPO, input: message });

async function dataChanges(entry, tip) {
  const parts = fields(await git(['diff', '--raw', '-z', '--no-renames', '--no-abbrev', entry.base, tip, '--'], { cwd: REPO }));
  const list = [];
  for (let index = 0; index < parts.length; index += 2) {
    const [, mode, , oid, state] = parts[index].split(' ');
    list.push({ path: parts[index + 1], oid, regular: mode.startsWith('100'), state: { A: 'added', D: 'deleted' }[state] ?? 'modified' });
  }
  return list;
}

async function dataList() {
  if (!isReady()) return { branches: [] };
  const branches = [];
  for (const entry of dataEntries()) {
    const tip = await revision(`refs/heads/${entry.name}`, REPO);
    branches.push({ ...entry, exists: tip !== null, changes: tip ? (await dataChanges(entry, tip)).length : 0 });
  }
  return { branches };
}

async function dataCreate({ id, name, message, entry }) {
  if (!isReady()) throw new ControlError('Set up git in Junction first.');
  if (typeof name !== 'string' || !DATA_BRANCH.test(name)) throw new ControlError('Invalid branch name.');
  const commit = await commitTree(await storeTree(id), message);
  await git(['update-ref', `refs/heads/${name}`, commit, '0'.repeat(40)], { cwd: REPO });
  writeJson(DATA_FILE, [{ ...entry, name, base: entry.kind === 'backup' ? EMPTY_TREE : commit, created_at: Math.floor(Date.now() / 1000), pushed_at: null }, ...dataEntries()]);
  return { branch: name, repository: REPO_NAME };
}

async function writeBlob(oid, file) {
  const output = fs.openSync(file, 'w');
  try {
    const code = await new Promise((resolve) => {
      const child = spawn('git', ['cat-file', 'blob', oid], { cwd: REPO, env: gitEnv(), stdio: ['ignore', output, 'ignore'], ...identity() });
      child.on('error', () => resolve(127));
      child.on('close', resolve);
    });
    if (code !== 0) throw new ControlError('Could not read a file of the branch.');
  } finally {
    fs.closeSync(output);
  }
}

async function dataRead({ branch, id }) {
  const entry = dataEntry(branch);
  const tip = await dataTip(branch);
  const dir = stagedDir(id);
  const result = [];
  for (const [index, { oid, ...change }] of (await dataChanges(entry, tip)).entries()) {
    const wanted = change.regular && change.state !== 'deleted' && /^(records|uploads)\//.test(change.path);
    if (wanted) await writeBlob(oid, path.join(dir, String(index)));
    result.push({ ...change, file: wanted ? String(index) : null });
  }
  return { tip, kind: entry.kind, changes: result };
}

async function dataFinish({ branch, source, tip, id, removed, backup }) {
  const time = Math.floor(Date.now() / 1000);
  const before = await dataTip(backup);
  const after = await commitTree(await storeTree(id), `State after the push of ${source}`);
  const undo = await commitTree(`${before}^{tree}`, `State before the push of ${source}`, after);
  await git(['update-ref', `refs/heads/${backup}`, undo, before], { cwd: REPO });
  updateEntry(backup, { base: after });
  if (!branch) return {};

  const commit = await commitTree(await storeTree(id, { from: tip, removed }), 'Pushed to the database', tip);
  const { code } = await exec(['update-ref', `refs/heads/${branch}`, commit, tip], { cwd: REPO });
  updateEntry(branch, { base: code === 0 ? commit : tip, pushed_at: time });
  return {};
}

async function dataDelete({ branch }) {
  const { name } = dataEntry(branch);
  if (await revision(`refs/heads/${name}`, REPO)) await git(['update-ref', '-d', `refs/heads/${name}`], { cwd: REPO });
  writeJson(
    DATA_FILE,
    dataEntries().filter((entry) => entry.name !== name),
  );
  await exec(['gc', '--quiet', '--prune=1.hour.ago'], { cwd: REPO });
  return dataList();
}

async function diff({ kind, path: file, sha }) {
  const show = async (args, options) => {
    const { code, out, err, truncated } = await exec(args, { ...options, limit: MAX_DIFF });
    if (code > 1) throw new ControlError(`git ${args[0]} failed. ${err.trim()}`);
    return { diff: out, truncated };
  };
  if (!isReady()) throw new ControlError('Set up git first.');

  if (kind === 'commit') {
    if (typeof sha !== 'string' || !/^[a-f0-9]{40}$/.test(sha)) throw new ControlError('Invalid commit.');
    return show(['show', '--format=%an, %ad%n%n%B', '--stat', '--patch', sha, '--']);
  }

  if (kind === 'data') return show(['diff', dataEntry(file).base, await dataTip(file), '--'], { cwd: REPO });

  if (typeof file !== 'string' || !file || file.includes('\0')) throw new ControlError('Invalid path.');
  const change = (await changes()).find((entry) => entry.path === file);

  if (kind === 'change') {
    if (!change) throw new ControlError('This file has no local changes.');
    return withSnapshot((ours, env) => show(['diff', 'HEAD', ours, '--', `:(literal)${file}`], { env }));
  }
  if (kind === 'conflict') {
    const theirs = await fetchHosted(await currentBranch());
    return withSnapshot((ours, env) => show(['diff', ours, theirs, '--', `:(literal)${file}`], { env }));
  }
  throw new ControlError('Unknown diff.');
}

async function rotateToken({ level }) {
  const name = level || 'deploy';
  if (!Object.hasOwn(TOKEN_FILES, name)) throw new ControlError('Unknown token.');
  writeSecret(TOKEN_FILES[name], randomId(24));
  const tokens = readTokens();
  return { token: tokens.deploy, read_token: tokens.read };
}

async function revokeTokens() {
  for (const file of Object.values(TOKEN_FILES)) fs.rmSync(file, { force: true });
  return {};
}

function levelOf(given) {
  if (typeof given !== 'string') return '';
  const tokens = readTokens();
  return Object.keys(tokens).find((level) => sameText(given, tokens[level])) ?? '';
}

function requestLevel(request) {
  const [scheme, value] = (request.headers.authorization ?? '').split(' ');
  if (!/^basic$/i.test(scheme) || !value) return '';
  const credentials = Buffer.from(value, 'base64').toString('utf8');
  return levelOf(credentials.slice(credentials.indexOf(':') + 1));
}

function serveGit(request, response) {
  const refuse = (code, text, headers = {}) => {
    response.writeHead(code, { 'Content-Type': 'text/plain', ...headers });
    response.end(`${text}\n`);
  };

  if (!isInstalled()) return refuse(404, 'Repository not found.');
  const url = new URL(request.url, 'http://git');
  const prefix = [REPO_NAME, OLD_REPO_NAME].map((name) => `/git/${name}/`).find((start) => url.pathname.startsWith(start));
  const route = prefix ? url.pathname.slice(prefix.length) : '';
  const level = requestLevel(request);
  if (!level) return refuse(401, `Use the access token from ${JUNCTION_NAME} as the password.`, { 'WWW-Authenticate': 'Basic realm="Tribe git"' });
  if (!HTTP_ROUTES.has(route) || !fs.existsSync(path.join(REPO, 'HEAD'))) return refuse(404, 'Repository not found.');
  if (level !== 'deploy' && (route === 'git-receive-pack' || url.searchParams.getAll('service').includes('git-receive-pack'))) return refuse(403, 'This token is read-only.');

  const child = spawn('git', ['http-backend'], {
    ...identity(),
    env: gitEnv({
      GIT_PROJECT_ROOT: GIT_DIR,
      GIT_HTTP_EXPORT_ALL: '1',
      GIT_PROTOCOL: request.headers['git-protocol'] ?? '',
      PATH_INFO: `/${REPO_NAME}/${route}`,
      QUERY_STRING: url.search.slice(1),
      REQUEST_METHOD: request.method,
      REMOTE_USER: 'junction',
      REMOTE_ADDR: request.socket.remoteAddress ?? '',
      CONTENT_TYPE: request.headers['content-type'] ?? '',
      ...(request.headers['content-length'] ? { CONTENT_LENGTH: request.headers['content-length'] } : {}),
      ...(request.headers['content-encoding'] ? { HTTP_CONTENT_ENCODING: request.headers['content-encoding'] } : {}),
    }),
    stdio: ['pipe', 'pipe', 'inherit'],
  });

  let head = Buffer.alloc(0);
  const onHead = (data) => {
    head = Buffer.concat([head, data]);
    const end = head.indexOf('\r\n\r\n');
    if (end === -1) return;
    child.stdout.off('data', onHead);
    const headers = {};
    let code = 200;
    for (const entry of head.subarray(0, end).toString('latin1').split('\r\n')) {
      const colon = entry.indexOf(':');
      const name = entry.slice(0, colon);
      const value = entry.slice(colon + 1).trim();
      if (name.toLowerCase() === 'status') code = parseInt(value, 10);
      else headers[name] = value;
    }
    response.writeHead(code, headers);
    response.write(head.subarray(end + 4));
    child.stdout.pipe(response);
  };
  child.stdout.on('data', onHead);
  child.on('error', () => refuse(500, 'git http-backend is not available.'));
  child.on('close', () => {
    if (!response.headersSent) refuse(500, 'git http-backend failed.');
  });
  child.stdin.on('error', () => {});
  request.pipe(child.stdin);
  response.on('close', () => child.kill());
}

listen({
  port: CONTROL_PORT,
  secretFile: path.join(GIT_DIR, 'secret'),
  actions: {
    status: exclusive(status),
    setup: exclusive(setup),
    sync: exclusive(sync),
    diff: exclusive(diff),
    rotate_token: exclusive(rotateToken),
    revoke_tokens: exclusive(revokeTokens),
    authorize: async ({ token }) => ({ level: levelOf(token) }),
    code_list: exclusive(codeList),
    code_read: exclusive(codeRead),
    code_search: exclusive(codeSearch),
    code_check: exclusive(codeCheck),
    code_edit: exclusive(codeEdit),
    code_undo: exclusive(codeUndo),
    data_list: exclusive(dataList),
    data_create: exclusive(dataCreate),
    data_read: exclusive(dataRead),
    data_finish: exclusive(dataFinish),
    data_delete: exclusive(dataDelete),
  },
});

const server = http.createServer(serveGit);
server.requestTimeout = 0;
server.listen(HTTP_PORT, '0.0.0.0', () => console.log(`git on ${HTTP_PORT}`));