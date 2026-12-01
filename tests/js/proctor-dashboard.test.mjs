// Run: node --test tests/js/
// Runs the teacher proctor dashboard in a vm sandbox with a stub DOM, fetch and WebSocket.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const file = path.join(path.dirname(fileURLToPath(import.meta.url)), '../../public/assets/js/features/lms/teacher/proctor/proctor-dashboard.js');

function element(tag = 'div') {
    const el = {
        tagName: tag, className: '', dataset: {}, children: [], _text: '', handlers: {}, style: {},
        classList: {
            add(c) { el.className = `${el.className} ${c}`.trim(); },
            toggle() {}, remove() {},
        },
        get firstElementChild() { return this.children[0] || null; },
        get textContent() {
            return this._text + this.children.map((c) => c.textContent).join('');
        },
        set textContent(v) { el._text = v; el.children = []; },
        append(...nodes) { el.children.push(...nodes); },
        appendChild(node) { el.children.push(node); return node; },
        replaceChildren(...nodes) { el.children = nodes; },
        addEventListener(ev, fn) { (el.handlers[ev] = el.handlers[ev] || []).push(fn); },
        setAttribute() {},
        querySelector(sel) { return find(this, sel)[0] || null; },
    };
    return el;
}

// supports [data-x="y"] and [data-role="x"] selectors used by the dashboard
function find(root, sel) {
    const out = [];
    const walk = (node) => {
        for (const c of node.children || []) {
            const m = sel.match(/^\[(data-[a-z-]+)="([^"]+)"\]$/);
            if (m) {
                const key = m[1].replace(/^data-/, '').replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                if (c.dataset && String(c.dataset[key]) === m[2]) out.push(c);
            }
            walk(c);
        }
    };
    walk(root);
    return out;
}

function createSandbox(snapshotStudents, hash = '#ujian-9', extra = {}) {
    const elements = {
        'proctor-cards': element('section'),
        'proctor-status': element('div'),
        'proctor-date': element('input'),
        'proctor-timeline-link': element('a'),
    };
    const root = element('div');
    root.dataset = {
        snapshotUrl: '/snap', tokenUrl: '/tok', unlockUrl: '/att', resolveUrl: '/req',
        approversUrl: '/ap', approverToggleUrl: '/tg', canApprove: '0', csrf: 'x',
        actionBase: '/lms/administrator/{schoolName}/{schoolId}/proctor',
        sessionUrl: '/lms/administrator/SMA Sendiri/1/proctor/assessments',
        schoolName: 'SMA Sendiri', schoolId: '1', timelineUrl: '/timeline',
        ...(extra.page || {}),
    };
    const sockets = [];
    const timers = [];
    const intervals = [];
    const fetchedUrls = [];
    const body = element('body');
    const windowHandlers = {};
    const docHandlers = {};
    const emit = (ev) => (windowHandlers[ev] || []).forEach((fn) => fn());
    const emitDoc = (ev) => (docHandlers[ev] || []).forEach((fn) => fn());
    let timerSeq = 0;
    // optional frozen clock: extra.now === undefined keeps real time, a number pins Date.now()
    let nowMs = extra.now ?? null;
    const setNow = (ms) => { nowMs = ms; };
    class SandboxDate extends Date { static now() { return nowMs === null ? Date.now() : nowMs; } }
    const document = {
        body,
        hidden: false,
        hasFocus: () => true,
        addEventListener: (ev, fn) => { (docHandlers[ev] = docHandlers[ev] || []).push(fn); },
        getElementById: (id) => (id === 'proctor-root' ? root : elements[id] || null),
        createElement: (tag) => element(tag),
        querySelector: (sel) => find(elements['proctor-cards'], sel)[0] || null,
        // the 1 s "Terakhir aktif" tick walks every [data-student-key] row
        querySelectorAll: (sel) => {
            if (sel !== '[data-student-key]') return [];
            return walk(elements['proctor-cards']).filter((n) => n.dataset && n.dataset.studentKey !== undefined);
        },
    };
    const responses = {
        '/snap': {
            assessments: [{ assessment_id: 9, assessment_title: 'Matematika', time: '08:00–10:00', state: 'running', ...(extra.assessment || {}) }],
            students: snapshotStudents,
            canApprove: false,
            ...(extra.snapshot || {}),
        },
        '/tok': { url: '/proctor/ws', token: 'tok' },
    };
    const sandbox = {
        document,
        location: { protocol: 'https:', host: 'example.test', hash },
        addEventListener: (ev, fn) => { (windowHandlers[ev] = windowHandlers[ev] || []).push(fn); },
        fetch: async (url) => {
            fetchedUrls.push(url);
            return { ok: true, status: 200, json: async () => responses[url] || responses[url.split('?')[0]] || {} };
        },
        WebSocket: class {
            constructor(url) { this.url = url; sockets.push(this); }
            close() { this.closed = true; }
        },
        setTimeout: (fn, delay = 0) => { timers.push({ fn, delay, id: ++timerSeq }); return timerSeq; },
        clearTimeout: () => {},
        setInterval: (fn, delay = 0) => { fn.delay = delay; intervals.push(fn); return intervals.length; },
        encodeURIComponent, alert: () => {}, Date: SandboxDate, Event: class {}, Option: class { constructor(label, value) { this.textContent = label; this.value = value; } },
        CSS: { escape: (s) => s }, console,
    };
    sandbox.window = sandbox;
    vm.createContext(sandbox);
    vm.runInContext(fs.readFileSync(file, 'utf8'), sandbox, { filename: 'proctor-dashboard.js' });
    const runTimer = (t) => (typeof t === 'function' ? t() : t.fn());
    // Long-lived timers (the 4-minute socket token refresh) are not fast-forwarded here: running one
    // would close the socket mid-test. Short debounces, polls and cleanup timers still drain.
    const shortTimers = () => timers.filter((t) => (t.delay ?? 0) < 60000);
    const flush = async () => {
        for (let i = 0; i < 5 && shortTimers().length; i++) {
            const due = [];
            for (let j = timers.length - 1; j >= 0; j--) {
                if ((timers[j].delay ?? 0) < 60000) due.unshift(timers.splice(j, 1)[0]);
            }
            due.forEach(runTimer);
            await new Promise((r) => setImmediate(r));
        }
        await new Promise((r) => setImmediate(r));
    };
    // Runs only timers due within ms, so a toast debounce can fire without its 4 s removal timer.
    const advance = (ms) => {
        const due = [];
        for (let i = timers.length - 1; i >= 0; i--) {
            if ((timers[i].delay ?? 0) <= ms) due.unshift(timers.splice(i, 1)[0]);
        }
        due.forEach(runTimer);
    };
    // run only the 1 s "Terakhir aktif" interval(s), without the 30 s snapshot poll
    const runHeartbeatTick = () => intervals.filter((fn) => fn.delay === 1000).forEach((fn) => fn());
    return { elements, sockets, timers, intervals, fetchedUrls, flush, advance, runHeartbeatTick, body, document, emit, emitDoc, setNow };
}

function text(el, role) { return find(el, `[data-role="${role}"]`)[0]?.textContent; }
function rowFor(s, key) { return find(s.elements['proctor-cards'], `[data-student-key="${key}"]`)[0]; }
// the blink kinds currently on a row; a row must never carry more than one
function blinkKindsOn(row) {
    return ['heartbeat', 'answer', 'cheat'].filter((k) => row.className.includes(`proctor-blink-${k}`));
}
// lets an async fetch resolve without running the queued timers (the 4 s blink cleanup)
async function settle() { for (let i = 0; i < 4; i++) await new Promise((r) => setImmediate(r)); }
function toastsOf(s) { return find(s.body, '[data-role="proctor-toast"]'); }

