// Run: node --test tests/js/
// Loads the real anticheat core + platform files into a vm sandbox with stubbed
// DOM / jQuery / SweetAlert and a controllable clock and timer queue.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const dir = path.join(path.dirname(fileURLToPath(import.meta.url)), '../../public/assets/js/features/lms/student/assessment/anticheat');

const UA = {
    windows: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36',
    ipad: 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1',
    ipadDesktopMode: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15',
    iphone: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1',
    android: 'Mozilla/5.0 (Linux; Android 13; SM-G991B) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36',
};

// ua: user agent; touch: maxTouchPoints (iPadOS desktop mode needs > 1)
function createSandbox({ ua = UA.windows, touch = 0, started = false } = {}) {
    const listeners = {};
    const addListener = (target) => (type, fn) => {
        (listeners[target] ||= {})[type] ||= [];
        listeners[target][type].push(fn);
    };
    const removeListener = (target) => (type, fn) => {
        const list = (listeners[target] || {})[type];
        const i = list ? list.indexOf(fn) : -1;
        if (i !== -1) list.splice(i, 1);
    };
    const timers = [];
    const ajaxCalls = [];
    // heartbeat POSTs are split out: they run on their own cadence and must not be
    // mistaken for a strike/report call by tests that count detection requests
    const heartbeats = [];
    const beacons = [];
    const sockets = [];
    const prevented = [];
    const intervals = [];
    const bodyChildren = [];
    const swalCalls = [];
    let clock = 1_000_000;

    const makeElement = () => {
        const button = { addEventListener(type, fn) { button.onClick = fn; } };
        return {
            style: {},
            setAttribute() {},
            querySelector: () => button,
            button,
        };
    };

    const document = {
        hidden: false,
        activeElement: null,
        fullscreenEnabled: true,
        fullscreenElement: null,
        documentElement: { requestFullscreen: () => Promise.resolve() },
        addEventListener: addListener('document'),
        hasFocus: () => true,
        querySelector: () => null,
        getElementById: (id) => bodyChildren.find((el) => el.id === id) || null,
        createElement: () => makeElement(),
        head: { appendChild() {} },
        body: { appendChild: (el) => bodyChildren.push(el), style: {} },
    };

    const sandbox = {
        console,
        document,
        navigator: {
            userAgent: ua,
            maxTouchPoints: touch,
            sendBeacon: (url, body) => { beacons.push({ url, body }); return true; },
        },
        FormData: class {
            constructor() { this.fields = {}; }
            append(k, v) { this.fields[k] = v; }
        },
        screen: {},
        localStorage: { getItem: () => (started ? 'started' : null), setItem() {}, removeItem() {} },
        Date: { now: () => clock },
        setTimeout: (fn, ms) => { timers.push({ fn, at: clock + (ms || 0) }); return timers.length; },
        clearTimeout: () => {},
        setInterval: (fn, ms) => { fn.delay = ms; intervals.push(fn); return intervals.length; },
        clearInterval: () => {},
        Swal: {
            fire: (opts) => { swalCalls.push(opts); return { then() { return this; } }; },
            close: () => { sandbox.swalClosed = true; }
        },
        Event: class {
            constructor(type, opts = {}) { this.type = type; Object.assign(this, opts); }
        },
        WebSocket: class { constructor(url) { this.url = url; sockets.push(this); } close() { this.closed = true; } },
        location: { protocol: 'https:', host: 'example.test', href: '' },
        $: () => ({ attr: () => 'csrf' }),
        getTotalExamDuration: () => 0, // defined by the student form script in the page
        role: 'student', schoolName: 'sekolah', schoolId: 1, curriculumId: 1,
        mapelId: 1, assessmentTypeId: 1, semester: 1, assessmentId: 1,
    };
    sandbox.$.ajax = (opts) => {
        if (/\/heartbeat$/.test(opts.url || '')) { heartbeats.push(opts); return; }
        ajaxCalls.push(opts);
    };
    sandbox.window = sandbox;
    sandbox.addEventListener = addListener('window');
    sandbox.removeEventListener = removeListener('window');
    vm.createContext(sandbox);

    for (const file of ['anticheat-core.js', 'anticheat-desktop.js', 'anticheat-mobile.js', 'anticheat-ios.js']) {
        vm.runInContext(fs.readFileSync(path.join(dir, file), 'utf8'), sandbox, { filename: file });
    }

    const fire = (target, type, event = {}) => {
        for (const fn of listeners[target]?.[type] || []) {
            fn({ preventDefault: () => prevented.push(type), ...event });
        }
    };
    const runTimers = () => {
        for (const t of timers.splice(0)) t.fn();
    };
    const advance = (ms) => { clock += ms; };

    return {
        sandbox, document, ajaxCalls, heartbeats, beacons, sockets, prevented, intervals, bodyChildren, swalCalls, fire, runTimers, advance,
        get: (expr) => vm.runInContext(expr, sandbox),
        run: (code) => vm.runInContext(code, sandbox),
        // full: real initAntiCheatSystem (overlay, heartbeat, cooldown release); otherwise platform layer only
        init: ({ full = true } = {}) => vm.runInContext(
            full ? 'initAntiCheatSystem()' : 'AntiCheatPlatforms.forEach(function (p) { p.init(); })', sandbox),
        lastReason: () => ajaxCalls.at(-1)?.data.reason,
        overlay: () => bodyChildren.find((el) => el.id === 'anticheat-fullscreen-overlay') || null,
    };
}

