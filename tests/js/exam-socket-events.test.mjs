// Run: node --test tests/js/
// Regression guard: the teacher-control websocket events (exam_paused /
// exam_resumed / exam_stopped) are dispatched by anticheat-core.js through
// global calls. Their handlers live in start-timer-assessment-test.js and
// must therefore be top-level declarations, not nested inside startTimer().
//
// Loads the real anticheat core + platform files, then the real timer script,
// into ONE vm sandbox with a stubbed DOM / jQuery / SweetAlert and a
// controllable clock. No jsdom, no npm dependencies.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const assessmentDir = path.join(
    path.dirname(fileURLToPath(import.meta.url)),
    '../../public/assets/js/features/lms/student/assessment',
);
const anticheatDir = path.join(assessmentDir, 'anticheat');

const files = [
    path.join(anticheatDir, 'anticheat-core.js'),
    path.join(anticheatDir, 'anticheat-desktop.js'),
    path.join(anticheatDir, 'anticheat-mobile.js'),
    path.join(anticheatDir, 'anticheat-ios.js'),
    path.join(assessmentDir, 'start-timer-assessment-test.js'),
];

const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36';

function createExamSandbox() {
    const listeners = {};
    const addListener = (target) => (type, fn) => {
        (listeners[target] ||= {})[type] ||= [];
        listeners[target][type].push(fn);
    };
    const timers = [];
    const intervals = [];
    const ajaxCalls = [];
    const swalCalls = [];
    const autoSubmitCalls = [];
    const bodyChildren = [];
    const storage = new Map();
    let clock = 1_000_000;

    const appendChild = (parent) => (el) => {
        el.remove = () => {
            const i = bodyChildren.indexOf(el);
            if (i !== -1) bodyChildren.splice(i, 1);
        };
        if (parent === bodyChildren) bodyChildren.push(el);
        return el;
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
        createElement: () => ({ style: {}, setAttribute() {}, innerHTML: '' }),
        head: { appendChild() {} },
        body: { appendChild: appendChild(bodyChildren), style: {} },
    };

    const sandbox = {
        console,
        document,
        navigator: { userAgent: UA, maxTouchPoints: 0, sendBeacon: () => true },
        FormData: class {
            constructor() { this.fields = {}; }
            append(k, v) { this.fields[k] = v; }
        },
        screen: {},
        localStorage: {
            getItem: (k) => (storage.has(k) ? storage.get(k) : null),
            setItem: (k, v) => { storage.set(k, String(v)); },
            removeItem: (k) => { storage.delete(k); },
        },
        Date: { now: () => clock },
        setTimeout: (fn, ms) => { timers.push({ fn, at: clock + (ms || 0) }); return timers.length; },
        clearTimeout: () => {},
        setInterval: (fn) => { intervals.push(fn); return intervals.length; },
        clearInterval: () => {},
        Swal: {
            fire: (opts) => { swalCalls.push(opts); return { then(cb) { if (typeof cb === 'function') cb(); return this; } }; },
            close: () => {},
        },
        WebSocket: class { constructor(url) { this.url = url; } close() { this.closed = true; } },
        location: { protocol: 'https:', host: 'example.test', href: '' },
        $: () => ({ attr: () => 'csrf' }),
        // page globals normally provided by the blade + other page scripts
        role: 'student', schoolName: 'sekolah', schoolId: 1, curriculumId: 1,
        mapelId: 1, assessmentTypeId: 1, semester: 1, assessmentId: 1,
        containerFormAssessment: { length: 1 },
        getTotalExamDuration: () => 0,
        saveQuestionDuration: () => {},
        autoSubmitUnSavedQuestions: (onFinish, statusAttempt) => {
            autoSubmitCalls.push([onFinish, statusAttempt]);
        },
    };
    sandbox.$.ajax = (opts) => { ajaxCalls.push(opts); };
    sandbox.window = sandbox;
    sandbox.addEventListener = addListener('window');
    sandbox.removeEventListener = () => {};
    vm.createContext(sandbox);

    for (const file of files) {
        vm.runInContext(fs.readFileSync(file, 'utf8'), sandbox, { filename: path.basename(file) });
    }

    return {
        sandbox, document, timers, intervals, ajaxCalls, swalCalls, autoSubmitCalls, bodyChildren, storage,
        get: (expr) => vm.runInContext(expr, sandbox),
        run: (code) => vm.runInContext(code, sandbox),
        fireSocketEvent: (event) => vm.runInContext(
            `handleExamSocketEvent(${JSON.stringify(event)})`, sandbox),
        overlay: () => bodyChildren.find((el) => el.id === 'anticheat-paused-overlay') || null,
        startTimerCall: () => ajaxCalls.find((o) => /\/start-timer$/.test(o.url || '')) || null,
    };
}