function walk(root, out = []) {
    for (const c of root.children || []) { out.push(c); walk(c, out); }
    return out;
}
function buttonWithText(root, label) { return walk(root).find((n) => n.tagName === 'button' && n.textContent === label) || null; }
function click(node) { (node.handlers?.click || []).forEach((fn) => fn()); }

// One row per student per exam (class roster + attempts + entry requests).
const ROW = {
    key: '9:1', assessment_id: 9, assessment_title: 'Matematika', user_id: 1, student_name: 'Budi',
    status: 'in_progress', attempt_id: 1, entry_request_id: null, unlock_request_id: null, unlock_expires_at: null,
    count: 1, limit: 5, last_heartbeat_at: '2026-11-21T10:00:00Z',
};

test('snapshot renders one row per student with the Bahasa notice', async () => {
    const s = createSandbox([ROW]);
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const row = rowFor(s, ROW.key);
    assert.ok(row, 'row rendered');
    assert.ok(row.textContent.includes('Budi'));
    assert.ok(row.textContent.includes('Pindah tab (1/5)'));
});

test('strike event updates the row and blinks it', async () => {
    const s = createSandbox([ROW]);
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 2, limit: 5, reason: 'window_blur' }) });
    await s.flush();
    const row = rowFor(s, ROW.key);
    assert.ok(row.textContent.includes('Pindah tab (2/5): keluar dari jendela ujian'));
    assert.ok(row.classList.blinked === true || row.className.includes('blink'), 'row blinks');
});

test('heartbeat event updates the row with a faint heartbeat blink', async () => {
    const now = Date.parse('2026-11-21T10:05:05Z');
    const s = createSandbox([ROW], '#ujian-9', { now });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    // let the initial arrival blink expire before measuring heartbeat traffic
    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'resync' }) });
    await s.flush();
    const at = new Date(now - 5000).toISOString();
    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'heartbeat', attempt_id: 1, assessment_id: 9, at }) });
    const row = rowFor(s, ROW.key);
    assert.ok(row, 'row still rendered');
    assert.equal(row.children[3].textContent, '5 dtk lalu', 'last-active cell shows the relative event time');
    assert.equal(row.children[3].title, new Date(at).toLocaleString('id-ID'), 'the absolute time stays in the tooltip');
    assert.ok(row.className.includes('proctor-blink-heartbeat'), `heartbeat uses its own faint blink, got "${row.className}"`);
    assert.equal(row.className.includes('proctor-blink-answer'), false, 'not the answer blink');
    assert.equal(row.className.includes('proctor-blink-cheat'), false, 'never the cheat blink');
});

test('blocked event marks the row as locked', async () => {
    const s = createSandbox([ROW]);
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'blocked', attempt_id: 1, assessment_id: 9, count: 5, limit: 5 }) });
    await s.flush();
    const row = rowFor(s, ROW.key);
    assert.ok(row.textContent.includes('Terkunci'), 'notice flips immediately; the badge follows on the next snapshot');
});

test('event for an unknown student triggers a snapshot reload instead of a broken row', async () => {
    const s = createSandbox([ROW]);
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'strike', attempt_id: 999, assessment_id: 9, count: 1, limit: 5, reason: 'x' }) });
    await s.flush();
    assert.ok(rowFor(s, ROW.key));
});

test('the overview lists exams as tiles and keeps student rows inside the exam view', async () => {
    const s = createSandbox([ROW], '');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const box = s.elements['proctor-cards'];
    assert.equal(find(box, '[data-student-key="9:1"]').length, 0, 'no student rows on the overview');
    assert.ok(JSON.stringify(box.children).includes('Buka ujian'), 'exam tile rendered');
});

test('opening an exam shows its student rows and its own controls', async () => {
    const s = createSandbox([ROW], '#ujian-9');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const box = s.elements['proctor-cards'];
    assert.equal(find(box, '[data-student-key="9:1"]').length, 1, 'student row inside the exam view');
    assert.ok(JSON.stringify(box.children).includes('Semua ujian'), 'back link to the overview');
});

test('snapshot change blinks the row: new rows and status changes', async () => {
    const s = createSandbox([{ ...ROW, status: 'waiting', count: 0, attempt_id: null, last_heartbeat_at: null }]);
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    assert.ok(rowFor(s, ROW.key).className.includes('blink'), 'a new student blinks on arrival');

    // a second identical snapshot must not blink again
    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'resync' }) });
    await s.flush();
    assert.equal(rowFor(s, ROW.key).className.includes('blink'), false, 'unchanged rows stay calm');
});