const flush = () => new Promise((resolve) => setImmediate(resolve));

test('window blur while typing in a text field is logged as a warning, not a strike', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');
    s.document.activeElement = { tagName: 'INPUT', isContentEditable: false, closest: () => null };
    s.document.hasFocus = () => false;

    s.fire('window', 'blur');
    s.advance(600);
    s.runTimers();

    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'window_blur');
    assert.equal(s.ajaxCalls[0].data.warning, true);
});

test('window blur from a button is still a strike', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');
    s.document.activeElement = { tagName: 'BUTTON', isContentEditable: false, closest: () => null };
    s.document.hasFocus = () => false;

    s.fire('window', 'blur');
    s.advance(600);
    s.runTimers();

    assert.equal(s.ajaxCalls[0].data.warning, false);
});

test('window blur while a SweetAlert dialog is focused is not reported', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');
    s.document.activeElement = { tagName: 'BUTTON', isContentEditable: false, closest: (sel) => (sel.includes('swal2') ? {} : null) };
    s.document.hasFocus = () => false;

    s.fire('window', 'blur');
    s.advance(600);
    s.runTimers();

    assert.equal(s.ajaxCalls.length, 0);
});

test('a duplicate (ok) response re-arms detection instead of leaving it stuck', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');

    s.run("reportCheating('visibility_hidden')");
    assert.equal(s.get('antiCheatCooldown'), true);

    s.ajaxCalls[0].success({ status: 'ok' });
    assert.equal(s.get('antiCheatCooldown'), false);
});

test('reportCheating reports whether a request was actually sent', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');

    assert.equal(s.run("reportCheating('a')"), true);
    assert.equal(s.run("reportCheating('b')"), false, 'inside the 4s debounce');
});

test('Grammarly strike is retried when the debounce drops the first report', () => {
    const s = createSandbox();
    s.init({ full: false });
    s.run('antiCheatCooldown = false');
    s.document.querySelector = (sel) => (sel.includes('grammarly') ? {} : null);

    s.run("reportCheating('visibility_hidden')");
    s.ajaxCalls[0].success({ status: 'ok' });
    s.intervals.forEach((fn) => fn());
    assert.equal(s.ajaxCalls.length, 1, 'dropped by debounce, nothing sent');

    s.advance(5000);
    s.intervals.forEach((fn) => fn());
    assert.equal(s.ajaxCalls.length, 2);
    assert.equal(s.lastReason(), 'grammarly_extension');

    s.ajaxCalls[1].success({ status: 'ok' });
    s.advance(5000);
    s.intervals.forEach((fn) => fn());
    assert.equal(s.ajaxCalls.length, 2);
});

test('F5 and Ctrl+R reload is allowed and beaconed as a warning, never a strike', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');

    s.fire('document', 'keydown', { key: 'F5', ctrlKey: false, metaKey: false, shiftKey: false, altKey: false });
    s.fire('document', 'keydown', { key: 'r', ctrlKey: true, metaKey: false, shiftKey: false, altKey: false });

    assert.equal(s.prevented.length, 0, 'reload is not blocked');
    assert.equal(s.ajaxCalls.length, 0, 'no strike request');
    assert.equal(s.beacons.length, 2);
    assert.match(s.beacons[0].url, /report-tab-switch$/);
    assert.equal(s.beacons[0].body.fields.warning, '1');
    assert.equal(s.beacons[0].body.fields.reason, 'reload_shortcut');
});

test('Ctrl+L is still blocked and struck as a navigation shortcut', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');

    s.fire('document', 'keydown', { key: 'l', ctrlKey: true, metaKey: false, shiftKey: false, altKey: false });

    assert.equal(s.prevented.length, 1);
    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'tab_shortcut');
    assert.equal(s.ajaxCalls[0].data.warning, false);
});

test('iPad (iPadOS UA and desktop-mode Mac UA) has no fullscreen overlay and is not locked out', () => {
    for (const [ua, touch] of [[UA.ipad, 0], [UA.ipadDesktopMode, 5]]) {
        const s = createSandbox({ ua, touch, started: true });
        s.init();

        // fullscreenEnabled is true on iPad, but the overlay must not exist
        assert.equal(s.get('isFullscreenSupported()'), false);
        assert.equal(s.overlay(), null);

        // detection is released after the startup buffer so leave-events count
        s.runTimers();
        assert.equal(s.get('antiCheatCooldown'), false);
    }
});

