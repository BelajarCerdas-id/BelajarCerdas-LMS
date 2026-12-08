// Run: node --test tests/js/
// Exam browser-state behaviour: per-user scoping and purge of foreign state
// (shared lab machines), plus the server-verified expiry guard in
// start-timer-assessment-test.js. Loads the real files into a vm sandbox with
// stubbed DOM / jQuery / SweetAlert and a controllable clock and timer queue.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const dir = path.join(path.dirname(fileURLToPath(import.meta.url)), '../../public/assets/js/features/lms/student/assessment');

const examFiles = {
    core: 'anticheat/anticheat-core.js',
    timer: 'start-timer-assessment-test.js',
    perQuestion: 'start-timer-assessment-test-by-question.js',
    form: 'student-form-assessment-test.js',
};

function createStorage(initial = {}) {
    const store = new Map(Object.entries(initial));
    return {
        getItem: (k) => (store.has(k) ? store.get(k) : null),
        setItem: (k, v) => { store.set(k, String(v)); },
        removeItem: (k) => { store.delete(k); },
        key: (i) => Array.from(store.keys())[i] ?? null,
        get length() { return store.size; },
    };
}

// minimal chainable jQuery stand-in: enough for the exam files' top-level
// statements ($(...).off().on(...), $(document).ready(...)) and the runtime
// calls used by the flows under test
function jqFactory(document, containerData, onAjax) {
    const containerJq = {
        length: 1,
        data: (name) => (name in containerData ? containerData[name] : null),
        attr: () => 'csrf',
        off() { return this; },
        on() { return this; },
    };
    const generic = () => {
        const obj = {
            length: 0,
            off() { return obj; },
            on() { return obj; },
            ready() {},
            attr: () => 'csrf',
            data: () => null,
            val() { return obj; },
            text() { return obj; },
            html() { return obj; },
            hide() { return obj; },
            show() { return obj; },
            addClass() { return obj; },
            removeClass() { return obj; },
            removeProp() { return obj; },
            prop() { return obj; },
            empty() { return obj; },
            append() { return obj; },
            each() { return obj; },
            find: () => generic(),
            offAll: null,
        };
        return obj;
    };
    const docJq = { off() { return docJq; }, on() { return docJq; }, ready() {} };
    const $ = (sel) => {
        if (sel === document) return docJq;
        if (typeof sel === 'string' && sel.includes('container-assessment-test-form')) return containerJq;
        return generic();
    };
    $.ajax = (opts) => onAjax(opts);
    return $;
}

const containerData = {
    'role': 'student', 'school-name': 'sekolah', 'school-id': 1,
    'curriculum-id': 1, 'mapel-id': 1, 'assessment-type-id': 1,
    'semester': 1, 'assessment-id': 516, 'user-id': '42',
};