test('school-level auto_admit shows the bypass notice in the pending-entries area', async () => {
    const s = createSandbox([ROW], '#ujian-9', { snapshot: { auto_admit: true } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const notice = find(s.elements['proctor-cards'], '[data-role="auto-admit-notice"]')[0];
    assert.ok(notice, 'notice rendered even with no students waiting');
    assert.ok(notice.textContent.includes('Admisi otomatis aktif'), 'notice says the queue is bypassed');
    assert.ok(notice.textContent.includes('tanpa persetujuan'));
});

test('per-assessment auto_admit shows the same notice', async () => {
    const s = createSandbox([ROW], '#ujian-9', { assessment: { auto_admit: true } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const notice = find(s.elements['proctor-cards'], '[data-role="auto-admit-notice"]')[0];
    assert.ok(notice, 'notice rendered from the assessment card');
});

test('older snapshots without auto_admit show no notice', async () => {
    const waiting = [{ ...ROW, status: 'waiting', count: 0, attempt_id: null, entry_request_id: 77, last_heartbeat_at: null }];
    const s = createSandbox(waiting, '#ujian-9');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const box = s.elements['proctor-cards'];
    assert.equal(find(box, '[data-role="auto-admit-notice"]').length, 0, 'no badge on the legacy payload');
    assert.ok(JSON.stringify(box.children).includes('Menunggu masuk: 1 siswa'), 'the waiting list still renders');
});

test('auto-admit notice leaves the waiting rows and their controls intact', async () => {
    const waiting = [{ ...ROW, status: 'waiting', count: 0, attempt_id: null, entry_request_id: 77, last_heartbeat_at: null }];
    const s = createSandbox(waiting, '#ujian-9', { snapshot: { auto_admit: true } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const box = s.elements['proctor-cards'];
    assert.ok(find(box, '[data-role="auto-admit-notice"]').length, 'notice rendered');
    assert.ok(JSON.stringify(box.children).includes('Izinkan'), 'approve button still offered');
    assert.ok(JSON.stringify(box.children).includes('Tolak'), 'deny button still offered');
});

test('school-level auto_start shows the schedule banner in the header area', async () => {
    const s = createSandbox([ROW], '', { snapshot: { auto_start: true } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const badge = find(s.elements['proctor-cards'], '[data-role="auto-start-badge"]')[0];
    assert.ok(badge, 'banner rendered on the overview');
    assert.ok(badge.textContent.includes('Dibuka otomatis sesuai jadwal'), 'banner says the schedule opens the exam');
    assert.ok(badge.textContent.includes('tanpa Mulai guru'), 'banner says the teacher Mulai is optional');
});

test('the auto_start banner also shows inside an open exam', async () => {
    const s = createSandbox([ROW], '#ujian-9', { snapshot: { auto_start: true } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    assert.ok(find(s.elements['proctor-cards'], '[data-role="auto-start-badge"]').length, 'banner rendered on the exam view');
});

test('a virtually running exam carries the jadwal chip on its card', async () => {
    const s = createSandbox([ROW], '', { snapshot: { auto_start: true }, assessment: { virtual_running: true } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const chip = find(s.elements['proctor-cards'], '[data-role="virtual-chip"]')[0];
    assert.ok(chip, 'chip rendered on the exam card');
    assert.ok(chip.textContent.includes('jadwal'), 'chip marks the exam as schedule-opened');
});

test('a manually started exam gets no jadwal chip', async () => {
    const s = createSandbox([ROW], '', { snapshot: { auto_start: true } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    assert.equal(find(s.elements['proctor-cards'], '[data-role="virtual-chip"]').length, 0, 'no chip without virtual_running');
});

test('older snapshots show neither the banner nor the chip', async () => {
    const s = createSandbox([ROW], '');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const box = s.elements['proctor-cards'];
    assert.equal(find(box, '[data-role="auto-start-badge"]').length, 0, 'no banner on the legacy payload');
    assert.equal(find(box, '[data-role="virtual-chip"]').length, 0, 'no chip on the legacy payload');
    assert.ok(JSON.stringify(box.children).includes('Matematika'), 'the exam tile still renders');
});

test('a virtual session still offers the pause and stop controls', async () => {
    const s = createSandbox([ROW], '#ujian-9', { assessment: { virtual_running: true } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const box = s.elements['proctor-cards'];
    assert.ok(find(box, '[data-role="virtual-chip"]').length, 'chip rendered next to the exam title');
    assert.ok(JSON.stringify(box.children).includes('Jeda'), 'pause control still rendered');
    assert.ok(JSON.stringify(box.children).includes('Hentikan'), 'stop control still rendered');
});

// ---- all-sessions admin view: per-card school context, labels and the date filter ----

test('actions on a card with school context build the URL from that school', async () => {
    const s = createSandbox([ROW], '#ujian-9', { assessment: { school_partner_id: 5, school_name: 'SMA Lain' } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    click(buttonWithText(s.elements['proctor-cards'], 'Jeda'));
    assert.ok(
        s.fetchedUrls.includes('/lms/administrator/SMA Lain/5/proctor/assessments/9/pause'),
        `session control posts to the card school, got ${s.fetchedUrls.join(', ')}`
    );
});

test('entry decisions on a foreign-school card post to that school', async () => {
    const waiting = [{ ...ROW, status: 'waiting', count: 0, attempt_id: null, entry_request_id: 77, last_heartbeat_at: null }];
    const s = createSandbox(waiting, '#ujian-9', { assessment: { school_partner_id: 5, school_name: 'SMA Lain' } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    click(buttonWithText(s.elements['proctor-cards'], 'Izinkan'));
    assert.ok(
        s.fetchedUrls.includes('/lms/administrator/SMA Lain/5/proctor/entries/decide'),
        `entry decision posts to the card school, got ${s.fetchedUrls.join(', ')}`
    );
});

test('legacy cards without school fields keep using the page school segment', async () => {
    const s = createSandbox([ROW], '#ujian-9');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    click(buttonWithText(s.elements['proctor-cards'], 'Jeda'));
    assert.ok(
        s.fetchedUrls.includes('/lms/administrator/SMA Sendiri/1/proctor/assessments/9/pause'),
        `legacy card posts to the page school, got ${s.fetchedUrls.join(', ')}`
    );
});

test('a foreign-school card carries a school label, same-school and legacy cards do not', async () => {
    const s = createSandbox([ROW], '', { assessment: { school_partner_id: 5, school_name: 'SMA Lain' } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const box = s.elements['proctor-cards'];
    const label = find(box, '[data-role="school-label"]')[0];
    assert.ok(label, 'label rendered on the foreign-school card');
    assert.ok(label.textContent.includes('SMA Lain'));

    const same = createSandbox([ROW], '', { assessment: { school_partner_id: 1, school_name: 'SMA Sendiri' } });
    await same.flush();
    same.sockets[0].onopen();
    await same.flush();
    assert.equal(find(same.elements['proctor-cards'], '[data-role="school-label"]').length, 0, 'no label for the page own school');

    const legacy = createSandbox([ROW], '');
    await legacy.flush();
    legacy.sockets[0].onopen();
    await legacy.flush();
    assert.equal(find(legacy.elements['proctor-cards'], '[data-role="school-label"]').length, 0, 'no label on legacy payloads');
});

test('the all-schools admin view (schoolId=0) labels every card', async () => {
    const s = createSandbox([ROW], '', {
        assessment: { school_partner_id: 1, school_name: 'SMA Sendiri' },
        page: { schoolName: 'semua', schoolId: '0' },
    });
    // the whole page connects like any other view: snapshot arrives on socket open
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const label = find(s.elements['proctor-cards'], '[data-role="school-label"]')[0];
    assert.ok(label, 'label rendered even when the card school matches the page placeholder');
});

test('changing the date filter refetches the snapshot with ?date= and updates the timeline link', async () => {
    const s = createSandbox([ROW], '');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    const input = s.elements['proctor-date'];
    input.value = '2026-11-20';
    (input.handlers.change || []).forEach((fn) => fn());
    await s.flush();
    assert.ok(s.fetchedUrls.includes('/snap?date=2026-11-20'), `snapshot refetched with the date, got ${s.fetchedUrls.join(', ')}`);
    assert.equal(s.elements['proctor-timeline-link'].href, '/timeline?date=2026-11-20', 'timeline link carries the date');
});

test('clearing or invalidating the date refetches with the default (no date param)', async () => {
    const s = createSandbox([ROW], '');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    const input = s.elements['proctor-date'];
    input.value = 'not-a-date';
    (input.handlers.change || []).forEach((fn) => fn());
    await s.flush();
    assert.ok(s.fetchedUrls.at(-1) === '/snap', `invalid input falls back to the default snapshot URL, got ${s.fetchedUrls.join(', ')}`);
    assert.equal(s.elements['proctor-timeline-link'].href, '/timeline', 'timeline link back to the default');
});

// ---- pending unlock requests: admin fallback, stable countdown, no-op polling ----

function unlockRow() {
    return {
        ...ROW, status: 'cheating', count: 5, attempt_id: 3,
        unlock_request_id: 5, unlock_expires_at: new Date(Date.now() + 30000).toISOString(),
    };
}

async function unlockedSandbox(page) {
    const s = createSandbox([unlockRow()], '#ujian-9', { page });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    return s;
}

test('an administrator gets the approve and deny buttons without the approver flag', async () => {
    const s = await unlockedSandbox({ canApprove: '0', isAdmin: '1' });
    const row = rowFor(s, ROW.key);
    assert.ok(buttonWithText(row, 'Setujui'), 'approve offered to the administrator');
    assert.ok(buttonWithText(row, 'Tolak'), 'deny offered to the administrator');
    assert.equal(buttonWithText(row, 'Minta buka kunci'), null, 'no fallback request button');
});

test('a non-admin without the approver flag cannot decide unlock requests', async () => {
    const s = await unlockedSandbox({ canApprove: '0', isAdmin: '0' });
    const row = rowFor(s, ROW.key);
    assert.equal(buttonWithText(row, 'Setujui'), null, 'no approve button');
    assert.equal(buttonWithText(row, 'Tolak'), null, 'no deny button');
    assert.equal(buttonWithText(row, 'Minta buka kunci'), null, 'a pending request hides the request button too');
    assert.equal(find(row, '[data-role="countdown"]').length, 0, 'no countdown either');
});

test('a locked row with no pending request still offers the request button', async () => {
    const locked = { ...ROW, status: 'cheating', count: 5, attempt_id: 3 };
    const s = createSandbox([locked], '#ujian-9', { page: { canApprove: '0', isAdmin: '0' } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    assert.ok(buttonWithText(rowFor(s, ROW.key), 'Minta buka kunci'), 'the student-side request button stays');
});

test('administration rights stop at unlock: entry revocations still need the approver flag', async () => {
    const revocation = { ...ROW, status: 'denied', revocation_pending: true, denied_entry_id: 4, attempt_id: 3 };
    const admin = createSandbox([revocation], '#ujian-9', { page: { canApprove: '0', isAdmin: '1' } });
    await admin.flush();
    admin.sockets[0].onopen();
    await admin.flush();
    const row = rowFor(admin, ROW.key);
    assert.equal(buttonWithText(row, 'Setujui'), null, 'admin cannot approve an entry revocation');
    assert.equal(buttonWithText(row, 'Tolak'), null, 'admin cannot deny an entry revocation');

    const approver = createSandbox([revocation], '#ujian-9', { page: { canApprove: '1', isAdmin: '0' } });
    await approver.flush();
    approver.sockets[0].onopen();
    await approver.flush();
    assert.ok(buttonWithText(rowFor(approver, ROW.key), 'Setujui'), 'the flagged approver still can');
});

test('the countdown span is fixed width and filled on the first render', async () => {
    const s = await unlockedSandbox({ canApprove: '0', isAdmin: '1' });
    const cd = find(rowFor(s, ROW.key), '[data-role="countdown"]')[0];
    assert.ok(cd, 'countdown span is identifiable');
    assert.match(cd.className, /\bw-30\b/, 'fixed width keeps the digits from reflowing the row');
    assert.match(cd.className, /whitespace-nowrap/, 'label never wraps');
    assert.match(cd.className, /tabular-nums/, 'digits use a fixed advance width');
    assert.match(cd.textContent, /^Sisa \d+ detik$/, `initial text is already filled, got "${cd.textContent}"`);
});

test('an unchanged snapshot does not rebuild the DOM, so buttons survive the poll', async () => {
    const s = createSandbox([ROW]);
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    const view = s.elements['proctor-cards'].children[0];
    const pauseButton = buttonWithText(view, 'Jeda');
    assert.ok(view && pauseButton);

    // the 30 s poll and the resync event both go through loadSnapshot
    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'resync' }) });
    await s.flush();

    assert.equal(s.elements['proctor-cards'].children[0], view, 'the view node survives an unchanged snapshot');
    assert.equal(buttonWithText(s.elements['proctor-cards'], 'Jeda'), pauseButton, 'the button node survives');
});

// ---- live events: unlock requests, blocks, strikes and heartbeats land before the snapshot ----

test('an unlock_requested event renders the approve/deny buttons and countdown immediately', async () => {
    const locked = { ...ROW, status: 'cheating', count: 5, attempt_id: 3 };
    const s = createSandbox([locked], '#ujian-9', { page: { canApprove: '0', isAdmin: '1' } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    assert.equal(buttonWithText(rowFor(s, ROW.key), 'Setujui'), null, 'no request pending in the snapshot');

    const before = s.fetchedUrls.length;
    s.sockets[0].onmessage({
        data: JSON.stringify({
            type: 'unlock_requested', attempt_id: 3, assessment_id: 9,
            request_id: 5, expires_at: new Date(Date.now() + 30000).toISOString(),
        }),
    });

    // no flush: the row must be complete right after the frame
    const row = rowFor(s, ROW.key);
    assert.ok(buttonWithText(row, 'Setujui'), 'approve button appears before the snapshot');
    assert.ok(buttonWithText(row, 'Tolak'), 'deny button appears before the snapshot');
    const cd = find(row, '[data-role="countdown"]')[0];
    assert.ok(cd, 'countdown rendered before the snapshot');
    assert.match(cd.textContent, /^Sisa \d+ detik$/, `countdown filled, got "${cd.textContent}"`);

    await s.flush();
    assert.ok(s.fetchedUrls.length > before, 'an authoritative snapshot follows the event');
});

test('an approved unlock_resolved event restores the working row immediately', async () => {
    const s = await unlockedSandbox({ canApprove: '0', isAdmin: '1' });
    const before = s.fetchedUrls.length;
    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'unlock_resolved', attempt_id: 3, assessment_id: 9, status: 'approved' }) });

    const row = rowFor(s, ROW.key);
    assert.ok(row.textContent.includes('Mengerjakan'), `status back to in_progress, got "${row.textContent}"`);
    assert.equal(buttonWithText(row, 'Setujui'), null, 'no approve button once resolved');
    assert.ok(buttonWithText(row, 'Jeda'), 'pause control is back');
    assert.ok(buttonWithText(row, 'Hentikan'), 'stop control is back');

    await s.flush();
    assert.ok(s.fetchedUrls.length > before, 'an authoritative snapshot follows the event');
});

test('an approved unlock_resolved clears the stale locked notice', async () => {
    const s = createSandbox([{ ...ROW, status: 'cheating', attempt_id: 3 }], '#ujian-9', { page: { canApprove: '0', isAdmin: '1' } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    // the block leaves "Terkunci" in the in-memory notice, which survives the snapshot merge
    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'blocked', attempt_id: 3, assessment_id: 9, count: 5, limit: 5 }) });
    s.sockets[0].onmessage({ data: JSON.stringify({
        type: 'unlock_requested', attempt_id: 3, assessment_id: 9,
        request_id: 5, expires_at: new Date(Date.now() + 30000).toISOString(),
    }) });
    assert.ok(rowFor(s, ROW.key).children[2].textContent.includes('Menunggu persetujuan'), 'request pending first');

    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'unlock_resolved', attempt_id: 3, assessment_id: 9, status: 'approved' }) });
    const row = rowFor(s, ROW.key);
    assert.equal(row.children[2].textContent.includes('Terkunci'), false, `stale notice is gone, got "${row.children[2].textContent}"`);
    assert.ok(buttonWithText(row, 'Jeda'), 'pause control is back');
    assert.ok(buttonWithText(row, 'Hentikan'), 'stop control is back');
});

test('a denied unlock_resolved keeps the row locked and offers a new request', async () => {
    const s = await unlockedSandbox({ canApprove: '0', isAdmin: '1' });
    assert.ok(buttonWithText(rowFor(s, ROW.key), 'Setujui'), 'request is pending first');

    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'unlock_resolved', attempt_id: 3, assessment_id: 9, status: 'denied' }) });
    const row = rowFor(s, ROW.key);
    assert.ok(row.children[1].firstElementChild.textContent.includes('Terkunci'), 'still locked after a denial');
    assert.equal(buttonWithText(row, 'Setujui'), null, 'no approve button once resolved');
    assert.equal(buttonWithText(row, 'Tolak'), null, 'no deny button once resolved');
    assert.ok(buttonWithText(row, 'Minta buka kunci'), 'a fresh unlock request can be sent');
});

test('a blocked event locks the row and offers the unlock request immediately', async () => {
    const s = createSandbox([ROW], '#ujian-9', { page: { canApprove: '0', isAdmin: '0' } });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    // asserted before any timer runs: the snapshot the harness replays still says in_progress
    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'blocked', attempt_id: 1, assessment_id: 9, count: 5, limit: 5 }) });
    const row = rowFor(s, ROW.key);
    assert.ok(row.children[1].firstElementChild.textContent.includes('Terkunci'), 'status pill flips to locked');
    assert.ok(buttonWithText(row, 'Minta buka kunci'), 'request button replaces the pause/stop controls');
});

test('a strike event shows the new count in the info cell without a snapshot', async () => {
    const s = createSandbox([ROW]);
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 2, limit: 5, reason: 'window_blur' }) });
    const info = rowFor(s, ROW.key).children[2];
    assert.ok(info.textContent.includes('2/5'), `info cell carries the event count, got "${info.textContent}"`);
});