test('overlay button refused by the browser releases the exam instead of locking it', async () => {
    const s = createSandbox();
    s.document.documentElement.requestFullscreen = () => Promise.reject(new Error('not allowed'));
    s.init();
    await flush(); // the auto-request on load settles before the student clicks

    assert.ok(s.overlay(), 'desktop shows the overlay before fullscreen');
    s.overlay().style.display = 'flex';
    s.overlay().querySelector().onClick();
    await flush();

    assert.equal(s.get('isFullscreenSupported()'), false);
    assert.equal(s.overlay().style.display, 'none');
    assert.equal(s.get('antiCheatCooldown'), false);
});

test('a fullscreen request refused without a click (auto on load) does not disable fullscreen', async () => {
    const s = createSandbox();
    s.document.documentElement.requestFullscreen = () => Promise.reject(new Error('no gesture'));
    s.init();
    await flush();

    assert.equal(s.get('isFullscreenSupported()'), true);
});

test('leaving and returning on iPad counts one strike, not one per return event', () => {
    const s = createSandbox({ ua: UA.ipad });
    s.init();
    s.run('antiCheatCooldown = false');

    s.document.hidden = true;
    s.fire('document', 'visibilitychange');
    s.fire('window', 'pagehide');
    s.ajaxCalls[0].success({ status: 'ok' });

    s.advance(30_000);
    s.document.hidden = false;
    s.fire('document', 'visibilitychange');
    s.fire('window', 'pageshow', { persisted: true });

    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'visibility_hidden');
});

test('Android freeze/resume cycle counts one strike, not one per return event', () => {
    const s = createSandbox({ ua: UA.android, touch: 5 });
    s.init();
    s.run('antiCheatCooldown = false');

    s.fire('document', 'freeze');
    s.ajaxCalls[0].success({ status: 'ok' });

    s.advance(30_000);
    s.fire('document', 'resume');
    s.fire('window', 'pageshow', { persisted: true });

    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'page_freeze');
});

test('a blocked attempt stays on the page and opens the unlock socket instead of redirecting', () => {
    const s = createSandbox();
    s.init();
    s.run('handleBlocked()');

    assert.equal(s.get('examFinished'), true);
    assert.equal(s.sandbox.location.href, '', 'no redirect while waiting for unlock');
    assert.equal(s.ajaxCalls.length, 1, 'requests a student token');
    assert.match(s.ajaxCalls[0].url, /exam-token/);

    s.ajaxCalls[0].success({ url: '/proctor/ws', token: 'tok' });
    assert.equal(s.sockets.length, 1);
    assert.match(s.sockets[0].url, /^wss:\/\/example\.test\/proctor\/ws\?token=tok$/);
});

test('an approved unlock resumes the exam in place', () => {
    const s = createSandbox();
    s.init();
    s.run('handleBlocked()');
    s.ajaxCalls[0].success({ url: '/proctor/ws', token: 'tok' });

    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'unlock_resolved', attempt_id: 1, status: 'approved' }) });

    assert.equal(s.get('examFinished'), false, 'exam continues');
    assert.equal(s.get('isWarningModalOpen'), false);
    assert.equal(s.get('antiCheatCooldown'), false, 'detection re-armed');
    assert.equal(s.sandbox.location.href, '', 'no redirect');
    assert.notEqual(s.sockets[0].closed, true, 'the exam socket stays open for pause, resume and stop');
});

test('a denied unlock redirects to the assessment list', () => {
    const s = createSandbox();
    s.init();
    s.run('handleBlocked()');
    s.ajaxCalls[0].success({ url: '/proctor/ws', token: 'tok' });

    s.sockets[0].onmessage({ data: JSON.stringify({ type: 'unlock_resolved', attempt_id: 1, status: 'denied' }) });

    assert.match(s.sandbox.location.href, /learning\/assessment/);
});

// ---- clipboard guard -------------------------------------------------------
// The guard needs a real focus target: disableCopyPaste() still blocks paste
// whenever document.activeElement is not an input, so tests keep the answer
// field focused and vary only the event target / inputType / data.
const answerField = (tagName = 'TEXTAREA', extra = {}) => ({
    tagName,
    type: 'text',
    isContentEditable: false,
    closest: () => null,
    ...extra,
});

// a plain textarea/input stub with a value and dispatch tracking
const textField = (value = '') => answerField('TEXTAREA', {
    value,
    selectionStart: 0,
    selectionEnd: 0,
    dispatched: [],
    dispatchEvent(evt) { this.dispatched.push(evt.type); return true; },
});

const richField = (text = '') => ({
    tagName: 'DIV',
    isContentEditable: true,
    textContent: text,
    closest: () => null,
});

const pasteData = (text = '', files = []) => ({
    files,
    getData: (kind) => (kind === 'text/plain' || kind === 'text/html' ? text : ''),
});

// a fresh sandbox whose answer field is focused and whose cooldown is released
function clipboardSandbox(field = textField()) {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');
    s.document.activeElement = field;
    return { s, field };
}

