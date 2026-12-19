// Launched by mcp.sh against a new loopback fixture. Never print a token.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT ?? 'playwright');
const board = process.env.BOARD;
const { project, other, rules, long, foreign, task, hidden, tokens } = JSON.parse(readFileSync(process.argv[2], 'utf8'));
let id = 0;

async function rpc(who, path, method, params = {}) {
    const response = await fetch(new URL(path, board), {
        method: 'POST',
        headers: { Authorization: `Bearer ${tokens[who]}`, 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' },
        body: JSON.stringify({ jsonrpc: '2.0', id: ++id, method, params }),
    });
    return { status: response.status, ...(await response.json().catch(() => ({}))) };
}

async function call(who, name, args, path = 'mcp') {
    const reply = await rpc(who, path, 'tools/call', { name, arguments: args });
    if (reply.error || !reply.result || reply.result.isError) {
        return { refused: reply.error?.message ?? reply.result?.content.map(part => part.text).join(' ') ?? `HTTP ${reply.status}`, reply };
    }
    return JSON.parse(reply.result.content[0].text);
}

async function ok(...args) {
    const result = await call(...args);
    assert.ok(!('refused' in result), `${args[0]} ${args[1]} ${args[2].action}: ${result.refused}`);
    return result;
}

async function refused(pattern, ...args) {
    const result = await call(...args);
    assert.match(result.refused ?? 'not refused', pattern, `${args[0]} ${args[1]} ${args[2].action}`);
    return result.reply;
}

// What each credential sees.
const READ = 'context_read';
const WRITE = 'context_write';
for (const [who, names] of [['member', [READ, WRITE]], ['viewer', [READ, WRITE]], ['memberRead', [READ]]]) {
    const tools = (await rpc(who, 'mcp', 'tools/list')).result.tools.filter(tool => tool.name.startsWith('context_'));
    assert.deepEqual(tools.map(tool => tool.name).sort(), names, who);
    for (const tool of tools) {
        assert.equal(tool.annotations.readOnlyHint, tool.name === READ);
        const bytes = Buffer.byteLength(JSON.stringify(tool.inputSchema));
        assert.ok(bytes < 5000, tool.name);
        if (who === 'member') {
            console.log(`  ${tool.name}: "${tool.title ?? tool.annotations.title}", schema ${bytes} bytes, description ${Buffer.byteLength(tool.description)} bytes`);
        }
    }
    const properties = Object.assign({}, ...tools.map(tool => tool.inputSchema.properties));
    assert.equal(properties.budget.maximum, 200000);
    assert.ok(names.length === 1 || properties.scope_type.enum.join() === 'project,swimlane,task');
}
console.log('PASS tools/list: both tools for a write token, context_read alone for a read-only one');

const read = (who, action, args = {}) => ok(who, READ, { action, ...args });
const bundle = await read('viewer', 'get', { task_id: task });
assert.equal(bundle.logged, true);
assert.match(bundle.markdown, /Write tests first\. Then ship\./);
const index = bundle.docs.find(doc => doc.title === 'House rules');
const doc = await read('viewer', 'doc', { doc_id: index.id });
assert.deepEqual([doc.id, doc.revision, doc.body, doc.body_bytes, doc.next_body_offset], [rules, 2, 'Write tests first. Then ship.', 29, null]);
assert.equal((await read('viewer', 'doc', { doc_id: rules, revision: 1 })).body, 'Write tests first.');
assert.deepEqual((await read('viewer', 'list', { project_id: project, query: 'tests' })).map(row => row.id), [rules]);
assert.deepEqual((await read('viewer', 'list', { project_id: project })).map(row => row.title), ['House rules', 'Long brief']);
const history = await read('viewer', 'history', { doc_id: rules });
assert.deepEqual([history.revisions.map(row => [row.revision, row.author]), history.next_offset], [[[2, 'member'], [1, 'member']], null]);

let text = '';
let parts = 0;
for (let offset = 0; offset !== null; parts++) {
    const part = await read('viewer', 'doc', { doc_id: long, body_offset: offset });
    text += part.body;
    offset = part.next_body_offset;
}
assert.equal(text, 'é😀 brief '.repeat(20000));
const first = await read('member', 'export', { project_id: project, limit: 1 });
assert.deepEqual([first.files.map(file => file.path), first.next_offset], [['house-rules.md'], 1]);
assert.deepEqual((await read('member', 'export', { project_id: project, offset: 1 })).files.map(file => file.path), ['long-brief.md']);
const log = await read('member', 'deliveries', { project_id: project, task_id: task });
assert.deepEqual([log.total, log.deliveries[0].username, log.next_offset], [1, 'viewer', null]);
console.log(`PASS get, doc (a long one in ${parts} parts), list, history, export and deliveries`);

// The same read with a read-only token leaves no trace in the delivery log.
const silent = await read('viewerRead', 'get', { task_id: task });
assert.deepEqual([silent.logged, silent.markdown], [false, bundle.markdown]);
await refused(/context_overflow/, 'viewerRead', READ, { action: 'get', task_id: task, budget: 10 });
assert.deepEqual(await read('memberRead', 'deliveries', { project_id: project }), await read('member', 'deliveries', { project_id: project }));
assert.equal((await read('memberRead', 'deliveries', { project_id: project })).total, 1);
assert.deepEqual((await read('memberRead', 'deliveries', { project_id: project })).deliveries[0].count, 1);
console.log('PASS a read-only token gets the same bundle and writes no delivery row');

const overflow = await refused(/^context_overflow: the required context needs \d+ tokens, and a budget of 100 leaves 80\. Raise budget\. Largest required docs: #\d+ House rules\.$/, 'viewer', READ, { action: 'get', task_id: task, budget: 100 });
console.log('  ' + overflow.result.content[0].text);

// Who is refused.
await refused(/Access denied/, 'viewer', READ, { action: 'export', project_id: project });
await refused(/Access denied/, 'viewer', READ, { action: 'deliveries', project_id: project });
for (const args of [{ action: 'get', task_id: task }, { action: 'doc', doc_id: rules }, { action: 'list', project_id: project }, { action: 'history', doc_id: rules },
    { action: 'export', project_id: project }, { action: 'deliveries', project_id: project }]) {
    await refused(/^Access denied$/, 'outsider', READ, args);
}
for (const args of [{ action: 'get', task_id: hidden }, { action: 'doc', doc_id: foreign }, { action: 'history', doc_id: foreign }, { action: 'history', doc_id: 99999 }]) {
    await refused(/^Access denied$/, 'member', READ, args);
}
await refused(/not found|unknown|read/i, 'memberRead', WRITE, { action: 'note_append', scope_type: 'task', scope_id: task, body: 'No' });
await refused(/budget is above the maximum/, 'member', READ, { action: 'get', task_id: task, budget: 200001 });
console.log('PASS viewers, outsiders, foreign ids and read-only writes are refused');

// A note, its errors, and a person who promotes it.
const note = { action: 'note_append', scope_type: 'task', scope_id: task };
const saved = await ok('viewer', WRITE, { ...note, body: 'The worker needs a restart after a deploy.' });
assert.equal(saved.revision, 1);
assert.match(JSON.stringify(await refused(/revision_conflict/, 'viewer', WRITE, { ...note, body: 'Again' })), /current_revision\D+1/);
assert.match(JSON.stringify(await refused(/secret_detected/, 'viewer', WRITE, { ...note, body: 'password=example123', expected_revision: 1 })), /patterns/);
assert.match((await read('member', 'doc', { doc_id: saved.doc_id })).body, /^> Agent notes — unverified\./);
await refused(/Access denied/, 'member', READ, { action: 'history', doc_id: saved.doc_id });

const browser = await chromium.launch();
try {
    const page = await (await browser.newContext()).newPage();
    await page.goto(board);
    await page.getByLabel('Username').fill('member');
    await page.getByLabel('Password').fill('fixture-member');
    await page.locator('form button[type=submit], form input[type=submit]').first().click();
    await page.waitForURL(url => !url.pathname.startsWith('/login'));
    await page.goto(saved.review_url);
    await page.getByText('The worker needs a restart after a deploy.').first().waitFor();
    await page.locator('select[name=target_id]').first().selectOption(String(rules));
    await page.locator('form[action*="promote"] button[type=submit], form[action*="promote"] input[type=submit]').first().click();
    await page.locator('textarea[name=body]').waitFor();
    await page.locator('form[action*="promote"] button[type=submit], form[action*="promote"] input[type=submit]').first().click();
    await page.getByText('Notes entry promoted.').waitFor();
} finally {
    await browser.close();
}
assert.match((await read('viewer', 'doc', { doc_id: rules })).body, /restart after a deploy/);
console.log('PASS note_append, its structured errors, and a person promotes the note at review_url');