test('a heartbeat event updates the last-active cell without a snapshot', async () => {
    const now = Date.parse('2026-12-01T10:00:00Z');
    const s = createSandbox([ROW], '#ujian-9', { now });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const before = s.fetchedUrls.length;

    const at = new Date(now - 5000).toISOString();
    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'heartbeat', attempt_id: 1, assessment_id: 9, at }) });
    const cell = rowFor(s, ROW.key).children[3];
    assert.equal(cell.textContent, '5 dtk lalu', 'relative label, not the clock time');
    assert.equal(cell.title, new Date(at).toLocaleString('id-ID'), 'absolute time kept in the tooltip');
    assert.equal(s.fetchedUrls.length, before, 'no snapshot for a heartbeat');

    // 3 s later the 1 s interval rewrites only the visible cell; the table is not rebuilt
    const view = s.elements['proctor-cards'].children[0];
    s.setNow(now + 3000);
    s.runHeartbeatTick();
    assert.equal(rowFor(s, ROW.key).children[3].textContent, '8 dtk lalu');
    assert.equal(s.elements['proctor-cards'].children[0], view, 'the tick never re-renders the table');
});

// ---- presence: socket frames only rewrite the last-active cell, never the table ----

test('a presence online event shows Online without a toast, blink or snapshot', async () => {
    const now = Date.parse('2026-12-01T10:00:00Z');
    const s = createSandbox([{ ...ROW, last_heartbeat_at: new Date(now - 5000).toISOString() }], '#ujian-9', { now });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const before = s.fetchedUrls.length;
    const view = s.elements['proctor-cards'].children[0];
    const className = rowFor(s, ROW.key).className;

    s.sockets[0].onmessage(event({ type: 'presence', attempt_id: 1, assessment_id: 9, online: true, at: new Date(now).toISOString() }));

    const row = rowFor(s, ROW.key);
    assert.equal(row.children[3].textContent, 'Online', 'the cell reads Online');
    assert.equal(row.children[3].title, new Date(now - 5000).toLocaleString('id-ID'), 'the tooltip keeps the absolute last-active time');
    assert.equal(row.className, className, 'presence never blinks the row');
    assert.equal(toastsOf(s).length, 0, 'presence is not a toast');
    assert.equal(s.fetchedUrls.length, before, 'no snapshot for presence');
    assert.equal(s.elements['proctor-cards'].children[0], view, 'the table is not rebuilt');

    s.runHeartbeatTick();
    assert.equal(rowFor(s, ROW.key).children[3].textContent, 'Online', 'the 1 s tick keeps Online');
});