test('paste into an answer textarea is blocked and struck as clipboard_paste', () => {
    const { s, field } = clipboardSandbox();

    s.fire('document', 'paste', { target: field, clipboardData: pasteData('jawaban curang') });

    assert.deepEqual(s.prevented, ['paste']);
    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_paste');
    assert.equal(s.ajaxCalls[0].data.warning, false);
});

test('paste outside an answer field is left alone by the clipboard guard', () => {
    const { s } = clipboardSandbox();

    s.fire('document', 'paste', { target: answerField('BUTTON'), clipboardData: pasteData('jawaban curang') });

    assert.equal(s.prevented.length, 0);
    assert.equal(s.ajaxCalls.length, 0);
});

test('pasting only an image file into an answer field is left to the CKEditor warning', () => {
    const { s, field } = clipboardSandbox();

    s.fire('document', 'paste', { target: field, clipboardData: pasteData('', [{ type: 'image/png' }]) });

    assert.equal(s.ajaxCalls.length, 0);
    assert.equal(s.prevented.length, 0);
});

test('beforeinput insertFromPaste in an answer field is blocked and struck', () => {
    const { s, field } = clipboardSandbox();

    s.fire('document', 'beforeinput', { target: field, inputType: 'insertFromPaste', data: null });

    assert.deepEqual(s.prevented, ['beforeinput']);
    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_paste');
});

test('internal drag/drop (insertFromDrop) is never blocked or reported', () => {
    const { s, field } = clipboardSandbox();

    s.fire('document', 'beforeinput', { target: field, inputType: 'insertFromDrop', data: 'jawaban dipindah' });

    assert.equal(s.prevented.length, 0);
    assert.equal(s.ajaxCalls.length, 0);
});

test('an image paste delivered via beforeinput insertFromPaste is left to the CKEditor warning', () => {
    const { s, field } = clipboardSandbox();

    s.fire('document', 'beforeinput', {
        target: field, inputType: 'insertFromPaste', data: null, dataTransfer: { files: [{}] },
    });

    assert.equal(s.prevented.length, 0);
    assert.equal(s.ajaxCalls.length, 0);
});

test('a 25-char two-word insertText is canceled and struck as clipboard_paste', () => {
    const { s, field } = clipboardSandbox();

    s.fire('document', 'beforeinput', { target: field, inputType: 'insertText', data: 'jawaban ujian yang panjang' });

    assert.deepEqual(s.prevented, ['beforeinput'], 'cancelable: the pasted text never lands');
    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_paste');
    assert.equal(s.ajaxCalls[0].data.warning, false);
});

test('the same bulk insertText right after an Android keydown (keyCode 229) is still struck', () => {
    const { s, field } = clipboardSandbox();

    // Android soft keyboards emit 229 before every IME commit; the old 500ms
    // keydown gate treated this as fast typing and reported nothing
    s.fire('document', 'keydown', { key: 'Unidentified', keyCode: 229, target: field });
    s.advance(10);
    s.fire('document', 'beforeinput', { target: field, inputType: 'insertText', data: 'jawaban ujian yang panjang' });

    assert.deepEqual(s.prevented, ['beforeinput']);
    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_paste');
    assert.equal(s.ajaxCalls[0].data.warning, false);
});

test('a short typed word or word plus trailing space is never reported', () => {
    for (const data of ['hello ', 'short ', 'kata']) {
        const { s, field } = clipboardSandbox();

        s.fire('document', 'beforeinput', { target: field, inputType: 'insertText', data });

        assert.equal(s.ajaxCalls.length, 0, `'${data}' must not report`);
        assert.equal(s.prevented.length, 0);
    }
});

test('a 12-char two-word insertText is a warning only, never prevented', () => {
    const { s, field } = clipboardSandbox();

    s.fire('document', 'beforeinput', { target: field, inputType: 'insertText', data: 'abc defghijk' });

    assert.equal(s.prevented.length, 0, 'below the strike rule: typing is not blocked');
    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_bulk_insert');
    assert.equal(s.ajaxCalls[0].data.warning, true);
});

test('a 9-char two-word commit is a warning-only bulk insert', () => {
    const { s, field } = clipboardSandbox();

    s.fire('document', 'beforeinput', { target: field, inputType: 'insertText', data: 'ab cd efg' });

    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_bulk_insert');
    assert.equal(s.ajaxCalls[0].data.warning, true);
});

test('a very long single-token insert (45 chars, no spaces) is struck by length', () => {
    const { s, field } = clipboardSandbox();

    s.fire('document', 'beforeinput', { target: field, inputType: 'insertText', data: 'x'.repeat(45) });

    assert.deepEqual(s.prevented, ['beforeinput']);
    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_paste');
    assert.equal(s.ajaxCalls[0].data.warning, false);
});

test('insertCompositionText is never reported directly (the composition path handles it)', () => {
    const { s, field } = clipboardSandbox();

    s.fire('document', 'beforeinput', { target: field, inputType: 'insertCompositionText', data: 'ini adalah jawaban ujian' });

    assert.equal(s.ajaxCalls.length, 0);
    assert.equal(s.prevented.length, 0);
});