// timer-only sandbox: anticheat-core + start-timer (the countdown flows)
function createSandbox({ userId = '42', storage = createStorage(), clockStart = 1_000_000 } = {}) {
    const ajaxCalls = [];
    const timers = [];
    const intervals = [];
    const swalShots = [];
    const swalTitles = [];
    const timerEl = { textContent: '-' };
    let clock = clockStart;
    let submitCount = 0;

    const document = {
        getElementById: (id) => {
            if (id === 'timer-assessment-test') return timerEl;
            if (id === 'container-assessment-test-form' || id === 'container-timer-assessment-test') {
                return { getAttribute: (name) => (name === 'data-user-id' ? userId : null) };
            }
            return null;
        },
        addEventListener() {},
    };

    const sandbox = {
        console,
        document,
        navigator: { userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0' },
        localStorage: storage,
        sessionStorage: createStorage(),
        Date: { now: () => clock },
        performance: { now: () => clock },
        setTimeout: (fn, ms) => { timers.push({ fn, at: clock + (ms || 0) }); return timers.length; },
        clearTimeout: () => {},
        setInterval: (fn, ms) => { intervals.push(fn); return intervals.length; },
        clearInterval: () => {},
        Swal: {
            fire: (opts) => { swalShots.push(opts); swalTitles.push(opts && opts.title); return { then() { return this; } }; },
            close: () => {},
        },
        $: (sel) => ({ attr: () => 'csrf', length: 1 }),
        // globals normally provided by student-form-assessment-test.js
        containerFormAssessment: { length: 1 },
        role: 'student', schoolName: 'sekolah', schoolId: 1, curriculumId: 1,
        mapelId: 1, assessmentTypeId: 1, semester: 1, assessmentId: 516,
        // stubs for functions living in files not loaded here
        saveQuestionDuration: () => {},
        autoSubmitUnSavedQuestions: () => { submitCount++; },
    };
    sandbox.$.ajax = (opts) => { ajaxCalls.push(opts); };
    sandbox.window = sandbox;
    sandbox.addEventListener = () => {};
    sandbox.removeEventListener = () => {};
    vm.createContext(sandbox);

    vm.runInContext(fs.readFileSync(path.join(dir, examFiles.core), 'utf8'), sandbox, { filename: examFiles.core });
    vm.runInContext(fs.readFileSync(path.join(dir, examFiles.timer), 'utf8'), sandbox, { filename: examFiles.timer });

    const runTimers = () => { for (const t of timers.splice(0)) t.fn(); };
    const timerRequests = () => ajaxCalls.filter((c) => /start-timer$/.test(c.url));

    return {
        sandbox, storage, ajaxCalls, intervals, swalShots, swalTitles, timerEl,
        get submitCount() { return submitCount; },
        advance: (ms) => { clock += ms; },
        get clock() { return clock; },
        runTimers,
        timerRequests,
        get: (expr) => vm.runInContext(expr, sandbox),
        run: (code) => vm.runInContext(code, sandbox),
    };
}

// full exam sandbox: anticheat-core + start-timer + per-question timer +
// student-form, so autoSubmitUnSavedQuestions / the /end flow run for real
function createExamSandbox({ userId = '42', storage = createStorage(), clockStart = 1_000_000 } = {}) {
    const ajaxCalls = [];
    const timers = [];
    const intervals = [];
    const swalShots = [];
    const swalTitles = [];
    const timerEl = { textContent: '-' };
    let clock = clockStart;

    const document = {
        getElementById: (id) => {
            if (id === 'timer-assessment-test') return timerEl;
            if (id === 'container-assessment-test-form' || id === 'container-timer-assessment-test') {
                return { getAttribute: (name) => (name === 'data-user-id' ? userId : null) };
            }
            return null;
        },
        querySelector: () => null,
        addEventListener() {},
    };

    const sandbox = {
        console,
        document,
        navigator: { userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0' },
        localStorage: storage,
        sessionStorage: createStorage(),
        Date: { now: () => clock },
        performance: { now: () => clock },
        setTimeout: (fn, ms) => { timers.push({ fn, at: clock + (ms || 0) }); return timers.length; },
        clearTimeout: () => {},
        setInterval: (fn, ms) => { intervals.push(fn); return intervals.length; },
        clearInterval: () => {},
        Swal: {
            fire: (opts) => { swalShots.push(opts); swalTitles.push(opts && opts.title); return { then() { return this; } }; },
            close: () => {},
        },
        location: { protocol: 'https:', host: 'example.test', href: '' },
        history: { pushState() {}, go() {} },
    };
    sandbox.$ = jqFactory(document, containerData, (opts) => { ajaxCalls.push(opts); });
    sandbox.window = sandbox;
    sandbox.addEventListener = () => {};
    sandbox.removeEventListener = () => {};
    vm.createContext(sandbox);

    for (const key of ['core', 'timer', 'perQuestion', 'form']) {
        vm.runInContext(fs.readFileSync(path.join(dir, examFiles[key]), 'utf8'), sandbox, { filename: examFiles[key] });
    }

    const runTimers = () => { for (const t of timers.splice(0)) t.fn(); };
    const timerRequests = () => ajaxCalls.filter((c) => /start-timer$/.test(c.url));
    const endRequests = () => ajaxCalls.filter((c) => /\/end$/.test(c.url));

    return {
        sandbox, storage, ajaxCalls, intervals, swalShots, swalTitles, timerEl,
        advance: (ms) => { clock += ms; },
        get clock() { return clock; },
        runTimers, timerRequests, endRequests,
        get: (expr) => vm.runInContext(expr, sandbox),
        run: (code) => vm.runInContext(code, sandbox),
    };
}

test('purgeForeignExamState removes legacy and other-user exam keys, keeps the current user\'s', () => {
    const s = createSandbox({ userId: '42' });
    Object.assign(s.storage, {});
    const seed = {
        // legacy (pre-scoping) keys — the "switch ID" contamination
        'timer_assessment_test_start_516': '1000',
        'timer_assessment_test_expire_516': '2000',
        'assessment_516_all_answered': '1',
        'duration_9': '5',
        // another student on the same machine
        'timer_assessment_test_start_516_u7': '3000',
        'timer_assessment_test_expire_516_u7': '4000',
        'assessment_516_all_answered_u7': '1',
        'duration_9_u7': '6',
        'timer_assessment_test_start_517_u7': '5000',
        // the current user's own state — must survive
        'timer_assessment_test_start_516_u42': '6000',
        'timer_assessment_test_expire_516_u42': '7000',
        'assessment_516_all_answered_u42': '1',
        'duration_9_u42': '7',
        // unrelated keys must never be touched
        'bc_sidebar_width': '280',
        'app_client_cache_version': '3',
    };
    for (const [k, v] of Object.entries(seed)) s.storage.setItem(k, v);

    s.run('purgeForeignExamState()');

    for (const k of Object.keys(seed)) {
        const expected = k.includes('_u42') || !/_u\d|timer_assessment|all_answered|^duration_/.test(k)
            ? seed[k] : null;
        assert.equal(s.storage.getItem(k), expected, `key ${k}`);
    }
});

test('exam state keys are written scoped to the current user', () => {
    const s = createSandbox({ userId: '42' });
    const expire = s.clock + 90 * 60 * 1000;
    s.run('startTimer()');

    s.timerRequests()[0].success({ status: 'success', start_time: s.clock, expire_time: expire, duration: 90 });

    assert.equal(s.storage.getItem('timer_assessment_test_start_516_u42'), String(s.clock));
    assert.equal(s.storage.getItem('timer_assessment_test_expire_516_u42'), String(expire));
    assert.equal(s.storage.getItem('timer_assessment_test_start_516'), null, 'no unscoped key written');
    assert.equal(s.swalTitles.length, 0, 'no modal when time remains');
});

test('countdown hitting zero does not auto-submit while the server says time remains', () => {
    const s = createSandbox();
    const expire = s.clock + 90 * 60 * 1000;

    s.run('startTimer()');
    s.timerRequests()[0].success({ status: 'success', start_time: s.clock, expire_time: expire, duration: 90 });
    const countdown = s.intervals.at(-1);
    assert.ok(countdown, 'countdown registered');

    // the lab machine clock runs 60 minutes fast; the countdown drains
    // while the server still has half the exam left
    s.advance(60 * 60 * 1000);
    // the form fetch anchors the client clock to the server mid-exam
    s.run(`setExamClockOffset(${s.clock - 60 * 60 * 1000}, ${s.clock})`);
    for (let i = 0; i < 5401; i++) countdown();

    assert.ok(s.swalTitles.includes('Memeriksa sisa waktu'), 'visible verification modal');
    s.timerRequests()[1].success({ status: 'success', start_time: s.clock - 60 * 60 * 1000, expire_time: expire, duration: 90 });

    assert.equal(s.submitCount, 0, 'no auto-submit while the server says time remains');
    assert.notEqual(s.timerEl.textContent, 'Waktu Habis');
    assert.equal(s.get('examFinished'), false);
    assert.ok(s.intervals.at(-1), 'countdown resynced to the server expire');
    assert.equal(s.get('verifyingExpiry'), false);
    assert.equal(s.get('isWarningModalOpen'), false, 'verification modal closed');
});

test('an unanchored clock never ends the exam off local state alone (grace pulse)', () => {
    const s = createSandbox();

    // expire already past on the client, server still within its
    // 1-minute admit grace, and no server clock anchor yet
    s.run('startTimer()');
    const expire = s.clock - 30 * 1000;
    s.timerRequests()[0].success({ status: 'success', start_time: s.clock - 60 * 1000, expire_time: expire, duration: 90 });

    s.timerRequests()[1].success({ status: 'success', start_time: s.clock - 60 * 1000, expire_time: expire, duration: 90 });

    assert.equal(s.submitCount, 0, 'no auto-submit without a server confirmation');
    assert.notEqual(s.timerEl.textContent, 'Waktu Habis');
    assert.ok(s.intervals.at(-1), 'grace pulse re-checks instead of submitting');
});

test('auto-submit still fires when the server confirms real expiry', () => {
    const s = createSandbox();
    const expire = s.clock + 60 * 1000;

    s.run(`setExamClockOffset(${s.clock}, ${s.clock})`); // trusted clock
    s.run('startTimer()');
    s.timerRequests()[0].success({ status: 'success', start_time: s.clock, expire_time: expire, duration: 1 });
    const countdown = s.intervals.at(-1);

    for (let i = 0; i < 61; i++) countdown();

    // the re-check: the server itself reports the assessment as expired
    s.timerRequests()[1].error({ status: 422, responseJSON: { status: 'expired', message: 'Assessment sudah berakhir.' } });

    assert.equal(s.submitCount, 1, 'auto-submit fires on confirmed expiry');
    assert.equal(s.get('examFinished'), true);
    assert.equal(s.timerEl.textContent, 'Waktu Habis');
    assert.ok(s.swalTitles.includes('Oops...'), 'the "Waktu Habis" modal is shown');
    assert.equal(s.storage.getItem('timer_assessment_test_start_516_u42'), null, 'timer state cleaned');
    assert.equal(s.storage.getItem('timer_assessment_test_expire_516_u42'), null);
});

test('a trusted server-anchored clock past a fresh server expire finishes immediately', () => {
    const s = createSandbox();
    const expire = s.clock - 30 * 1000;

    s.run(`setExamClockOffset(${s.clock}, ${s.clock})`);
    s.run('startTimer()');
    s.timerRequests()[0].success({ status: 'success', start_time: s.clock - 60 * 1000, expire_time: expire, duration: 90 });

    assert.equal(s.submitCount, 1, 'real expiry at open still auto-submits');
    assert.equal(s.timerEl.textContent, 'Waktu Habis');
    assert.equal(s.timerRequests().length, 1, 'no extra roundtrip needed when the clock is trusted');
});

test('when the server is unreachable the fail-safe still submits after retries', () => {
    const s = createSandbox();

    s.run('startTimer()');
    const expire = s.clock - 30 * 1000;
    s.timerRequests()[0].success({ status: 'success', start_time: s.clock - 60 * 1000, expire_time: expire, duration: 90 });

    // six failed verification attempts (~15s) then the fail-safe fires
    for (let i = 0; i < 6; i++) {
        s.timerRequests().at(-1).error({ status: 0 });
        s.runTimers();
    }

    assert.equal(s.submitCount, 1, 'answers are sent even when the server cannot confirm');
    assert.equal(s.timerEl.textContent, 'Waktu Habis');
});

// ---- /end 422 still_running: the server refused a premature timeout claim ----

test('/end 422 still_running resumes the exam instead of retrying or finishing', () => {
    const s = createExamSandbox();
    s.run('window.__endFinished = 0');

    s.run('autoSubmitUnSavedQuestions(function () { window.__endFinished++; }, "timeout", 0)');
    s.runTimers(); // jitterMs 0 → the /end POST goes out immediately

    assert.equal(s.endRequests().length, 1);
    assert.equal(s.get('examFinished'), true, 'locally finished while the claim is in flight');

    s.endRequests()[0].error({
        status: 422,
        responseJSON: {
            status: 'still_running',
            message: 'Waktu ujian masih berjalan menurut jam server. Ujian dilanjutkan.',
            expire_time: s.clock + 30 * 60 * 1000,
            remaining_seconds: 1800,
        },
    });

    assert.equal(s.get('examFinished'), false, 'exam is live again');
    assert.equal(s.get('isWarningModalOpen'), false);
    assert.ok(s.swalTitles.includes('Waktu belum habis — ujian dilanjutkan.'), 'short toast shown');
    assert.equal(s.endRequests().length, 1, 'no /end retry loop');
    assert.equal(s.run('window.__endFinished'), 0, 'onFinish not called — the exam continues');
    assert.notEqual(s.get('heartbeatInterval'), null, 'heartbeat resumed');
    assert.notEqual(s.timerEl.textContent, 'Waktu Habis');

    // the countdown resyncs from the server (fresh expire + clock anchor)
    const resync = s.timerRequests().at(-1);
    assert.ok(resync, 'start-timer resync requested');
    resync.success({
        status: 'success', start_time: s.clock, expire_time: s.clock + 30 * 60 * 1000,
        duration: 90, user_id: 42, server_now_ms: s.clock,
    });
    assert.ok(s.intervals.length > 0, 'countdown running again');
    assert.equal(s.storage.getItem('timer_assessment_test_start_516_u42'), String(s.clock));
    assert.equal(s.get('examFinished'), false);
});

test('/end success still finishes the exam and reports onFinish', () => {
    const s = createExamSandbox();
    s.run('window.__endFinished = 0');

    s.run('autoSubmitUnSavedQuestions(function () { window.__endFinished++; }, "timeout", 0)');
    s.runTimers();
    s.endRequests()[0].success({ status: 'success' });

    assert.equal(s.run('window.__endFinished'), 1);
    assert.equal(s.get('examFinished'), true, 'real expiry is untouched');
});

test('/end network failure still retries before giving up', () => {
    const s = createExamSandbox();

    s.run('autoSubmitUnSavedQuestions(null, "timeout", 0)');
    s.runTimers();

    for (let i = 0; i < 3; i++) {
        s.endRequests().at(-1).error({ status: 0 });
        s.runTimers();
    }

    assert.equal(s.endRequests().length, 3, 'three attempts, then the give-up modal');
    assert.ok(s.swalTitles.includes('Jawaban Belum Terkirim'));
    assert.equal(s.get('examFinished'), true);
});

// ---- pre-start window: stay on the page, poll, never redirect ----

test('a not_started exam keeps the student on the page with a dismissible dialog and a 10s poll', () => {
    const s = createSandbox();

    s.run('startTimer()');
    s.timerRequests()[0].error({ status: 422, responseJSON: { status: 'not_started', message: 'Assessment belum dimulai.' } });

    const modal = s.swalShots.find((o) => o.title === 'Assessment Belum Dimulai');
    assert.ok(modal, 'pre-start dialog shown');
    assert.equal(modal.allowOutsideClick, true, 'dismissible');
    assert.equal(modal.allowEscapeKey, true);
    assert.ok(s.intervals.length > 0, '10s poll registered');

    // still not started: keep waiting silently, no dialog spam
    s.intervals.at(-1)();
    s.ajaxCalls.find((c) => /check-assessment-status/.test(c.url)).success({ status: 'not_started' });
    assert.equal(s.swalShots.filter((o) => o.title === 'Assessment Belum Dimulai').length, 1);

    // the window opens: hand off to the normal start flow (student-form is
    // not loaded in this sandbox, so the fallback drives the countdown)
    s.intervals.at(-1)();
    s.ajaxCalls.filter((c) => /check-assessment-status/.test(c.url)).at(-1).success({ status: 'active' });
    const resync = s.timerRequests().at(-1);
    assert.ok(resync, 'the start flow takes over');
    resync.success({
        status: 'success', start_time: s.clock, expire_time: s.clock + 90 * 60 * 1000,
        duration: 90, user_id: 42, server_now_ms: s.clock,
    });

    assert.ok(s.intervals.length > 0, 'countdown running');
    assert.equal(s.get('examFinished'), false);
    assert.equal(s.get('isWarningModalOpen'), false, 'pre-start dialog closed');
});

test('a 403 not_eligible explains why and never starts the retry loop', () => {
    const s = createSandbox();

    s.run('startTimer()');
    s.timerRequests()[0].error({
        status: 403,
        responseJSON: { status: 'not_eligible', message: 'Kamu sudah mengerjakan assessment utama.' },
    });

    const modals = s.swalShots.filter((o) => o.title === 'Tidak bisa mengikuti assessment ini');
    assert.equal(modals.length, 1, 'exactly one ineligibility modal');
    assert.equal(modals[0].text, 'Kamu sudah mengerjakan assessment utama.', 'the server message is shown');
    assert.equal(s.swalShots.length, 1, 'no other dialog');
    assert.equal(s.get('isWarningModalOpen'), true);
    assert.equal(s.intervals.length, 0, 'no countdown started');

    // drain any queued timer: a retry would issue another start-timer request
    s.runTimers();
    assert.equal(s.timerRequests().length, 1, 'no retry scheduled after a 403');
});

test('a pre-start poll that reports expired stops waiting without redirecting', () => {
    const s = createSandbox();

    s.run('startTimer()');
    s.timerRequests()[0].error({ status: 422, responseJSON: { status: 'not_started', message: 'Assessment belum dimulai.' } });
    s.intervals.at(-1)();
    s.ajaxCalls.find((c) => /check-assessment-status/.test(c.url)).success({ status: 'expired' });

    assert.ok(s.swalShots.some((o) => o.title === 'Assessment Telah Berakhir'));
    assert.equal(s.get('isWarningModalOpen'), true);

    // the poll stopped: firing the interval again issues no new request
    const checks = s.ajaxCalls.filter((c) => /check-assessment-status/.test(c.url)).length;
    s.intervals.at(-1)();
    assert.equal(s.ajaxCalls.filter((c) => /check-assessment-status/.test(c.url)).length, checks);
});

// ---- pre-attempt form: the server withholds questions until an attempt exists ----

function emptyFormResponse(status) {
    return {
        status,
        data: [],
        questionsAnswer: {},
        schoolAssessment: {},
        start_date_iso: null,
        end_date_iso: null,
        timezone: 'Asia/Jakarta',
        assessment_title: 'UH 1',
        semester: 1,
        resultTestHref: '/result',
    };
}

test('an empty active form asks the student to start and never marks the exam finished', () => {
    const s = createExamSandbox();
    assert.equal(s.get('examStarted'), false);

    const response = emptyFormResponse('active');
    s.run('renderAssessmentFormContent(0, ' + JSON.stringify(response) + ')');

    assert.ok(s.swalTitles.includes('Konfirmasi Mulai Assessment'), 'start confirmation is shown');
    assert.equal(s.get('examFinished'), false, 'a pre-start empty render must not finish the exam');
});

test('an empty not_started form never marks the exam finished and does not prompt to start', () => {
    const s = createExamSandbox();

    const response = emptyFormResponse('not_started');
    s.run('renderAssessmentFormContent(0, ' + JSON.stringify(response) + ')');

    assert.equal(s.get('examFinished'), false, 'a closed window must not finish the exam');
    assert.ok(!s.swalTitles.includes('Konfirmasi Mulai Assessment'), 'no start prompt before the window opens');
});

test('a non-empty active render never resurrects a finished (stopped/timed-out) exam', () => {
    const s = createExamSandbox();
    s.run('examFinished = true; examStarted = true;');

    const response = emptyFormResponse('active');
    response.data = [{
        id: 900,
        question_weight: 10,
        lms_question_bank: {
            tipe_soal: 'pg',
            mapel: { mata_pelajaran: 'Matematika' },
            questions: '<p>Soal?</p>',
            header_item: '',
            explanation: '',
            lms_question_option: [
                { options_key: 'A', options_value: 'Opsi A' },
                { options_key: 'B', options_value: 'Opsi B' },
            ],
        },
    }];
    s.run('renderAssessmentFormContent(0, ' + JSON.stringify(response) + ')');

    assert.equal(s.get('examFinished'), true, 'a finished exam must stay finished on a late form response');
});

test('a locked form response explains why, redirects to the assessment list and renders nothing', () => {
    const s = createExamSandbox();
    const shots = [];
    // the default stub swallows .then(); this case needs the redirect callback
    s.sandbox.Swal.fire = (opts) => {
        shots.push(opts);
        return { then(cb) { if (typeof cb === 'function') cb(); return this; } };
    };

    s.run('renderAssessmentFormContent(0, ' + JSON.stringify({
        data: [],
        questionsAnswer: [],
        schoolAssessment: {},
        locked: true,
        message: 'Kamu sudah mengerjakan assessment utama.',
    }) + ')');

    assert.equal(shots.length, 1, 'exactly one modal');
    assert.equal(shots[0].title, 'Tidak bisa mengikuti assessment ini');
    assert.equal(shots[0].text, 'Kamu sudah mengerjakan assessment utama.', 'the server reason is shown');
    assert.equal(
        s.sandbox.location.href,
        '/lms/student/sekolah/1/curriculum/1/subject/1/learning/assessment/1',
        'redirects to the assessment list',
    );
    assert.equal(s.run('questions.length'), 0, 'no question assigned from the empty data');
    assert.equal(s.run('typeof window.assessmentAnswerGuard'), 'undefined', 'the render exits before setup');
});

// ---- review gates: the server strips correctness fields until an attempt is released ----

function attemptedFormResponse(extra = {}) {
    const response = emptyFormResponse('active');
    response.user = { student_profile: { nama_lengkap: 'Siswa' } };
    response.attempt = { status: 'in_progress' };
    response.schoolAssessment = { show_answer: true, show_score: true, assessment_category: 'uh' };
    response.data = [{
        id: 900,
        question_weight: 10,
        lms_question_bank: {
            tipe_soal: 'pg',
            mapel: { mata_pelajaran: 'Matematika' },
            questions: '<p>Soal?</p>',
            header_item: '',
            lms_question_option: [
                { options_key: 'A', options_value: 'Opsi A' },
                { options_key: 'B', options_value: 'Opsi B' },
            ],
        },
    }];
    // live payload: is_correct / question_score / explanation are absent
    response.questionsAnswer = { 900: { status_answer: 'submitted', answer_value: 'A' } };
    return Object.assign(response, extra);
}

function renderCapturingForm(s, response) {
    const captured = [];
    const base = s.sandbox.$;
    const wrapper = (sel) => {
        const obj = base(sel);
        if (sel === '#form-assessment-test') {
            obj.append = (html) => { captured.push(String(html)); return obj; };
        }
        return obj;
    };
    wrapper.ajax = base.ajax;
    wrapper.fn = base.fn;
    s.sandbox.$ = wrapper;
    s.run('examStarted = true;');
    s.run('renderAssessmentFormContent(0, ' + JSON.stringify(response) + ')');
    return captured.join('\n');
}

test('a live attempt with show_answer never renders the review UI before answers are released', () => {
    const s = createExamSandbox();
    const html = renderCapturingForm(s, attemptedFormResponse({ answers_released: false }));

    assert.ok(html.length > 0, 'the form was rendered');
    assert.ok(!html.includes('Lihat Pembahasan'), 'no explanation button while answers are withheld');
    assert.ok(html.includes('Jawaban Benar/Salah'), 'the placeholder button stays');
    assert.ok(!html.includes('>Jawaban Salah</button>'), 'no wrong button from undefined is_correct');
    assert.ok(!html.includes('text-red-600'), 'no wrong badge on the question number');
    assert.ok(!html.includes('bg-red-200'), 'no wrong option badge');
});

test('the same render shows the review UI once the server releases the answers', () => {
    const s = createExamSandbox();
    const response = attemptedFormResponse({ answers_released: true });
    response.questionsAnswer = { 900: { status_answer: 'submitted', answer_value: 'A', is_correct: true, question_score: 10 } };
    const html = renderCapturingForm(s, response);

    assert.ok(html.includes('Lihat Pembahasan'), 'explanation button appears after release');
    assert.ok(html.includes('Jawaban Benar</button>'), 'correct button appears after release');
});

// a single-question form whose answer is already submitted (so isAllAnswered is true)
function singleQuestionResponse(question, answer, released) {
    const response = emptyFormResponse('active');
    response.user = { student_profile: { nama_lengkap: 'Siswa' } };
    response.attempt = { status: 'in_progress' };
    response.schoolAssessment = { show_answer: true, show_score: true, assessment_category: 'uh' };
    response.answers_released = released;
    response.data = [question];
    response.questionsAnswer = { [question.id]: answer };
    return response;
}

const essayQuestion = {
    id: 901,
    question_weight: 10,
    lms_question_bank: {
        tipe_soal: 'essay',
        mapel: { mata_pelajaran: 'Bahasa Indonesia' },
        questions: '<p>Jelaskan!</p>',
        header_item: '',
    },
};

const pgKompleksQuestion = {
    id: 902,
    question_weight: 10,
    lms_question_bank: {
        tipe_soal: 'pg_kompleks',
        mapel: { mata_pelajaran: 'IPA' },
        questions: '<p>Pilih pernyataan yang benar?</p>',
        header_item: 'Pernyataan',
        lms_question_option: [
            { options_key: 'CAT1', options_value: 'Benar', extra_data: { side: 'category' } },
            { options_key: 'CAT2', options_value: 'Salah', extra_data: { side: 'category' } },
            { options_key: 'ITEM1', options_value: 'Air mendidih pada 100C', extra_data: { side: 'item', answer: 'CAT1' } },
        ],
    },
};

function assertNoReviewBanners(html) {
    assert.ok(!html.includes('Mode Review Aktif'), 'no review-only banner while live');
    assert.ok(!html.includes('Nilai Telah Dirilis'), 'no score-released banner while live');
    assert.ok(!html.includes('Hasil Telah Dipublikasikan'), 'no published banner while live');
}

test('a live essay attempt withholds the teacher feedback and the status banners', () => {
    const s = createExamSandbox();
    // the client must not trust a teacher_feedback that slipped through: gate on answers_released
    const html = renderCapturingForm(s, singleQuestionResponse(
        essayQuestion,
        { status_answer: 'submitted', answer_value: 'Jawaban saya', teacher_feedback: 'Bagus sekali' },
        false,
    ));

    assert.ok(html.includes('Jelaskan!'), 'the question itself still renders');
    assert.ok(!html.includes('Teacher Feedback'), 'teacher feedback stays hidden while the attempt is live');
    assert.ok(!html.includes('Bagus sekali'), 'the feedback text never reaches the DOM');
    assertNoReviewBanners(html);
});

test('a live PG Kompleks attempt shows no review legend and keeps the inputs editable', () => {
    const s = createExamSandbox();
    const html = renderCapturingForm(s, singleQuestionResponse(
        pgKompleksQuestion,
        { status_answer: 'submitted', answer_value: { ITEM1: 'CAT2' } },
        false,
    ));

    assert.ok(html.includes('Air mendidih pada 100C'), 'the matrix still renders');
    assert.ok(!html.includes('Jawabanmu'), 'no per-cell answer badge while live');
    assert.ok(!html.includes('bg-red-100'), 'no wrong cell shading while live');
    assert.ok(!html.includes('Jawaban Salah'), 'no review legend while live');
    assert.ok(!html.includes('onclick="return false"'), 'inputs are not forced read-only by the review path');
    assertNoReviewBanners(html);
});

test('the same live card renders feedback, review marks and a banner once answers are released', () => {
    const essay = createExamSandbox();
    const essayHtml = renderCapturingForm(essay, singleQuestionResponse(
        essayQuestion,
        { status_answer: 'submitted', answer_value: 'Jawaban saya', teacher_feedback: 'Bagus sekali', question_score: 8 },
        true,
    ));
    assert.ok(essayHtml.includes('Teacher Feedback'), 'teacher feedback appears after release');
    assert.ok(essayHtml.includes('Bagus sekali'));
    assert.ok(essayHtml.includes('Hasil Telah Dipublikasikan'), 'published banner appears after release');

    const kompleks = createExamSandbox();
    const kompleksHtml = renderCapturingForm(kompleks, singleQuestionResponse(
        pgKompleksQuestion,
        { status_answer: 'submitted', answer_value: { ITEM1: 'CAT2' } },
        true,
    ));
    assert.ok(kompleksHtml.includes('Jawabanmu'), 'answer badge appears after release');
    assert.ok(kompleksHtml.includes('onclick="return false"'), 'review path freezes the inputs');
});

test('a forced form fetch that arrives mid-flight is queued, not stacked', () => {
    const s = createExamSandbox();
    const formUrls = () => s.ajaxCalls.filter((c) => /\/form\//.test(c.url));

    s.run('studentFormAssessment(0)');
    assert.equal(formUrls().length, 1, 'first fetch issued');

    // start-timer's forced fetch arrives while the first GET is still open
    s.run('studentFormAssessment(0, true)');
    assert.equal(formUrls().length, 1, 'no duplicate request while one is in flight');

    // the first response lands: the queued forced fetch runs afterwards
    formUrls()[0].success(emptyFormResponse('not_started'));
    assert.equal(formUrls().length, 2, 'queued forced fetch fires after the first settles');
    assert.match(formUrls()[1].url, /force_refresh=1/, 'the queued fetch is a forced refresh');
});

test('a forced form fetch queued behind a failed GET still runs', () => {
    const s = createExamSandbox();
    const formUrls = () => s.ajaxCalls.filter((c) => /\/form\//.test(c.url));

    s.run('studentFormAssessment(0)');
    assert.equal(formUrls().length, 1, 'first fetch issued');

    s.run('studentFormAssessment(0, true)');
    assert.equal(formUrls().length, 1, 'forced fetch queued while one is in flight');

    // the first GET fails: the queued forced fetch must still drain
    formUrls()[0].error({ status: 0 });
    assert.equal(formUrls().length, 2, 'queued forced fetch fires after the error');
    assert.match(formUrls()[1].url, /force_refresh=1/, 'the drained fetch is a forced refresh');
});

// ---- cache-flush preserver (components/script.blade.php) ----

test('the cache-flush preserver keeps only the current user\'s exam keys', () => {
    const blade = fs.readFileSync(
        path.join(path.dirname(fileURLToPath(import.meta.url)), '../../resources/views/components/script.blade.php'),
        'utf8');
    const match = blade.match(/bcExamKeysToPreserve:start[^\n]*\n([\s\S]*?)bcExamKeysToPreserve:end/);
    assert.ok(match, 'the preserver function is inlined in the blade');

    const ctx = {};
    vm.createContext(ctx);
    vm.runInContext(match[1], ctx);
    const preserve = vm.runInContext('bcExamKeysToPreserve', ctx);

    const seed = {
        // current user's exam state — preserved
        'timer_assessment_test_start_516_u42': '6000',
        'timer_assessment_test_expire_516_u42': '7000',
        'duration_9_u42': '7',
        'assessment_516_all_answered_u42': '1',
        // UI key — preserved
        'bc_sidebar_width': '280',
        // legacy and other-user exam state — purged by the flush
        'timer_assessment_test_start_516': '1000',
        'timer_assessment_test_expire_516_u7': '4000',
        'duration_9': '5',
        'duration_9_u7': '6',
        'assessment_516_all_answered': '1',
        'assessment_516_all_answered_u7': '1',
        // re-set by the blade after the flush anyway
        'app_client_cache_version': '3',
    };
    const kept = preserve(createStorage(seed), '42');

    for (const [k, v] of Object.entries(seed)) {
        const expectKept = k.endsWith('_u42') || k === 'bc_sidebar_width';
        assert.equal(k in kept, expectKept, `key ${k}`);
        if (expectKept) assert.equal(kept[k], v);
    }

    // not logged in (login page): only the UI key survives, never exam state
    const anon = preserve(createStorage(seed), '');
    assert.deepEqual(Object.keys(anon), ['bc_sidebar_width']);
});