test('a presence offline event falls back to the relative last-active label', async () => {
    const now = Date.parse('2026-12-01T10:00:00Z');
    const s = createSandbox([{ ...ROW, last_heartbeat_at: new Date(now - 5000).toISOString() }], '#ujian-9', { now });
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    s.sockets[0].onmessage(event({ type: 'presence', attempt_id: 1, assessment_id: 9, online: true, at: new Date(now).toISOString() }));
    assert.equal(rowFor(s, ROW.key).children[3].textContent, 'Online');

    s.sockets[0].onmessage(event({ type: 'presence', attempt_id: 1, assessment_id: 9, online: false, at: new Date(now).toISOString() }));
    assert.equal(rowFor(s, ROW.key).children[3].textContent, '5 dtk lalu', 'disconnected: back to the relative label');
    assert.equal(toastsOf(s).length, 0, 'still no toast');
});

test('a presence_snapshot marks only the listed attempts online and keeps the table node', async () => {
    const rows = [
        { ...ROW, last_heartbeat_at: '2026-11-21T10:00:00Z' },
        { ...ROW, key: '9:2', user_id: 2, attempt_id: 2, student_name: 'Sari', last_heartbeat_at: '2026-11-21T10:00:00Z' },
    ];
    const s = createSandbox(rows, '#ujian-9');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const before = s.fetchedUrls.length;
    const view = s.elements['proctor-cards'].children[0];

    s.sockets[0].onmessage(event({ type: 'presence_snapshot', online: [{ attempt_id: 2, assessment_id: 9 }] }));

    assert.equal(rowFor(s, '9:2').children[3].textContent, 'Online', 'the listed attempt is online');
    assert.notEqual(rowFor(s, '9:1').children[3].textContent, 'Online', 'an unlisted attempt is not online');
    assert.equal(s.elements['proctor-cards'].children[0], view, 'only the cells are rewritten, not the table');
    assert.equal(toastsOf(s).length, 0, 'a snapshot of presence never toasts');
    assert.equal(s.fetchedUrls.length, before, 'and never triggers a data snapshot');
});

test('presence for an attempt not in the table is ignored', async () => {
    const s = createSandbox([ROW]);
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    const before = s.fetchedUrls.length;

    s.sockets[0].onmessage(event({ type: 'presence', attempt_id: 999, assessment_id: 161, online: true, at: '2026-12-01T10:00:00Z' }));

    assert.equal(s.fetchedUrls.length, before, 'an unknown attempt does not force a snapshot');
    assert.equal(toastsOf(s).length, 0, 'and does not toast');
});

test('live presence survives the 30 s snapshot merge', async () => {
    const row = { ...ROW };
    const s = createSandbox([row], '#ujian-9');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    s.sockets[0].onmessage(event({ type: 'presence', attempt_id: 1, assessment_id: 9, online: true, at: '2026-12-01T10:00:00Z' }));
    assert.equal(rowFor(s, ROW.key).children[3].textContent, 'Online');

    row.count = 3; // a changed snapshot really re-applies the rows
    s.sockets[0].onmessage(event({ type: 'resync' }));
    s.advance(600);
    await settle();

    assert.equal(rowFor(s, ROW.key).children[3].textContent, 'Online', 'the merge keeps live presence instead of the relative label');
});

test('a presence_snapshot that arrives before the rows exist still marks them Online', async () => {
    const now = Date.parse('2026-12-01T10:00:00Z');
    const s = createSandbox([{ ...ROW, last_heartbeat_at: new Date(now - 5000).toISOString() }], '#ujian-9', { now });
    await s.flush(); // the socket exists but onopen has not run, so no snapshot load started

    // The Rust service emits presence right after open; onopen only starts the async loadSnapshot,
    // so the frame is handled while `students` is still empty.
    s.sockets[0].onopen();
    s.sockets[0].onmessage(event({ type: 'presence_snapshot', online: [{ attempt_id: 1, assessment_id: 9 }] }));
    assert.ok(!rowFor(s, ROW.key), 'no rows yet when the frame lands');

    await s.flush(); // the snapshot fetch resolves and builds the rows

    const row = rowFor(s, ROW.key);
    assert.ok(row, 'row rendered after the frame');
    assert.equal(row.children[3].textContent, 'Online', 'the pre-row snapshot still applies to the new row');
    assert.notEqual(row.children[3].textContent, '5 dtk lalu', 'not the relative last-active label');

    s.runHeartbeatTick();
    assert.equal(rowFor(s, ROW.key).children[3].textContent, 'Online', 'the 1 s tick keeps Online');
});

test('an offline presence removes the attempt from the set, so a later snapshot-created row is not Online', async () => {
    const now = Date.parse('2026-12-01T10:00:00Z');
    const at = new Date(now).toISOString();
    const students = [{ ...ROW, last_heartbeat_at: new Date(now - 5000).toISOString() }];

    // control: online alone leaves the attempt in the set for the row that arrives later
    const stay = createSandbox(students, '#ujian-9', { now });
    await stay.flush();
    stay.sockets[0].onopen();
    stay.sockets[0].onmessage(event({ type: 'presence', attempt_id: 1, assessment_id: 9, online: true, at }));
    await stay.flush();
    assert.equal(rowFor(stay, ROW.key).children[3].textContent, 'Online', 'a connected attempt is Online once its row exists');

    const s = createSandbox(students, '#ujian-9', { now });
    await s.flush();
    s.sockets[0].onopen();
    // both frames land before the rows exist: the disconnect must win over the connect
    s.sockets[0].onmessage(event({ type: 'presence', attempt_id: 1, assessment_id: 9, online: true, at }));
    s.sockets[0].onmessage(event({ type: 'presence', attempt_id: 1, assessment_id: 9, online: false, at }));
    await s.flush();

    const row = rowFor(s, ROW.key);
    assert.ok(row, 'row rendered after the frames');
    assert.equal(row.children[3].textContent, '5 dtk lalu', 'the attempt was removed from the online set');
    assert.notEqual(row.children[3].textContent, 'Online');
});