test('a bulk insert during a finished exam is not reported', () => {
    const { s, field } = clipboardSandbox();
    s.run('examFinished = true');

    s.fire('document', 'beforeinput', { target: field, inputType: 'insertText', data: 'jawaban ujian yang panjang' });

    assert.equal(s.ajaxCalls.length, 0);
});

// ---- Gboard composition path ----------------------------------------------
test('a clipboard-sized composition is reverted and struck as clipboard_paste', () => {
    const field = textField('abc');
    const { s } = clipboardSandbox(field);
    const chunk = 'jawaban ujian yang salah besar';

    s.fire('document', 'compositionstart', { target: field });
    field.value = 'abc' + chunk;
    field.selectionStart = field.selectionEnd = field.value.length;
    s.fire('document', 'compositionend', { target: field });

    assert.equal(field.value, 'abc', 'the pasted chunk is removed from the answer');
    assert.deepEqual(field.dispatched, ['input'], 'the corrected value is re-saved by the app');
    assert.equal(field.selectionStart, 3, 'caret returns to the end of the restored text');
    assert.equal(s.prevented.length, 0, 'compositions cannot be canceled');
    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_paste');
    assert.equal(s.ajaxCalls[0].data.warning, false);
});

test('a composition with a single 20-char word is left alone', () => {
    const field = textField('abc');
    const { s } = clipboardSandbox(field);

    s.fire('document', 'compositionstart', { target: field });
    field.value = 'abc' + 'x'.repeat(20);
    s.fire('document', 'compositionend', { target: field });

    assert.equal(field.value, 'abc' + 'x'.repeat(20), 'no revert');
    assert.equal(s.ajaxCalls.length, 0);
});

test('a composition during a finished exam neither reverts nor reports', () => {
    const field = textField('abc');
    const { s } = clipboardSandbox(field);
    s.run('examFinished = true');

    s.fire('document', 'compositionstart', { target: field });
    field.value = 'abc' + 'jawaban ujian yang salah besar';
    s.fire('document', 'compositionend', { target: field });

    assert.equal(field.value, 'abc' + 'jawaban ujian yang salah besar');
    assert.equal(s.ajaxCalls.length, 0);
});

test('a composition that ends on a different field is discarded', () => {
    const field = textField('abc');
    const other = textField('xyz');
    const { s } = clipboardSandbox(field);

    s.fire('document', 'compositionstart', { target: field });
    other.value = 'xyz' + 'jawaban ujian yang salah besar';
    s.fire('document', 'compositionend', { target: other });

    assert.equal(other.value, 'xyz' + 'jawaban ujian yang salah besar');
    assert.equal(s.ajaxCalls.length, 0);
});

test('CKEditor answers are reverted through window.assessmentAnswerGuard', () => {
    const field = richField('abc');
    const { s } = clipboardSandbox(field);
    const token = { kind: 'ckeditor', data: 'abc' };
    const calls = [];
    s.sandbox.assessmentAnswerGuard = {
        snapshot: (el) => { calls.push(['snapshot', el]); return token; },
        revert: (el, t) => { calls.push(['revert', el, t]); return true; },
    };

    s.fire('document', 'compositionstart', { target: field });
    field.textContent = 'abc' + 'jawaban ujian yang salah besar';
    s.fire('document', 'compositionend', { target: field });

    assert.deepEqual(calls[0], ['snapshot', field]);
    assert.deepEqual(calls[1], ['revert', field, token]);
    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_paste');
    assert.equal(s.ajaxCalls[0].data.warning, false);
});

test('a CKEditor answer still reports the strike when the guard cannot revert', () => {
    const field = richField('abc');
    const { s } = clipboardSandbox(field);
    s.sandbox.assessmentAnswerGuard = {
        snapshot: () => ({ kind: 'ckeditor', data: 'abc' }),
        revert: () => false,
    };

    s.fire('document', 'compositionstart', { target: field });
    field.textContent = 'abc' + 'jawaban ujian yang salah besar';
    s.fire('document', 'compositionend', { target: field });

    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_paste');
});

// ---- input fallback (engines without beforeinput) -------------------------
test('the input fallback reports bulk text only when beforeinput is unavailable', () => {
    const withInputType = clipboardSandbox();
    withInputType.s.fire('document', 'input', {
        target: withInputType.field, inputType: 'insertText', data: 'ini adalah jawaban ujian',
    });
    assert.equal(withInputType.s.ajaxCalls.length, 0, 'beforeinput-capable engines are handled there');

    const legacy = clipboardSandbox(textField('abc'));
    legacy.s.fire('document', 'focusin', { target: legacy.field });
    legacy.field.value = 'abc' + 'jawaban ujian yang salah';
    legacy.s.fire('document', 'input', { target: legacy.field });
    assert.equal(legacy.s.ajaxCalls.length, 1);
    assert.equal(legacy.s.lastReason(), 'clipboard_paste');
    assert.equal(legacy.s.ajaxCalls[0].data.warning, false);
    assert.equal(legacy.field.value, 'abc', 'bulk text is reverted out of the field');
});