// ---- 1. the handlers are global (the direct regression guard) ----
test('teacher-control handlers are top-level globals, not trapped inside startTimer', () => {
    const s = createExamSandbox();

    for (const name of ['handleExamPaused', 'handleExamResumed', 'handleExamStopped', 'clearPausedState', 'stopWaitingForTeacher']) {
        assert.equal(s.get(`typeof ${name}`), 'function', `${name} must be a global function`);
    }
});

// ---- 2. exam_paused pauses and shows the blockage ----
test('exam_paused event pauses the exam and shows the paused blockage', () => {
    const s = createExamSandbox();

    assert.doesNotThrow(() => s.fireSocketEvent({ type: 'exam_paused' }));

    assert.equal(s.get('examPaused'), true);
    assert.equal(s.get('examStopped'), false);
    assert.ok(s.overlay(), 'blockage overlay is appended to document.body');
    assert.equal(s.document.body.style.overflow, 'hidden');
    assert.equal(s.get('isWarningModalOpen'), true);
});

// ---- 3. a stopped exam never re-pauses ----
test('exam_paused is a no-op once the exam has been stopped', () => {
    const s = createExamSandbox();
    s.run('examStopped = true');

    assert.doesNotThrow(() => s.fireSocketEvent({ type: 'exam_paused' }));

    assert.equal(s.get('examPaused'), false);
    assert.equal(s.overlay(), null, 'no blockage while stopped');
});

// ---- 4. exam_resumed restarts the timer and clears the pause ----
test('exam_resumed restarts the timer and clears the pause on a running response', () => {
    const s = createExamSandbox();
    s.fireSocketEvent({ type: 'exam_paused' });
    assert.ok(s.overlay());

    const before = s.ajaxCalls.length;
    assert.doesNotThrow(() => s.fireSocketEvent({ type: 'exam_resumed' }));

    const startTimerCall = s.startTimerCall();
    assert.ok(startTimerCall, 'start-timer AJAX request is issued');
    assert.match(startTimerCall.url, /\/start-timer$/);
    assert.ok(s.ajaxCalls.length > before);

    // server says the attempt is running again
    startTimerCall.success({
        status: 'running',
        start_time: s.get('Date.now()'),
        expire_time: s.get('Date.now()') + 600_000,
    });

    assert.equal(s.get('examPaused'), false);
    assert.equal(s.get('isWarningModalOpen'), false);
    assert.equal(s.overlay(), null, 'blockage overlay is removed');
});

// ---- 5. exam_stopped finishes the exam and auto-submits ----
test('exam_stopped event finishes the exam, notifies the student and auto-submits', () => {
    const s = createExamSandbox();

    assert.doesNotThrow(() => s.fireSocketEvent({ type: 'exam_stopped' }));

    assert.equal(s.get('examStopped'), true);
    assert.equal(s.get('examFinished'), true);
    assert.ok(
        s.swalCalls.some((opts) => opts.title === 'Ujian dihentikan'),
        'student is told the exam was stopped',
    );
    assert.deepEqual(s.autoSubmitCalls, [[null, 'submitted']]);
});

// ---- 6. the unlock path still works alongside the teacher controls ----
test('unlock_resolved still dispatches without throwing', () => {
    const s = createExamSandbox();

    assert.doesNotThrow(() => s.fireSocketEvent({ type: 'unlock_resolved', attempt_id: 1, status: 'approved' }));
    assert.equal(s.get('examFinished'), false, 'nothing to resume without a blocked attempt');
});