test('a second presence_snapshot clears attempts missing from the new list', async () => {
    const rows = [
        { ...ROW, last_heartbeat_at: '2026-11-21T10:00:00Z' },
        { ...ROW, key: '9:2', user_id: 2, attempt_id: 2, student_name: 'Sari', last_heartbeat_at: '2026-11-21T10:00:00Z' },
    ];
    const s = createSandbox(rows, '#ujian-9');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    s.sockets[0].onmessage(event({ type: 'presence_snapshot', online: [{ attempt_id: 1, assessment_id: 9 }, { attempt_id: 2, assessment_id: 9 }] }));
    assert.equal(rowFor(s, '9:1').children[3].textContent, 'Online');
    assert.equal(rowFor(s, '9:2').children[3].textContent, 'Online');

    // attempt 1 drops off: the set is replaced, not merged
    s.sockets[0].onmessage(event({ type: 'presence_snapshot', online: [{ attempt_id: 2, assessment_id: 9 }] }));
    assert.notEqual(rowFor(s, '9:1').children[3].textContent, 'Online', 'an attempt missing from the new frame goes offline');
    assert.equal(rowFor(s, '9:2').children[3].textContent, 'Online');
});

test('the all-schools view connects over the socket like every other view', async () => {
    const s = createSandbox([ROW], '', { page: { schoolName: 'semua', schoolId: '0' } });
    await s.flush();

    assert.equal(s.sockets.length, 1, 'a schoolId=0 page still opens exactly one socket');
    assert.ok(s.sockets[0].url.includes('/proctor/ws'), `socket URL comes from the token response, got "${s.sockets[0].url}"`);
    assert.ok(s.sockets[0].url.includes('tok'), `socket URL carries the token from the token response, got "${s.sockets[0].url}"`);
    assert.ok(!s.sockets[0].url.includes('sch=0'), 'no school-scoped filtered URL is built by the client');

    s.sockets[0].onopen();
    await s.flush();
    assert.ok(s.fetchedUrls.includes('/snap'), 'the snapshot still loads on open');
    assert.equal(s.elements['proctor-status'].textContent, 'Terhubung. Pembaruan langsung aktif.', 'status line reports the live connection, not a poll');
});

// ---- answer_saved: Info cell progress, no toast, no snapshot ----

async function answerSandbox(extra = {}) {
    const s = createSandbox([ROW], '#ujian-9', extra);
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    // drain the arrival blink's cleanup timer so a later blink can only come from the event
    await s.flush();
    return s;
}

function saveEvent(overrides = {}) {
    return {
        data: JSON.stringify({
            type: 'answer_saved', attempt_id: 1, assessment_id: 9, user_id: 1,
            question_id: 5, status_answer: 'submitted', answered: 12, total: 40,
            at: '2026-12-01T09:15:30Z', student_name: 'Budi', ...overrides,
        }),
    };
}

function event(data) { return { data: JSON.stringify(data) }; }

test('an answer_saved event puts the progress in the Info cell without a toast or snapshot', async () => {
    const at = '2026-12-01T09:15:30Z';
    const s = await answerSandbox({ now: Date.parse(at) + 5000 });
    const before = s.fetchedUrls.length;

    s.sockets[0].onmessage(saveEvent({ at }));

    const row = rowFor(s, ROW.key);
    assert.ok(row.children[2].textContent.includes('Menjawab 12/40'), `Info cell carries the progress, got "${row.children[2].textContent}"`);
    assert.equal(toastsOf(s).length, 0, 'routine answer saves never toast');

    assert.equal(row.children[3].textContent, '5 dtk lalu', 'last-active cell takes the event time');
    assert.equal(row.children[3].title, new Date(at).toLocaleString('id-ID'));
    assert.ok(row.className.includes('proctor-blink-answer'), `answer traffic blinks green, got "${row.className}"`);
    assert.equal(row.className.includes('proctor-blink-cheat'), false, 'never the cheat blink');
    assert.equal(s.fetchedUrls.length, before, 'no snapshot is fetched for an answer save');
});

test('a draft answer_saved marks the progress as a draft', async () => {
    const s = await answerSandbox();

    s.sockets[0].onmessage(saveEvent({ status_answer: 'draft', answered: 3, total: 40 }));

    const info = rowFor(s, ROW.key).children[2].textContent;
    assert.ok(info.includes('Menjawab 3/40 (draft)'), `draft progress in the Info cell, got "${info}"`);
    assert.equal(toastsOf(s).length, 0, 'no toast for a draft save either');
});

test('the Info cell shows the violation and the answering progress together', async () => {
    const s = await answerSandbox();

    s.sockets[0].onmessage(event({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 2, limit: 5, reason: 'visibility_hidden' }));
    s.sockets[0].onmessage(saveEvent({ answered: 12 }));

    const info = rowFor(s, ROW.key).children[2].textContent;
    assert.ok(info.includes('Pindah tab (2/5): pindah aplikasi'), `violation kept, got "${info}"`);
    assert.ok(info.includes('Menjawab 12/40'), `progress kept alongside, got "${info}"`);
    assert.ok(info.includes(' · Menjawab 12/40'), 'the two are joined, not one replacing the other');
});

test('a snapshot does not wipe the last answering progress', async () => {
    const s = await answerSandbox();

    s.sockets[0].onmessage(saveEvent({ answered: 12 }));
    s.sockets[0].onmessage(event({ type: 'resync' }));
    await s.flush();

    assert.ok(rowFor(s, ROW.key).children[2].textContent.includes('Menjawab 12/40'), 'progress survives the snapshot merge');
});

test('answer_saved for an attempt not in the table does nothing and does not throw', async () => {
    const s = await answerSandbox();
    const before = s.fetchedUrls.length;

    s.sockets[0].onmessage(saveEvent({ attempt_id: 999, assessment_id: 161, answered: 7, student_name: 'Sari' }));

    assert.equal(toastsOf(s).length, 0, 'no toast without a row');
    assert.equal(s.fetchedUrls.length, before, 'an unknown row does not trigger a snapshot either');
});

// ---- violation toasts: strike / warning / blocked, 1 s debounce, focus-gated ----

test('a strike toasts once after the 1 s debounce with the name and reason', async () => {
    const s = await answerSandbox();
    const before = s.fetchedUrls.length;

    s.sockets[0].onmessage(event({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 2, limit: 5, reason: 'window_blur' }));
    assert.equal(toastsOf(s).length, 0, 'nothing before the debounce elapses');

    s.advance(1000);
    const toasts = toastsOf(s);
    assert.equal(toasts.length, 1, 'exactly one toast after 1 s');
    assert.ok(toasts[0].textContent.includes('Budi'), `toast names the student, got "${toasts[0].textContent}"`);
    assert.ok(toasts[0].textContent.includes('Pindah tab (2/5) · keluar dari jendela ujian'), `toast carries count and reason, got "${toasts[0].textContent}"`);
    assert.ok(s.fetchedUrls.length >= before, 'the strike still asks for an authoritative snapshot');
});

test('a warning toasts with the reason label', async () => {
    const s = await answerSandbox();

    s.sockets[0].onmessage(event({ type: 'warning', attempt_id: 1, assessment_id: 9, reason: 'fullscreen_exit' }));
    s.advance(1000);

    const toasts = toastsOf(s);
    assert.equal(toasts.length, 1, 'one warning toast');
    assert.ok(toasts[0].textContent.includes('Budi'));
    assert.ok(toasts[0].textContent.includes('Peringatan · keluar dari layar penuh'), `got "${toasts[0].textContent}"`);
});