// ---- strike modal copy ----------------------------------------------------
test('a clipboard strike shows paste copy, not the leave-page/fullscreen modal', () => {
    const { s } = clipboardSandbox();

    s.run("reportCheating('clipboard_paste')");
    s.ajaxCalls[0].success({ status: 'warning', count: 1, max_count: 5 });

    assert.equal(s.swalCalls.length, 1);
    assert.equal(s.swalCalls[0].title, 'Teks tempel terdeteksi');
    assert.equal(s.swalCalls[0].confirmButtonText, 'Lanjutkan Ujian');
    assert.match(s.swalCalls[0].text, /Menempel teks ke jawaban tidak diperbolehkan\. Pelanggaran \(1\/5\)/);
    assert.doesNotMatch(s.swalCalls[0].text, /dihapus/);
});

test('other strikes keep the generic leave-page modal', () => {
    const { s } = clipboardSandbox();

    s.run("reportCheating('visibility_hidden')");
    s.ajaxCalls[0].success({ status: 'warning', count: 1, max_count: 5 });

    assert.equal(s.swalCalls.length, 1);
    assert.equal(s.swalCalls[0].title, 'Peringatan!');
    assert.match(s.swalCalls[0].text, /meninggalkan halaman ujian/);
    assert.equal(s.swalCalls[0].confirmButtonText, 'Masuk Fullscreen');
});

// ---- QA regressions: revert independent of the report layer ----------------
test('a composition bulk is reverted even while detection cooldown is active', () => {
    const field = textField('abc');
    const { s } = clipboardSandbox(field);
    const chunk = 'jawaban ujian yang salah besar';
    s.run('antiCheatCooldown = true');

    s.fire('document', 'compositionstart', { target: field });
    field.value = 'abc' + chunk;
    s.fire('document', 'compositionend', { target: field });

    assert.equal(field.value, 'abc', 'the pasted text must not stay in the answer');
    assert.equal(s.ajaxCalls.length, 0, 'the report itself is suppressed by the cooldown');

    s.run('antiCheatCooldown = false');
    s.fire('document', 'compositionstart', { target: field });
    field.value = 'abc' + chunk;
    s.fire('document', 'compositionend', { target: field });

    assert.equal(field.value, 'abc');
    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_paste');
});

test('a composition bulk is reverted while a warning modal is open', () => {
    const field = textField('abc');
    const { s } = clipboardSandbox(field);
    s.run('isWarningModalOpen = true');

    s.fire('document', 'compositionstart', { target: field });
    field.value = 'abc' + 'jawaban ujian yang salah besar';
    s.fire('document', 'compositionend', { target: field });

    assert.equal(field.value, 'abc');
    assert.equal(s.ajaxCalls.length, 0);
});

test('after a fallback revert the baseline tracks the restored text', () => {
    const field = textField('abc');
    const { s } = clipboardSandbox(field);
    s.fire('document', 'focusin', { target: field });

    field.value = 'abc' + 'jawaban ujian yang salah';
    s.fire('document', 'input', { target: field });
    assert.equal(field.value, 'abc');
    s.ajaxCalls[0].success({ status: 'ok' });

    s.advance(5000);
    field.value = 'abc' + 'kunci jawaban lain';
    s.fire('document', 'input', { target: field });

    assert.equal(field.value, 'abc', 'the second bulk insert is detected again');
    assert.equal(s.ajaxCalls.length, 2);
    assert.equal(s.lastReason(), 'clipboard_paste');
});

test('a composition chunk with newlines is struck even when the field text is flattened', () => {
    const field = textField('abc');
    const { s } = clipboardSandbox(field);
    const raw = 'aaaaa\nbbbbb\nccccc';

    s.fire('document', 'compositionstart', { target: field });
    field.value = 'abc' + raw.replace(/[\r\n]/g, '');
    s.fire('document', 'compositionend', { target: field, data: raw });

    assert.equal(field.value, 'abc');
    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_paste');
    assert.equal(s.ajaxCalls[0].data.warning, false);
});

test('a non-cancelable insertText is reverted and struck after the DOM change', () => {
    const field = textField('abc');
    const { s } = clipboardSandbox(field);
    const chunk = 'jawaban ujian yang salah';

    s.fire('document', 'beforeinput', { target: field, inputType: 'insertText', data: chunk, cancelable: false });
    assert.equal(s.prevented.length, 0, 'cannot cancel: no false claim of blocking');

    field.value = 'abc' + chunk;
    s.fire('document', 'input', { target: field, inputType: 'insertText', data: chunk });

    assert.equal(field.value, 'abc');
    assert.equal(s.ajaxCalls.length, 1);
    assert.equal(s.lastReason(), 'clipboard_paste');
    assert.equal(s.ajaxCalls[0].data.warning, false);
});

test('an IME that re-applies the commit after compositionend is reverted once more', () => {
    const field = textField('abc');
    const { s } = clipboardSandbox(field);
    const chunk = 'jawaban ujian yang salah besar';

    s.fire('document', 'compositionstart', { target: field });
    field.value = 'abc' + chunk;
    s.fire('document', 'compositionend', { target: field });
    assert.equal(field.value, 'abc');

    field.value = 'abc' + chunk; // Android IME re-applies the pending commit
    s.runTimers();

    assert.equal(field.value, 'abc');
    assert.equal(s.ajaxCalls.length, 1, 'the verification pass never reports a second strike');
});

test('a bulk-insert warning does not swallow the next clipboard strike', () => {
    const { s } = clipboardSandbox();

    assert.equal(s.run("reportCheating('clipboard_bulk_insert', false, true)"), true);
    assert.equal(s.run("reportCheating('clipboard_paste')"), true);

    assert.equal(s.ajaxCalls.length, 2);
    assert.equal(s.ajaxCalls[0].data.reason, 'clipboard_bulk_insert');
    assert.equal(s.ajaxCalls[0].data.warning, true);
    assert.equal(s.ajaxCalls[1].data.reason, 'clipboard_paste');
    assert.equal(s.ajaxCalls[1].data.warning, false);
});

// ---- focus tracking: away time reported on return ------------------------
// Platform layers also react to these events (leave strikes), so assertions
// target the call carrying data.focus_return === 1, never the total count.
const focusReturnCalls = (s) => s.ajaxCalls.filter((c) => c.data && c.data.focus_return === 1);

test('a visible return after a hidden tab reports the away duration once', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');

    s.document.hidden = true;
    s.fire('document', 'visibilitychange');
    s.advance(5000);
    s.document.hidden = false;
    s.fire('document', 'visibilitychange');
    s.runTimers();

    const calls = focusReturnCalls(s);
    assert.equal(calls.length, 1);
    assert.equal(calls[0].data.reason, 'visibility_hidden');
    assert.equal(calls[0].data.duration_seconds, 5);
    assert.equal(calls[0].data.warning, true, 'never a strike');
    assert.equal(calls[0].data.force, true);
});

test('a sub-second leave is not reported', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');

    s.document.hidden = true;
    s.fire('document', 'visibilitychange');
    s.advance(400);
    s.document.hidden = false;
    s.fire('document', 'visibilitychange');
    s.runTimers();

    assert.equal(focusReturnCalls(s).length, 0);
});

test('a window blur return reports window_blur with the away duration', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');

    s.fire('window', 'blur');
    s.advance(3000);
    s.fire('window', 'focus');
    s.runTimers();

    const calls = focusReturnCalls(s);
    assert.equal(calls.length, 1);
    assert.equal(calls[0].data.reason, 'window_blur');
    assert.equal(calls[0].data.duration_seconds, 3);
});

test('duplicate focus + visibilitychange on return reports focus_return once', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');

    s.document.hidden = true;
    s.fire('document', 'visibilitychange');
    s.advance(2000);
    s.document.hidden = false;
    s.fire('document', 'visibilitychange');
    s.fire('window', 'focus');
    s.runTimers();

    assert.equal(focusReturnCalls(s).length, 1, 'coalesced into one report');
});

test('leaving and returning after the exam finished reports nothing', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');
    s.run('examFinished = true');

    s.document.hidden = true;
    s.fire('document', 'visibilitychange');
    s.advance(5000);
    s.document.hidden = false;
    s.fire('document', 'visibilitychange');
    s.runTimers();

    assert.equal(focusReturnCalls(s).length, 0);
});

// ---- heartbeat cadence, tick safety net and screen wake lock --------------
const heartbeatTick = (s) => s.intervals.find((fn) => fn.delay === 1000);

test('the heartbeat tick runs every 1000 ms', () => {
    const s = createSandbox();
    s.init();

    const tick = heartbeatTick(s);
    assert.ok(tick, 'the heartbeat interval is registered with its delay');
    assert.equal(s.get('heartbeatInterval') !== null, true);
    assert.equal(s.get('HEARTBEAT_POST_EVERY'), 30, 'the server POST is throttled to every 30 ticks');
});

test('the heartbeat posts once at start and then only on every 30th tick', () => {
    const s = createSandbox();
    s.init();
    const tick = heartbeatTick(s);

    assert.equal(s.heartbeats.length, 1, 'one POST immediately when the heartbeat starts');
    assert.equal(s.heartbeats[0].timeout, 8000, 'the request keeps its timeout');
    assert.equal(s.heartbeats[0].success, s.get('handleHeartbeatResponse'), 'responses still go through the shared handler');

    for (let i = 0; i < 29; i++) tick();
    assert.equal(s.heartbeats.length, 1, 'no extra POST before the 30th tick');

    tick();
    assert.equal(s.heartbeats.length, 2, 'the 30th tick posts a beat');

    for (let i = 0; i < 29; i++) tick();
    assert.equal(s.heartbeats.length, 2, 'the counter restarts after a post');
    tick();
    assert.equal(s.heartbeats.length, 3, 'the cycle repeats');
});