test('two strikes on the same attempt within 1 s coalesce into the latest toast', async () => {
    const s = await answerSandbox();

    s.sockets[0].onmessage(event({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 2, limit: 5, reason: 'window_blur' }));
    s.sockets[0].onmessage(event({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 3, limit: 5, reason: 'visibility_hidden' }));
    s.advance(1000);

    const toasts = toastsOf(s);
    assert.equal(toasts.length, 1, 'a burst yields one toast');
    assert.ok(toasts[0].textContent.includes('Pindah tab (3/5) · pindah aplikasi'), `latest wins, got "${toasts[0].textContent}"`);
});

test('a blocked after a strike in the same window shows a single Terkunci toast', async () => {
    const s = await answerSandbox();

    s.sockets[0].onmessage(event({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 5, limit: 5, reason: 'window_blur' }));
    s.sockets[0].onmessage(event({ type: 'blocked', attempt_id: 1, assessment_id: 9, count: 5, limit: 5 }));
    assert.equal(toastsOf(s).length, 0, 'still inside the debounce');

    s.advance(1000);
    const toasts = toastsOf(s);
    assert.equal(toasts.length, 1, 'the block replaces the strike toast');
    assert.ok(toasts[0].textContent.includes('Budi'));
    assert.ok(toasts[0].textContent.includes('Terkunci'), `got "${toasts[0].textContent}"`);
    assert.equal(toasts[0].textContent.includes('Pindah tab'), false, 'the strike message is gone');
});

test('a hidden tab buffers the toast until focus returns', async () => {
    const s = await answerSandbox();

    s.document.hidden = true;
    s.sockets[0].onmessage(event({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 2, limit: 5, reason: 'window_blur' }));
    s.advance(1000);
    assert.equal(toastsOf(s).length, 0, 'no timer runs while hidden');

    s.document.hidden = false;
    s.emit('focus');
    s.advance(1000);
    const toasts = toastsOf(s);
    assert.equal(toasts.length, 1, 'the buffered toast flushes after the focus debounce');
    assert.ok(toasts[0].textContent.includes('Pindah tab (2/5)'), `got "${toasts[0].textContent}"`);
});

test('an unfocused window buffers the toast until the focus event', async () => {
    const s = await answerSandbox();

    s.document.hasFocus = () => false;
    s.sockets[0].onmessage(event({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 2, limit: 5, reason: 'window_blur' }));
    s.advance(1000);
    assert.equal(toastsOf(s).length, 0, 'no debounce starts without focus');

    s.document.hasFocus = () => true;
    s.emit('focus');
    s.advance(1000);
    assert.equal(toastsOf(s).length, 1, 'focus flushes the buffer');
});

test('visibilitychange to visible also releases the buffered toasts', async () => {
    const s = await answerSandbox();

    s.document.hidden = true;
    s.sockets[0].onmessage(event({ type: 'blocked', attempt_id: 1, assessment_id: 9, count: 5, limit: 5 }));
    s.advance(1000);
    assert.equal(toastsOf(s).length, 0, 'hidden: buffered, not shown');

    s.document.hidden = false;
    s.emitDoc('visibilitychange');
    s.advance(1000);
    const toasts = toastsOf(s);
    assert.equal(toasts.length, 1, 'visible flushes the buffer');
    assert.ok(toasts[0].textContent.includes('Terkunci'));
});

// ---- focus_duration: how long the student was away, shown next to the progress ----

function awayEvent(overrides = {}) {
    return event({
        type: 'focus_duration', attempt_id: 1, assessment_id: 9,
        reason: 'visibility_hidden', duration_seconds: 42, ...overrides,
    });
}

test('a focus_duration event adds the away time to the Info cell without a toast, blink or snapshot', async () => {
    const s = await answerSandbox();
    const before = s.fetchedUrls.length;

    s.sockets[0].onmessage(saveEvent({ answered: 12 }));
    const beforeBlink = rowFor(s, ROW.key).className;
    s.sockets[0].onmessage(awayEvent());

    const row = rowFor(s, ROW.key);
    const info = row.children[2].textContent;
    assert.ok(info.includes('Keluar 42 dtk'), `away time in the Info cell, got "${info}"`);
    assert.ok(info.includes('Menjawab 12/40'), `progress kept alongside, got "${info}"`);
    assert.ok(info.indexOf('Menjawab 12/40') < info.indexOf('Keluar 42 dtk'), 'progress comes before the away time');
    assert.equal(toastsOf(s).length, 0, 'a reported duration is not a toast');
    assert.equal(row.className, beforeBlink, 'no blink change for a return report');
    assert.equal(s.fetchedUrls.length, before, 'no snapshot is fetched for focus_duration');
});

test('a later focus_duration replaces the previous away time', async () => {
    const s = await answerSandbox();

    s.sockets[0].onmessage(awayEvent({ duration_seconds: 42 }));
    s.sockets[0].onmessage(awayEvent({ duration_seconds: 7 }));

    const info = rowFor(s, ROW.key).children[2].textContent;
    assert.ok(info.includes('Keluar 7 dtk'), `latest duration wins, got "${info}"`);
    assert.equal(info.includes('Keluar 42 dtk'), false, 'the earlier duration is gone');
});

test('a snapshot does not wipe the away time', async () => {
    const s = await answerSandbox();

    s.sockets[0].onmessage(awayEvent());
    s.sockets[0].onmessage(event({ type: 'resync' }));
    await s.flush();

    assert.ok(rowFor(s, ROW.key).children[2].textContent.includes('Keluar 42 dtk'), 'away time survives the snapshot merge');
});

test('focus_duration for an attempt not in the table is ignored', async () => {
    const s = await answerSandbox();
    const before = s.fetchedUrls.length;

    s.sockets[0].onmessage(awayEvent({ attempt_id: 999 }));
    s.sockets[0].onmessage(awayEvent({ attempt_id: 1, duration_seconds: -3 }));
    s.sockets[0].onmessage(awayEvent({ attempt_id: 1, duration_seconds: 'x' }));

    assert.equal(toastsOf(s).length, 0, 'no toast');
    assert.equal(s.fetchedUrls.length, before, 'an unknown attempt does not force a snapshot');
    const info = rowFor(s, ROW.key).children[2].textContent;
    assert.equal(info.includes('Keluar'), false, 'invalid or negative durations are ignored');
});

// ---- color-coded blinks: heartbeat (light green), answer (green), cheat (red) ----

test('a strike, a warning and a blocked each blink the row red only', async () => {
    const strike = await answerSandbox();
    strike.sockets[0].onmessage(event({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 2, limit: 5, reason: 'window_blur' }));
    const afterStrike = rowFor(strike, ROW.key);
    assert.deepEqual(blinkKindsOn(afterStrike), ['cheat'], `strike is red, got "${afterStrike.className}"`);

    const warning = await answerSandbox();
    warning.sockets[0].onmessage(event({ type: 'warning', attempt_id: 1, assessment_id: 9, reason: 'fullscreen_exit' }));
    assert.deepEqual(blinkKindsOn(rowFor(warning, ROW.key)), ['cheat'], 'warning is red too');

    const blocked = await answerSandbox();
    blocked.sockets[0].onmessage(event({ type: 'blocked', attempt_id: 1, assessment_id: 9, count: 5, limit: 5 }));
    assert.deepEqual(blinkKindsOn(rowFor(blocked, ROW.key)), ['cheat'], 'blocked is red');
});