test('a hidden window detected only on a heartbeat tick reports visibility_hidden once', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');

    s.document.hidden = true;
    s.document.hasFocus = () => false;
    const tick = heartbeatTick(s);
    tick();
    tick();

    const reports = s.ajaxCalls.filter((c) => c.data && c.data.reason === 'visibility_hidden');
    assert.equal(reports.length, 1, 'the 4s debounce prevents one report per tick');
});

test('a page without focus found on a heartbeat tick reports window_blur once per debounce', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');

    s.document.hidden = false;
    s.document.hasFocus = () => false;
    const tick = heartbeatTick(s);

    tick();
    const reports = () => s.ajaxCalls.filter((c) => c.data && c.data.reason === 'window_blur');
    assert.equal(reports().length, 1);

    // same tick again inside the debounce window: nothing new
    tick();
    assert.equal(reports().length, 1);

    // detection is re-armed once the report settles and 4s pass
    s.ajaxCalls[0].success({ status: 'ok' });
    s.advance(4001);
    tick();
    assert.equal(reports().length, 2);
});

test('screen wake lock is requested at start, re-acquired after a hide and released on stop', async () => {
    const s = createSandbox();
    const requests = [];
    const sentinels = [];
    s.sandbox.navigator.wakeLock = {
        request: (type) => {
            requests.push(type);
            const sentinel = {
                type,
                released: false,
                listeners: [],
                addEventListener(t, fn) { this.listeners.push(fn); },
                release() { this.released = true; return Promise.resolve(); },
            };
            sentinels.push(sentinel);
            return Promise.resolve(sentinel);
        },
    };

    s.init();
    await flush();

    assert.deepEqual(requests, ['screen']);
    assert.ok(s.get('wakeLockSentinel'), 'the sentinel is held while the exam runs');

    // hidden -> visible: the browser's lock survives until it is released
    s.document.hidden = false;
    s.fire('document', 'visibilitychange');
    await flush();
    assert.equal(requests.length, 1, 'no duplicate request while the lock is held');

    // simulate the browser dropping the lock, then returning to the page
    sentinels[0].listeners.forEach((fn) => fn());
    assert.equal(s.get('wakeLockSentinel'), null);
    s.fire('document', 'visibilitychange');
    await flush();
    assert.equal(requests.length, 2, 'the lock is re-acquired on return');

    s.run('stopHeartbeat()');
    assert.equal(sentinels[1].released, true);
    assert.equal(s.get('wakeLockSentinel'), null);
});

test('a visibilitychange during an in-flight wake lock request never issues a second one', async () => {
    const s = createSandbox();
    const requests = [];
    const pending = [];
    s.sandbox.navigator.wakeLock = {
        request: (type) => {
            requests.push(type);
            return new Promise((resolve) => { pending.push(resolve); });
        },
    };

    // startHeartbeat() and visibilitychange -> visible fire back to back
    s.init();
    s.fire('document', 'visibilitychange');
    assert.equal(requests.length, 1, 'the in-flight guard blocks the duplicate request');
    assert.equal(s.get('wakeLockPending'), true);

    const sentinel = {
        listeners: [],
        released: false,
        addEventListener(t, fn) { this.listeners.push(fn); },
        release() { this.released = true; return Promise.resolve(); },
    };
    pending[0](sentinel);
    await flush();
    assert.equal(s.get('wakeLockSentinel'), sentinel);
    assert.equal(s.get('wakeLockPending'), false, 'the flag clears when the promise settles');

    // lock held: a further visible event still does not request
    s.fire('document', 'visibilitychange');
    assert.equal(requests.length, 1);

    // the browser drops the lock: the next visible event re-requests exactly once
    sentinel.listeners.forEach((fn) => fn());
    assert.equal(s.get('wakeLockSentinel'), null);
    s.fire('document', 'visibilitychange');
    assert.equal(requests.length, 2);
});

test('an iOS pagehide return reports page_hide with the away duration', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');

    s.fire('window', 'pagehide');
    s.advance(7000);
    s.document.hidden = false;
    s.fire('document', 'visibilitychange');
    s.runTimers();

    const calls = focusReturnCalls(s);
    assert.equal(calls.length, 1);
    assert.equal(calls[0].data.reason, 'page_hide');
    assert.equal(calls[0].data.duration_seconds, 7);
});

test('a leave while the file picker is open is not tracked', () => {
    const s = createSandbox();
    s.init();
    s.run('antiCheatCooldown = false');
    s.run('window.isSelectingFile = true');

    s.document.hidden = true;
    s.fire('document', 'visibilitychange');
    s.advance(5000);
    s.document.hidden = false;
    s.fire('document', 'visibilitychange');
    s.runTimers();

    assert.equal(focusReturnCalls(s).length, 0);
});