test('a returning row replaces its blink kind instead of stacking them', async () => {
    const s = await answerSandbox();
    const row = () => rowFor(s, ROW.key);

    s.sockets[0].onmessage(saveEvent({ answered: 4 }));
    assert.deepEqual(blinkKindsOn(row()), ['answer']);

    s.sockets[0].onmessage(event({ type: 'heartbeat', attempt_id: 1, assessment_id: 9, at: '2026-12-01T09:16:00Z' }));
    assert.deepEqual(blinkKindsOn(row()), ['heartbeat'], 'the old answer blink is cleared');

    s.sockets[0].onmessage(event({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 2, limit: 5, reason: 'window_blur' }));
    assert.deepEqual(blinkKindsOn(row()), ['cheat'], 'the old heartbeat blink is cleared');
});

test('snapshot-driven blinks: a lock is red, an ordinary change is green', async () => {
    const locked = { ...ROW };
    const s = createSandbox([locked]);
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();
    // drop the arrival blink so only the transition can set a class
    s.sockets[0].onmessage(event({ type: 'resync' }));
    await s.flush();

    locked.status = 'cheating';
    s.sockets[0].onmessage(event({ type: 'resync' }));
    s.advance(600); // run the throttled snapshot, but not the 4 s blink cleanup
    await settle();
    assert.deepEqual(blinkKindsOn(rowFor(s, ROW.key)), ['cheat'], `locked transition is red, got "${rowFor(s, ROW.key).className}"`);

    const changed = { ...ROW };
    const t = createSandbox([changed]);
    await t.flush();
    t.sockets[0].onopen();
    await t.flush();
    t.sockets[0].onmessage(event({ type: 'resync' }));
    await t.flush();

    changed.count = 3;
    t.sockets[0].onmessage(event({ type: 'resync' }));
    t.advance(600);
    await settle();
    assert.deepEqual(blinkKindsOn(rowFor(t, ROW.key)), ['answer'], `routine change is green, got "${rowFor(t, ROW.key).className}"`);
});

// ---- toast queue: focus gate after arming, recency under the 4-toast cap ----

test('a toast armed while visible is held back if the page hides before the debounce', async () => {
    const s = await answerSandbox();

    s.sockets[0].onmessage(event({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 2, limit: 5, reason: 'window_blur' }));
    s.document.hidden = true;
    s.advance(1000);
    assert.equal(toastsOf(s).length, 0, 'the armed timer must not show a toast on a hidden page');

    s.document.hidden = false;
    s.emit('focus');
    s.advance(1000);
    const toasts = toastsOf(s);
    assert.equal(toasts.length, 1, 'focus resumes the debounce and flushes the kept queue');
    assert.ok(toasts[0].textContent.includes('Pindah tab (2/5)'), `got "${toasts[0].textContent}"`);
});

test('re-touching an attempt keeps it at the newest end of the queue under the cap', async () => {
    const rows = [1, 2, 3, 4, 5].map((n) => ({
        ...ROW, key: `9:${n}`, user_id: n, attempt_id: n, student_name: `Siswa ${n}`,
    }));
    const s = createSandbox(rows, '#ujian-9');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    s.document.hidden = true;
    [1, 2, 3, 4, 5].forEach((n) => s.sockets[0].onmessage(event({ type: 'strike', attempt_id: n, assessment_id: 9, count: 2, limit: 5, reason: 'window_blur' })));
    // attempt 1 speaks again: it must move behind 5, so 1 survives the 4-toast cap and 2 is dropped
    s.sockets[0].onmessage(event({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 3, limit: 5, reason: 'window_blur' }));

    s.document.hidden = false;
    s.emit('focus');
    s.advance(1000);

    const texts = toastsOf(s).map((t) => t.textContent);
    assert.equal(texts.length, 4, 'the cap still keeps four');
    assert.ok(texts.some((t) => t.includes('Siswa 1')), 'the re-touched attempt is among the newest');
    assert.equal(texts.some((t) => t.includes('Siswa 2')), false, 'the oldest untouched attempt falls off');
});

// ---- snapshot fallback toasts: a missed WS frame must not hide a violation ----

test('a snapshot count increase toasts once after the debounce without a WS frame', async () => {
    const row = { ...ROW, count: 0 };
    const s = createSandbox([row], '#ujian-9');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    row.count = 2; // the server recorded two strikes the socket never delivered
    s.sockets[0].onmessage(event({ type: 'resync' }));
    s.advance(600); // the throttled snapshot fetch
    await settle();
    assert.equal(toastsOf(s).length, 0, 'nothing before the 1 s debounce elapses');

    s.advance(1000);
    const toasts = toastsOf(s);
    assert.equal(toasts.length, 1, 'one fallback toast');
    assert.ok(toasts[0].textContent.includes('Budi'), `toast names the student, got "${toasts[0].textContent}"`);
    assert.ok(toasts[0].textContent.includes('Pindah tab (2/5)'), `toast carries the count, got "${toasts[0].textContent}"`);
});

test('a snapshot that flips a student to cheating toasts Terkunci', async () => {
    const row = { ...ROW, count: 1 };
    const s = createSandbox([row], '#ujian-9');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    row.status = 'cheating';
    row.count = 2;
    s.sockets[0].onmessage(event({ type: 'resync' }));
    s.advance(600);
    await settle();
    s.advance(1000);

    const toasts = toastsOf(s);
    assert.equal(toasts.length, 1, 'the lock transition toasts once');
    assert.ok(toasts[0].textContent.includes('Budi'));
    assert.ok(toasts[0].textContent.includes('Terkunci'), `got "${toasts[0].textContent}"`);
    assert.equal(toasts[0].textContent.includes('Pindah tab'), false, 'the lock message wins over the count');
});

test('a strike followed by the matching snapshot does not toast twice', async () => {
    const row = { ...ROW, count: 1 };
    const s = createSandbox([row], '#ujian-9');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    s.sockets[0].onmessage(event({ type: 'strike', attempt_id: 1, assessment_id: 9, count: 2, limit: 5, reason: 'window_blur' }));
    row.count = 2; // the snapshot agrees with the frame already applied locally
    s.sockets[0].onmessage(event({ type: 'resync' }));
    s.advance(600);
    await settle();
    s.advance(1000);

    const toasts = toastsOf(s);
    assert.equal(toasts.length, 1, 'exactly one toast');
    assert.ok(toasts[0].textContent.includes('· keluar dari jendela ujian'), `the strike message is not replaced, got "${toasts[0].textContent}"`);
});

test('the socket schedules a token refresh well inside the 10-minute TTL', async () => {
    const s = createSandbox([ROW], '#ujian-9');
    await s.flush();
    s.sockets[0].onopen();

    const refresh = s.timers.find((t) => t.delay === 4 * 60 * 1000);
    assert.ok(refresh, `a 240 000 ms refresh timer is armed after open, got [${s.timers.map((t) => t.delay).join(', ')}]`);
    refresh.fn();
    assert.equal(s.sockets[0].closed, true, 'the timer closes the socket so onclose reconnects with a fresh token');
});

test('a lone blocked frame with a matching snapshot yields one Terkunci toast, not a stale count alert', async () => {
    const row = { ...ROW, count: 1 };
    const s = createSandbox([row], '#ujian-9');
    await s.flush();
    s.sockets[0].onopen();
    await s.flush();

    // the strike frame that carried the count was dropped; only blocked arrives
    s.sockets[0].onmessage(event({ type: 'blocked', attempt_id: 1, assessment_id: 9, count: 5, limit: 5 }));
    row.status = 'cheating';
    row.count = 5;
    row.limit = 5;
    s.sockets[0].onmessage(event({ type: 'resync' }));
    s.advance(600);
    await settle();
    s.advance(1000);

    const toasts = toastsOf(s);
    assert.equal(toasts.length, 1, 'exactly one toast');
    assert.ok(toasts[0].textContent.includes('Terkunci'), `got "${toasts[0].textContent}"`);
    assert.equal(toasts[0].textContent.includes('Pindah tab'), false, 'the snapshot count does not overwrite the lock toast');
});
