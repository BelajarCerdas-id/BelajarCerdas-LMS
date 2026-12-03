// ============================================================
//  ANTI-CHEAT CORE (all platforms)
//  - Single source of shared state (declared here ONCE as `var`
//    so start-timer-assessment-test.js and
//    student-form-assessment-test.js keep working unchanged)
//  - Server API client, strike reporting, heartbeat, status poll
//  - Warning/blocked UI, fullscreen helpers
//  - Content protection (copy/paste/right-click/selection)
//  Platform-specific detection lives in:
//    anticheat-desktop.js  (Windows / macOS / Linux desktop browsers)
//    anticheat-mobile.js   (Android & other non-iOS mobile)
//    anticheat-ios.js      (iPhone / iPad / WKWebView)
// ============================================================

// ---- shared state (do not redeclare in other files) ----
var examFinished = false;
var finalExamDuration = 0;
var isPageReloading = false;
var attemptStatusChecked = false;
var lastCheatReport = 0;
var lastWarningReport = 0;
var antiCheatCooldown = true;
var isWarningModalOpen = false;
var antiCheatInitialized = false;
var heartbeatInterval = null;
// The 1 s tick still reconciles focus, wake lock and overlay, but the server POST runs every 30 s:
// a missed beat is caught by its debounce/report path, not by flooding the endpoint.
var heartbeatTicks = 0;
var HEARTBEAT_POST_EVERY = 30;
var fullscreenRequestInFlight = false;
var fullscreenUnavailable = false;
var examPaused = false;
var examStopped = false;
var devtoolsTimer = null;

// ---- exam browser state is scoped per user ----
// Lab machines are shared between students. State keyed only by
// assessment/question id lets the next login inherit a previous
// student's timer, completion flag or durations. The exam blades expose
// the authenticated user id via data-user-id; every persisted exam key
// is suffixed with it and foreign/legacy keys are purged on page open.
var EXAM_USER_ID = '';
(function readExamUserId() {
    try {
        var el = document.getElementById('container-assessment-test-form')
            || document.getElementById('container-timer-assessment-test');
        if (el && el.getAttribute) {
            var raw = el.getAttribute('data-user-id');
            if (raw !== null && raw !== undefined && String(raw) !== '') EXAM_USER_ID = String(raw);
        }
    } catch (e) {}
})();

function examStateKey(base) {
    return EXAM_USER_ID ? base + '_u' + EXAM_USER_ID : base;
}
function examStartKey() {
    return examStateKey('timer_assessment_test_start_' + assessmentId);
}
function examExpireKey() {
    return examStateKey('timer_assessment_test_expire_' + assessmentId);
}
function examCompletedKey() {
    return examStateKey('assessment_' + assessmentId + '_all_answered');
}
function examDurationKey(questionId) {
    return examStateKey('duration_' + questionId);
}

// true when the key holds exam state belonging to another user (or to the
// pre-scoping legacy format) that must not leak into this session
function isForeignExamStateKey(key) {
    if (!EXAM_USER_ID) return false;
    var isExamState =
        /^timer_assessment_test_(start|expire)_\d+/.test(key) ||
        /^assessment_\d+_all_answered/.test(key) ||
        /^duration_\d+/.test(key);
    if (!isExamState) return false;
    var match = /_u(.+)$/.exec(key);
    return !match || match[1] !== EXAM_USER_ID;
}

function purgeForeignExamState() {
    try {
        var doomed = [];
        for (var i = 0; i < localStorage.length; i++) {
            var key = localStorage.key(i);
            if (key && isForeignExamStateKey(key)) doomed.push(key);
        }
        doomed.forEach(function (key) { localStorage.removeItem(key); });
    } catch (e) {}
}

// ---- server clock anchor ----
// Lab machine clocks can be minutes (or more) off, which used to shorten
// real exams: remaining time was always computed as server expire minus a
// possibly skewed Date.now(). Anchor the client to the server clock
// (form response server_now_iso, or start-timer server_now_ms) and use
// the corrected "now" for every expiry decision.
var examClockOffsetMs = null;

function setExamClockOffset(serverNowMs, clientNowMs) {
    if (typeof serverNowMs !== 'number' || !isFinite(serverNowMs)) return;
    examClockOffsetMs = serverNowMs - (typeof clientNowMs === 'number' ? clientNowMs : Date.now());
}
function examClockTrusted() {
    return typeof examClockOffsetMs === 'number';
}
function serverNowMs() {
    return Date.now() + (examClockOffsetMs || 0);
}
// accepts a server response carrying server_now_ms (epoch ms) or
// server_now_iso (ISO 8601) and anchors the clock to it
function applyExamServerClock(response) {
    if (!response) return;
    if (typeof response.server_now_ms === 'number') {
        return setExamClockOffset(response.server_now_ms, Date.now());
    }
    if (response.server_now_iso) {
        var parsed = Date.parse(response.server_now_iso);
        if (!isNaN(parsed)) setExamClockOffset(parsed, Date.now());
    }
}

window.isSelectingFile = false;

window.setSelectingFile = function (active) {
    window.isSelectingFile = !!active;
    if (!active) {
        antiCheatCooldown = true;
        setTimeout(function () {
            antiCheatCooldown = false;
        }, 1500);
    }
};

// ---- platform registry (platform files push their init here) ----
window.AntiCheatPlatforms = window.AntiCheatPlatforms || [];

// ---- guard helper: single source of truth for skip conditions ----
function shouldSkipAntiCheat() {
    return examFinished || examPaused || isPageReloading || antiCheatCooldown || isWarningModalOpen || window.isSelectingFile;
}

// clipboard guard activity: blocking and reverting must NOT depend on the
// report cooldown or an open warning modal (the report layer applies its own
// debounce). A cooldown caused by an earlier strike must never leave pasted
// text sitting in the answer.
function clipboardGuardActive() {
    return !examFinished && !examPaused && !isPageReloading && !window.isSelectingFile;
}

// ---- fullscreen helpers (standard + webkit) ----
// iPhone/iPad report fullscreenEnabled=true but refuse documentElement fullscreen,
// so treat them as "no fullscreen" (no overlay, no fullscreen modal).
// fullscreenUnavailable: a real user click on the overlay was refused by the browser.
function isFullscreenSupported() {
    if (fullscreenUnavailable || antiCheatIsIOS()) return false;
    return !!(
        document.fullscreenEnabled ||
        document.webkitFullscreenEnabled
    );
}

function getFullscreenElement() {
    return document.fullscreenElement || document.webkitFullscreenElement || null;
}

// resolves false only when the browser refused the request (callers that need to know: overlay button)
function enterFullscreen() {
    if (!isFullscreenSupported()) {
        antiCheatCooldown = false;
        return Promise.resolve(true);
    }

    // Browsers reject requestFullscreen while a transition is already in
    // progress (rapid exit->re-enter cycles); guard so requests don't pile up.
    if (getFullscreenElement() || fullscreenRequestInFlight) {
        return Promise.resolve(true);
    }

    const el = document.documentElement;
    const settle = function () { fullscreenRequestInFlight = false; };
    const refused = function () { settle(); return false; };
    try {
        fullscreenRequestInFlight = true;
        // hard reset in case the promise never settles (some WebKit versions)
        setTimeout(settle, 800);
        if (el.requestFullscreen) {
            return el.requestFullscreen().then(function () { settle(); return true; }, refused);
        } else if (el.webkitRequestFullscreen) {
            const p = el.webkitRequestFullscreen();
            if (p && typeof p.then === 'function') {
                return p.then(function () { settle(); return true; }, refused);
            }
            setTimeout(settle, 300);
            return Promise.resolve(true);
        }
        settle();
        return Promise.resolve(false);
    } catch (e) {
        // user-policy rejection thrown synchronously
        return Promise.resolve(refused());
    }
}

// ---- endpoint helper ----
function antiCheatUrl(suffix) {
    return `/lms/${role}/${schoolName}/${schoolId}/curriculum/${curriculumId}/subject/${mapelId}/learning/assessment/${assessmentTypeId}/semester/${semester}/form/${assessmentId}/${suffix}`;
}

// ---- strike UI (shared by all reporters) ----
// reason is optional: the heartbeat path calls this without one and keeps
// the generic "left the exam page" text. Paste detection gets its own copy
// because offering "Masuk Fullscreen" after a paste makes no sense.
function showStrikeWarning(res, reason) {
    isWarningModalOpen = true;
    const maxCount = res.max_count || 5;
    const isClipboard = reason === 'clipboard_paste' || reason === 'clipboard_bulk_insert';
    Swal.fire({
        icon: 'warning',
        title: isClipboard ? 'Teks tempel terdeteksi' : 'Peringatan!',
        text: isClipboard
            ? `Menempel teks ke jawaban tidak diperbolehkan. Pelanggaran (${res.count}/${maxCount})`
            : `Kamu terdeteksi meninggalkan halaman ujian, batas kesempatan (${res.count}/${maxCount})`,
        allowOutsideClick: false,
        allowEscapeKey: false,
        confirmButtonText: isClipboard
            ? 'Lanjutkan Ujian'
            : (isFullscreenSupported() ? 'Masuk Fullscreen' : 'Lanjutkan Ujian'),
        reverseButtons: true
    }).then(function (result) {
        isWarningModalOpen = false;
        if (result.isConfirmed && !isClipboard) {
            examStarted = true;
            enterFullscreen();
        }
        setTimeout(function () {
            antiCheatCooldown = false;
        }, 1000);
    });
}

var unlockSocket = null;
var lockedPollTimer = null;

function handleBlocked() {
    // stay on the page and wait for a teacher's unlock instead of redirecting
    if (examFinished) return;
    examFinished = true;
    finalExamDuration = getTotalExamDuration();
    if (typeof saveQuestionDuration === 'function') saveQuestionDuration();
    stopHeartbeat();

    isWarningModalOpen = true;
    Swal.fire({
        icon: 'error',
        title: 'Ujian terkunci',
        text: 'Menunggu persetujuan guru. Halaman ini akan terbuka kembali otomatis setelah disetujui.',
        allowOutsideClick: false,
        allowEscapeKey: false,
        showConfirmButton: false
    });

    updateFullscreenOverlay();
    connectUnlockSocket();
    // fallback when the socket is unavailable or drops: 5s status poll
    if (!lockedPollTimer) lockedPollTimer = setInterval(pollUnlockStatus, 5000);
}

function examTokenUrl() {
    return '/lms/proctor/exam-token?assessment_id=' + encodeURIComponent(assessmentId);
}

// One exam socket per attempt: unlock decisions, teacher pause/resume/stop.
function connectUnlockSocket() {
    if (unlockSocket || examStopped) return;

    $.ajax({
        url: examTokenUrl(),
        method: 'GET',
        success: function (res) {
            if (unlockSocket || examStopped) return;
            var scheme = window.location.protocol === 'https:' ? 'wss' : 'ws';
            unlockSocket = new WebSocket(scheme + '://' + window.location.host + res.url + '?token=' + encodeURIComponent(res.token));

            unlockSocket.onmessage = function (msg) {
                var event;
                try { event = JSON.parse(msg.data); } catch (e) { return; }
                handleExamSocketEvent(event);
            };
            unlockSocket.onclose = function () {
                unlockSocket = null;
                setTimeout(connectUnlockSocket, 3000);
            };
        },
        error: function () {
            // retry; the status poll still covers the unlock
            setTimeout(connectUnlockSocket, 3000);
        }
    });
}

function handleExamSocketEvent(event) {
    if (event.type === 'unlock_resolved') {
        if (event.status === 'approved') resumeAfterUnlock(); else handleUnlockDenied();
    } else if (event.type === 'exam_paused') {
        handleExamPaused();
    } else if (event.type === 'exam_resumed') {
        handleExamResumed();
    } else if (event.type === 'exam_stopped') {
        handleExamStopped();
    } else if (event.type === 'resync') {
        pollUnlockStatus();
        if (examPaused) handleExamResumed();
    }
}

function pollUnlockStatus() {
    if (!examFinished) return;
    $.ajax({
        url: antiCheatUrl('attempt-status'),
        method: 'GET',
        success: function (res) {
            if (examFinished && res.status && res.status !== 'blocked') resumeAfterUnlock();
        }
    });
}

function closeUnlockSocket() {
    if (lockedPollTimer) { clearInterval(lockedPollTimer); lockedPollTimer = null; }
    if (unlockSocket) { unlockSocket.onclose = null; try { unlockSocket.close(); } catch (e) {} unlockSocket = null; }
}

function resumeAfterUnlock() {
    if (!examFinished) return;
    if (lockedPollTimer) { clearInterval(lockedPollTimer); lockedPollTimer = null; }
    examFinished = false;
    isWarningModalOpen = false;
    attemptStatusChecked = false;
    antiCheatCooldown = false;
    hidePausedBlockage();
    if (typeof Swal.close === 'function') Swal.close();
    startHeartbeat();
    updateFullscreenOverlay();
    checkAttemptStatus();
    if (typeof Swal.fire === 'function') {
        Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'Kunci dibuka. Lanjutkan ujian.', showConfirmButton: false, timer: 4000 });
    }
}

function handleUnlockDenied() {
    if (!examFinished) return;
    hidePausedBlockage();
    closeUnlockSocket();
    window.location.href = `/lms/${role}/${schoolName}/${schoolId}/curriculum/${curriculumId}/subject/${mapelId}/learning/assessment/${assessmentTypeId}`;
}

function handleHeartbeatResponse(res) {
    if (examFinished) return;

    if (res.status === 'ignored') return;

    if (res.status === 'warning') {
        showStrikeWarning(res);
    }

    if (res.status === 'blocked') {
        handleBlocked();
    }
}

// ---- screen wake lock: keep the display awake for the whole attempt ----
// The lock is dropped by the browser whenever the page is hidden, so it is
// re-requested on visibilitychange (initFocusTracking) as well.
var wakeLockSentinel = null;
// startHeartbeat() and visibilitychange -> visible can fire back to back; without this
// flag both issue a request, and the second sentinel overwrites the first unreleased one.
var wakeLockPending = false;

function requestWakeLock() {
    if (!navigator.wakeLock || examFinished || isPageReloading) return;
    if (wakeLockSentinel || wakeLockPending) return;
    wakeLockPending = true;
    navigator.wakeLock.request('screen').then(function (sentinel) {
        wakeLockPending = false;
        wakeLockSentinel = sentinel;
        sentinel.addEventListener('release', function () { wakeLockSentinel = null; });
    }).catch(function () { wakeLockPending = false; /* unsupported/permission: ignore */ });
}

function releaseWakeLock() {
    wakeLockPending = false;
    if (!wakeLockSentinel) return;
    try { wakeLockSentinel.release(); } catch (e) {}
    wakeLockSentinel = null;
}

// ---- server heartbeat (the most reliable detector on every platform) ----
function postHeartbeat() {
    $.ajax({
        url: antiCheatUrl('heartbeat'),
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') },
        data: {
            timestamp: Date.now(),
            is_selecting_file: !!window.isSelectingFile
        },
        timeout: 8000,
        success: handleHeartbeatResponse
    });
}

function startHeartbeat() {
    if (heartbeatInterval) return;

    requestWakeLock();

    // One beat right away, then the tick below posts only every HEARTBEAT_POST_EVERY ticks.
    heartbeatTicks = 0;
    postHeartbeat();

    heartbeatInterval = setInterval(function () {
        if (examFinished) {
            clearInterval(heartbeatInterval);
            heartbeatInterval = null;
            updateFullscreenOverlay();
            return;
        }

        // Reconcile focus state on every tick: some detectors (e.g. Google Lens)
        // take focus or hide the page without our listeners firing, or suspend JS
        // entirely. The tick only measures the absence (away time) so the return
        // report still has a duration; it never reports here. A strike per leave
        // comes from the event path alone (visibilitychange hidden, the blur
        // grace, pagehide/freeze) - reporting from the tick stacked a strike
        // every debounce window for one continuous absence.
        if (document.hidden) {
            noteFocusLost('visibility_hidden');
        } else if (typeof document.hasFocus === 'function' && !document.hasFocus()) {
            noteFocusLost('window_blur');
        } else {
            noteFocusReturn();
        }

        updateFullscreenOverlay();

        if (++heartbeatTicks >= HEARTBEAT_POST_EVERY) {
            heartbeatTicks = 0;
            postHeartbeat();
        }
    }, 1000);
}

function stopHeartbeat() {
    if (heartbeatInterval) {
        clearInterval(heartbeatInterval);
        heartbeatInterval = null;
    }
    releaseWakeLock();
}

// ---- attempt status check (one-shot on page load) ----
function checkAttemptStatus() {
    if (attemptStatusChecked) return;
    attemptStatusChecked = true;

    if (examFinished || isPageReloading || antiCheatCooldown) return;

    $.ajax({
        url: antiCheatUrl('attempt-status'),
        method: 'GET',
        success: function (res) {
            if (examFinished) return;

            if (res.status === 'warning') {
                showStrikeWarning(res);
            }

            if (res.status === 'blocked') {
                handleBlocked();
            }
        }
    });
}

// ---- cheat report: central reporting with cooldown & dedup ----
// ---- cheat report: central reporting with cooldown & dedup ----
// builds the report body, merging an optional extra fields object
function mergeReportData(reason, force, warningOnly, extra) {
    var data = {
        reason: reason,
        force: !!force,
        warning: !!warningOnly
    };
    if (extra && typeof extra === 'object') {
        for (var key in extra) {
            if (Object.prototype.hasOwnProperty.call(extra, key)) data[key] = extra[key];
        }
    }
    return data;
}

// force=true bypasses the skip-flags and the strike debounce — used for
// fullscreen violations where every exit must count.
// warningOnly=true logs the event without a strike (server stores severity=warning).
// extra (optional object) is merged into the AJAX body for extra context
// (e.g. focus_return + duration_seconds); anything that is not an object is ignored.
// Warnings use their own debounce and never arm the strike cooldown: an
// informational bulk-insert warning must not swallow a real clipboard strike.
function reportCheating(reason, force, warningOnly, extra) {
    reason = reason || 'unspecified';
    if (examFinished || isPageReloading) return false;
    if (!force && shouldSkipAntiCheat()) return false;

    const now = Date.now();

    // 2000ms strike cooldown avoids cascading/duplicate triggers from related
    // events (visibilitychange + blur + pagehide all fire within milliseconds)
    // while distinct peeks >= 2s apart still count. Warnings keep 4000ms.
    if (warningOnly) {
        if (!force && now - lastWarningReport < 4000) return false;
        lastWarningReport = now;
    } else {
        if (!force && now - lastCheatReport < 2000) return false;
        lastCheatReport = now;
        antiCheatCooldown = true;
    }

    $.ajax({
        url: antiCheatUrl('report-tab-switch'),
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
        },
        data: mergeReportData(reason, force, warningOnly, extra),
        success: function (res) {
            if (examFinished) return;

            if (res.status === 'warning') {
                showStrikeWarning(res, reason);
            }

            if (res.status === 'blocked') {
                handleBlocked();
            }

            // 'ok' (duplicate inside the server cooldown) or 'ignored': nothing to show, re-arm detection
            if (res.status !== 'warning' && res.status !== 'blocked' && !isWarningModalOpen) {
                antiCheatCooldown = false;
            }
        },
        error: function () {
            // Restore antiCheatCooldown on error so detection can resume
            setTimeout(function () {
                antiCheatCooldown = false;
            }, 2000);
        }
    });
    return true;
}

// ---- content protection (all platforms) ----
function isInputElement(el) {
    if (!el) return false;
    const tag = el.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || el.isContentEditable) return true;
    // CKEditor wraps content in .ck-editor__editable contenteditable divs
    if (el.closest && (el.closest('.ck-editor') || el.closest('.ck'))) return true;
    return false;
}

/**
 * Check if the user is actively interacting with any input field, CKEditor,
 * or any element that could trigger false positive anti-cheat events
 * (e.g., virtual keyboard opening/closing on mobile).
 */
function isInteractingWithInput() {
    if (window.isSelectingFile) return true;

    const activeEl = document.activeElement;
    if (!activeEl) return false;

    // Standard form elements (including file inputs)
    const tag = activeEl.tagName;
    if (['INPUT', 'SELECT', 'TEXTAREA'].includes(tag) || activeEl.isContentEditable) return true;
    if (activeEl.type === 'file') return true;

    // CKEditor rich text editor
    if (activeEl.closest && (activeEl.closest('.ck-editor') || activeEl.closest('.ck'))) return true;
    if (activeEl.classList && activeEl.classList.contains('ck-editor__editable')) return true;

    // Check if any CKEditor instance is focused (handles iframe-based editors)
    const ckFocused = document.querySelector('.ck-editor__editable.ck-focused, .ck-focused');
    if (ckFocused) return true;

    return false;
}

function disableCopyPaste() {
    const blockUnlessInput = function (e) {
        if (!isInputElement(document.activeElement)) {
            e.preventDefault();
        }
    };

    document.addEventListener("copy", blockUnlessInput);
    document.addEventListener("paste", blockUnlessInput);
    document.addEventListener("cut", blockUnlessInput);
}

// ---- clipboard guard: explicit paste + clipboard-sized IME commits ----
// disableCopyPaste() above only blocks when focus is NOT in an input, so paste
// inside answer fields went undetected. Worse, Gboard (and other Android/iOS
// keyboards) insert clipboard text through the IME, which fires no `paste`
// event at all (and may only fire insertCompositionText, which cannot be
// canceled). Detection therefore works on the SIZE of the inserted text, never
// on time since the last keypress: Android soft keyboards fire keydown with
// keyCode 229 before every IME insert, which silently disabled the old gate.
//
//   - explicit paste / insertFromPaste          -> strike (clipboard_paste)
//   - bulk insertText / composition / input delta -> strike + revert
//   - a smaller multi-word chunk                  -> warning only
//     (clipboard_bulk_insert)
//
// Trade-off, stated explicitly: a multi-word chunk of >= 15 chars is struck and
// removed, so an IME that commits a whole predictive phrase or a voice-dictation
// sentence at once is treated like a paste. That is the approved policy; the
// revert keeps the answer clean and the student can retype. Only short
// single-word commits (the normal fast-typing shape) are exempt.
var BULK_STRIKE_MIN = 15; // chars; strike needs >= 15 AND (>= 40 or two words)
var BULK_WARN_MIN = 8;    // chars; multi-word chunks from here up to the strike rule warn
var clipboardGuardReady = false;
var clipboardReverting = false;  // set while our own revert `input` is dispatched
var clipboardSnapshot = null;    // composition snapshot (see takeAnswerSnapshot)
var clipboardPendingRevert = null; // deferred revert for a non-cancelable insertText
var clipboardFieldTexts = [];    // last known text per field (input fallback)
// Last moment the student produced input in a text answer field. The mobile
// viewport rule uses it to tell a legitimate keyboard close (student was
// typing an essay) from a recents/app preview that only dismisses the keyboard.
var lastAnswerTypingAt = 0;

// ---- focus tracking: measure how long the student was away ----
// The platform layers still report the leave strike at leave time; these
// helpers only measure the absence and report it once on return
// (focus_return, no strike). examFinished/isPageReloading suppress reporting.
var focusLostAt = 0;
var focusLostReason = null;
var focusReturnTimer = null;
var blurReportTimer = null;
var blurReportSeq = 0;              // invalidates a grace timer a host still runs after clearTimeout
var focusTrackingReady = false;

function noteFocusLost(reason) {
    if (examFinished || isPageReloading || window.isSelectingFile) return;
    if (focusLostAt) return;            // first leave reason wins
    focusLostAt = Date.now();
    focusLostReason = reason;
}

function noteFocusReturn() {
    if (!focusLostAt || examFinished || isPageReloading) return;
    var seconds = Math.round((Date.now() - focusLostAt) / 1000);
    var reason = focusLostReason || 'visibility_hidden';
    focusLostAt = 0;
    focusLostReason = null;
    if (seconds < 1) return;            // ignore sub-second flickers
    seconds = Math.min(seconds, 86400);
    // coalesce visibilitychange + focus firing together into one report
    clearTimeout(focusReturnTimer);
    focusReturnTimer = setTimeout(function () {
        reportCheating(reason, true, true, { focus_return: 1, duration_seconds: seconds });
    }, 300);
}

// A modal/dialog that legitimately takes focus is not a leave; the platform
// blur path applies the same filter, so the grace report must not undo it.
function focusTookModal() {
    var el = document.activeElement;
    if (!el || !el.closest) return false;
    try {
        return !!(
            el.closest('.swal2-container') ||
            el.closest('dialog') ||
            el.closest('.modal') ||
            el.closest('[role="dialog"]')
        );
    } catch (e) {
        return false;
    }
}

function cancelBlurReport() {
    if (blurReportTimer !== null) {
        clearTimeout(blurReportTimer);
        blurReportTimer = null;
    }
    blurReportSeq++;
}

// A quick recents-switcher peek leaves the page VISIBLE (no visibilitychange)
// and can restore focus before the next 1 s heartbeat tick reconciles focus.
// This short grace report closes that gap: it fires while the window is still
// unfocused, so a peek that never reaches a tick still counts. The 500 ms delay
// matches the platform blur buffer, so one peek cannot count twice. The strike
// debounce absorbs a platform report for the same leave.
function scheduleBlurReport() {
    // Desktop already has its own blur path in anticheat-desktop.js. Scheduling this
    // grace there too logs the same leave twice (a warning plus a strike).
    if (typeof antiCheatIsDesktop === 'function' && antiCheatIsDesktop()) return;
    // iOS Safari blurs the window around the soft keyboard; visibilitychange/pagehide
    // and the heartbeat gap cover real leaves, so the grace adds only noise there.
    if (typeof antiCheatIsIOS === 'function' && antiCheatIsIOS()) return;
    cancelBlurReport();
    var seq = blurReportSeq;
    blurReportTimer = setTimeout(function () {
        if (seq !== blurReportSeq) return;      // cleared by focus/visible or superseded
        blurReportTimer = null;
        if (examFinished || examPaused || isPageReloading) return;
        if (document.hidden) return;
        if (typeof document.hasFocus === 'function' && document.hasFocus()) return;
        if (focusTookModal()) return;
        // same typing rule as the platform blur path: warning, never a strike
        reportCheating('window_blur', false, isInteractingWithInput());
    }, 500);
}

function initFocusTracking() {
    if (focusTrackingReady) return;
    focusTrackingReady = true;

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            noteFocusLost('visibility_hidden');
        } else {
            cancelBlurReport();
            noteFocusReturn();
            // browsers drop the screen wake lock when the page is hidden
            if (heartbeatInterval) requestWakeLock();
        }
    });

    window.addEventListener('blur', function () {
        // Remember the blur before any platform filter: a visible-page iOS blur is a
        // keyboard artifact for focus tracking, but a real peek still blurred the window.
        lastWindowBlurAt = Date.now();
        // iOS Safari blurs/focuses the window around the soft keyboard while the page
        // stays visible and the editor stays focused. Real iOS leaves also fire
        // visibilitychange/pagehide (and the heartbeat gap), so a visible-page blur on
        // iOS is a keyboard artifact, not a leave.
        if (typeof antiCheatIsIOS === 'function' && antiCheatIsIOS() && !document.hidden) return;
        noteFocusLost('window_blur');
        scheduleBlurReport();
    });

    // iOS fires pagehide before visibilitychange; keep the platform's reason
    window.addEventListener('pagehide', function () {
        noteFocusLost('page_hide');
    });

    window.addEventListener('focus', function () {
        cancelBlurReport();
        noteFocusReturn();
    });
}

var CLIPBOARD_TEXT_INPUT_TYPES = ['text', 'search', 'email', 'url', 'tel', 'number', 'password'];

function isTextAnswerField(el) {
    if (!el || !el.tagName) return false;
    if (el.tagName === 'TEXTAREA') return true;
    if (el.tagName === 'INPUT') {
        var type = String(el.type || 'text').toLowerCase();
        return CLIPBOARD_TEXT_INPUT_TYPES.indexOf(type) !== -1;
    }
    if (el.isContentEditable) return true;
    try {
        return !!(el.closest && el.closest('.ck-editor, .ck-editor__editable'));
    } catch (e) {
        return false;
    }
}

// Records real input activity in an answer field. Keyboard opening (focusin)
// counts too, so a legitimate keyboard close shortly after is not mistaken for
// an app-switch preview. Never reports anything on its own.
function noteAnswerTyping(e) {
    var el = (e && e.target) || document.activeElement;
    if (!isTextAnswerField(el)) return;
    lastAnswerTypingAt = Date.now();
}

function recentlyTypingInAnswer(ms) {
    return Date.now() - lastAnswerTypingAt < ms;
}

// Last in-page pointer press. Tapping a next/back/option control dismisses the
// soft keyboard, which grows the viewport exactly like a recents preview does.
// The recents/app-switch gesture is an OS gesture and produces no in-page
// pointer event, so a short gate separates the two.
var lastPagePointerAt = 0;

// Last time the window itself lost focus. A recents/Lens peek fires this even
// when the page stays visible; hiding the soft keyboard with the system back
// button/gesture does not. The mobile viewport rule uses it as corroboration.
var lastWindowBlurAt = 0;

// inclusive: the viewport rule runs ~400 ms after the resize that follows the
// tap, so a tap 300 ms before the growth is right at the 700 ms edge.
function recentPagePointer(ms) {
    return Date.now() - lastPagePointerAt <= ms;
}

function recentWindowBlur(ms) {
    return Date.now() - lastWindowBlurAt <= ms;
}

function notePagePointer() {
    lastPagePointerAt = Date.now();
}

function initPagePointerGate() {
    document.addEventListener('pointerdown', notePagePointer, true);
    document.addEventListener('mousedown', notePagePointer, true);
}
// registered at script load: platform-only test sandboxes and the mobile
// viewport rule must see pointer presses even before initAntiCheatSystem()
initPagePointerGate();

function answerFieldFromEvent(e) {
    var el = (e && e.target) || document.activeElement;
    return isTextAnswerField(el) ? el : null;
}

// ---- size rules (length delta in characters, never time) ----
// Android Chrome also delivers ordinary typed words as chunked insertText, so a
// single short word - or a word plus a trailing space - must never match; the
// chunk must either be very long (>= 40) or span two words (\S\s+\S) / contain
// a line break. A line break counts because CKEditor's textContent (used only
// for the length) flattens block boundaries.
function bulkInsertKind(chunk, deltaChars) {
    var length = (typeof deltaChars === 'number' && deltaChars > 0)
        ? deltaChars
        : (typeof chunk === 'string' ? chunk.length : 0);
    if (length < BULK_WARN_MIN) return null;
    var multiWord = typeof chunk === 'string' && (/\S\s+\S/.test(chunk) || /[\r\n]/.test(chunk));
    if (length >= BULK_STRIKE_MIN && (length >= 40 || multiWord)) return 'strike';
    // a single word under 40 chars is normal typing (or one word of voice input)
    if (multiWord) return 'warn';
    return null;
}

// text of an answer field, whatever its kind (plain control vs CKEditor editable)
function fieldText(el) {
    if (!el) return '';
    if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA') {
        return typeof el.value === 'string' ? el.value : '';
    }
    return typeof el.textContent === 'string' ? el.textContent : '';
}

// the chunk that appeared between two versions of the same text
function insertedChunk(previous, current) {
    if (typeof previous !== 'string' || typeof current !== 'string') return null;
    if (current.length <= previous.length) return '';
    var start = 0;
    var max = Math.min(previous.length, current.length);
    while (start < max && previous[start] === current[start]) start++;
    var tail = 0;
    while (tail < max - start && previous[previous.length - 1 - tail] === current[current.length - 1 - tail]) tail++;
    return current.slice(start, current.length - tail);
}

// best raw chunk: the event's own data first (carries newlines), then the diff,
// then null (callers fall back to the length delta alone)
function eventChunk(e, previous, current) {
    if (e && typeof e.data === 'string' && e.data.length) return e.data;
    var diff = insertedChunk(previous, current);
    return typeof diff === 'string' && diff.length ? diff : null;
}

function isRichTextField(el) {
    if (!el) return false;
    if (el.isContentEditable) return true;
    try {
        return !!(el.closest && (el.closest('.ck-editor') || el.closest('.ck-editor__editable') || el.closest('.ck')));
    } catch (e) {
        return false;
    }
}

// same logical answer field (a composition may end on a descendant node)
function sameAnswerField(a, b) {
    if (!a || !b) return false;
    if (a === b) return true;
    try {
        return !!((a.contains && a.contains(b)) || (b.contains && b.contains(a)));
    } catch (e) {
        return false;
    }
}

function takeAnswerSnapshot(el) {
    var text = fieldText(el);
    var value = (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA') && typeof el.value === 'string'
        ? el.value
        : null;
    var token = null;
    if (isRichTextField(el)) {
        var guard = window.assessmentAnswerGuard;
        if (guard && typeof guard.snapshot === 'function') {
            try { token = guard.snapshot(el); } catch (e) { token = null; }
        }
    }
    return { el: el, token: token, text: text, textLength: text.length, value: value };
}

function revertPlainField(el, snapshot) {
    var value = typeof snapshot.value === 'string' ? snapshot.value : snapshot.text;
    try { el.value = value; } catch (e) { return; }
    // the app saves answers on input/change: propagate the corrected value, but
    // keep the guard from treating its own event as a new insert
    clipboardReverting = true;
    try {
        if (typeof Event === 'function' && typeof el.dispatchEvent === 'function') {
            el.dispatchEvent(new Event('input', { bubbles: true }));
        }
    } catch (e) {
    } finally {
        clipboardReverting = false;
    }
    try {
        el.selectionStart = el.selectionEnd = value.length;
    } catch (e) {}
}

// returns true when the field was actually restored
function revertAnswerField(snapshot) {
    if (!snapshot || !snapshot.el) return false;
    var el = snapshot.el;
    if (isRichTextField(el)) {
        var guard = window.assessmentAnswerGuard;
        if (guard && typeof guard.revert === 'function' && snapshot.token !== null && snapshot.token !== undefined) {
            var reverted = false;
            try { reverted = guard.revert(el, snapshot.token) === true; } catch (e) { return false; }
            if (reverted) rememberFieldText(el, fieldText(el));
            return reverted;
        }
        return false;
    }
    if (el.tagName !== 'INPUT' && el.tagName !== 'TEXTAREA') return false;
    revertPlainField(el, snapshot);
    // keep the fallback baseline in sync with the restored text
    rememberFieldText(el, typeof snapshot.value === 'string' ? snapshot.value : snapshot.text);
    return true;
}

// Some Android IMEs re-apply the pending commit right after compositionend.
// One cheap pass: if the field no longer matches what was just restored, put
// the snapshot back again (no second strike).
function scheduleRevertVerification(snapshot) {
    if (!snapshot || !snapshot.el) return;
    var expected = fieldText(snapshot.el);
    setTimeout(function () {
        if (!clipboardGuardActive()) return;
        if (fieldText(snapshot.el) === expected) return;
        revertAnswerField(snapshot);
    }, 0);
}

function handleClipboardPaste(e) {
    // block independently of the report state: a paste during the report
    // debounce or with a warning modal open must still not land in the answer
    // (reportCheating applies its own debounce and may skip the strike)
    if (!clipboardGuardActive()) return;
    if (!answerFieldFromEvent(e)) return;

    var dt = e.clipboardData;
    if (dt && dt.files && dt.files.length > 0) {
        var hasText = false;
        try {
            hasText = !!(dt.getData('text/plain') || dt.getData('text/html'));
        } catch (err) {}
        // image-only paste: leave it to the CKEditor warning in the student form
        if (!hasText) return;
    }

    e.preventDefault();
    if (typeof e.stopPropagation === 'function') e.stopPropagation();
    reportCheating('clipboard_paste');
}

function handleClipboardBeforeInput(e) {
    if (!clipboardGuardActive()) return;
    var el = answerFieldFromEvent(e);
    if (!el) return;

    // image pasted via the IME/engine as beforeinput: let the CKEditor image
    // warning in the student form handle it (mirrors the paste path)
    if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) return;

    // internal drag/drop (reordering text) uses insertFromDrop; striking it would
    // penalize legitimate editing, and drops are already covered by window-blur /
    // split-screen detection. Drops are not reported at all.
    if (e.inputType === 'insertFromPaste' || e.inputType === 'insertFromYank') {
        e.preventDefault();
        reportCheating('clipboard_paste');
        return;
    }

    // insertCompositionText cannot be canceled; the composition handlers
    // (snapshot + delta on compositionend) cover that Gboard path instead.
    if (e.inputType !== 'insertText' || typeof e.data !== 'string') return;

    var kind = bulkInsertKind(e.data, e.data.length);
    if (kind === 'warn') {
        reportCheating('clipboard_bulk_insert', false, true);
        return;
    }
    if (kind !== 'strike') return;

    if (e.cancelable === false) {
        // some engines refuse to cancel insertText: do not claim a block -
        // snapshot now, then let the input handler revert after the DOM change
        clipboardPendingRevert = takeAnswerSnapshot(el);
        return;
    }

    // cancelable, so clipboard text never lands; no revert needed
    e.preventDefault();
    reportCheating('clipboard_paste');
}

// Gboard may deliver the clipboard commit as a composition that ends with the
// whole chunk in the field. Snapshot on start, compare text length on end.
// Gated by clipboardGuardActive(), never by the report cooldown: the revert
// must happen even when the strike itself is debounced or suppressed.
function handleClipboardCompositionStart(e) {
    clipboardSnapshot = null;
    if (!clipboardGuardActive()) return;
    var el = answerFieldFromEvent(e);
    if (!el) return;
    clipboardSnapshot = takeAnswerSnapshot(el);
}

function handleClipboardCompositionEnd(e) {
    var snapshot = clipboardSnapshot;
    clipboardSnapshot = null;
    if (!snapshot) return;
    if (!clipboardGuardActive()) return;

    var el = answerFieldFromEvent(e);
    if (!sameAnswerField(el, snapshot.el)) return;

    var text = fieldText(snapshot.el);
    var delta = text.length - snapshot.textLength;
    var kind = bulkInsertKind(eventChunk(e, snapshot.text, text), delta);
    if (!kind) return;

    if (kind === 'strike') {
        revertAnswerField(snapshot);
        scheduleRevertVerification(snapshot);
        reportCheating('clipboard_paste');
    } else {
        reportCheating('clipboard_bulk_insert', false, true);
    }
}

function rememberFieldText(el, text) {
    for (var i = 0; i < clipboardFieldTexts.length; i++) {
        if (clipboardFieldTexts[i].el === el) { clipboardFieldTexts[i].text = text; return; }
    }
    clipboardFieldTexts.push({ el: el, text: text });
    if (clipboardFieldTexts.length > 50) clipboardFieldTexts.shift();
}

function lastFieldText(el) {
    for (var i = 0; i < clipboardFieldTexts.length; i++) {
        if (clipboardFieldTexts[i].el === el) return clipboardFieldTexts[i].text;
    }
    return null;
}

// seeds the baseline so the first insert into a freshly focused field is caught
function handleClipboardFocus(e) {
    var el = answerFieldFromEvent(e);
    if (el) rememberFieldText(el, fieldText(el));
}

// fallback for engines that fire neither beforeinput nor composition (older
// WebView); browsers that do fire beforeinput set e.inputType, so this never
// double-reports. Also refreshes the baseline for those engines, and performs
// the deferred revert of a non-cancelable insertText.
function handleClipboardInput(e) {
    if (clipboardReverting) {
        // our own revert event: refresh the baseline so the next insert is
        // measured against the restored text, not the rejected chunk
        var restoring = answerFieldFromEvent(e);
        if (restoring) rememberFieldText(restoring, fieldText(restoring));
        return;
    }
    var el = answerFieldFromEvent(e);
    if (!el) return;

    var text = fieldText(el);
    var previous = lastFieldText(el);
    rememberFieldText(el, text);

    // non-cancelable insertText strike deferred from beforeinput
    var pending = clipboardPendingRevert;
    if (pending) {
        clipboardPendingRevert = null;
        if (sameAnswerField(el, pending.el) && clipboardGuardActive()) {
            var grew = text.length - pending.textLength;
            if (grew >= BULK_WARN_MIN && bulkInsertKind(eventChunk(e, pending.text, text), grew) === 'strike') {
                revertAnswerField(pending);
                scheduleRevertVerification(pending);
                reportCheating('clipboard_paste');
                return;
            }
        }
    }

    if (e.inputType) return;
    if (!clipboardGuardActive()) return;
    if (previous === null) return;

    var delta = text.length - previous.length;
    if (delta <= 0) return;
    var kind = bulkInsertKind(eventChunk(e, previous, text), delta);
    if (!kind) return;

    if (kind === 'strike') {
        var snapshot = { el: el, token: null, text: previous, textLength: previous.length, value: previous };
        revertAnswerField(snapshot);
        scheduleRevertVerification(snapshot);
        reportCheating('clipboard_paste');
    } else {
        reportCheating('clipboard_bulk_insert', false, true);
    }
}

function initClipboardGuard() {
    if (clipboardGuardReady) return;
    clipboardGuardReady = true;

    document.addEventListener('compositionstart', handleClipboardCompositionStart, true);
    document.addEventListener('compositionend', handleClipboardCompositionEnd, true);
    document.addEventListener('focusin', handleClipboardFocus, true);

    document.addEventListener('paste', handleClipboardPaste, true);
    document.addEventListener('beforeinput', handleClipboardBeforeInput, true);
    document.addEventListener('input', handleClipboardInput, true);

    // Answer-field typing activity (keyboard open counts) for the viewport rule
    ['keydown', 'beforeinput', 'input', 'compositionupdate', 'focusin'].forEach(function (type) {
        document.addEventListener(type, noteAnswerTyping, true);
    });
}

function disableRightClick() {
    document.addEventListener("contextmenu", function (e) {
        e.preventDefault();
    });
}

function disableTextSelection() {
    if (document.getElementById('anti-cheat-selection-lock')) return;
    const style = document.createElement('style');
    style.id = 'anti-cheat-selection-lock';
    style.textContent = `
        body {
            -webkit-user-select: none !important;
            user-select: none !important;
            -webkit-touch-callout: none !important;
        }
        input, textarea, [contenteditable="true"] {
            -webkit-user-select: text !important;
            user-select: text !important;
            -webkit-touch-callout: default !important;
        }
    `;
    document.head.appendChild(style);
}

// ---- fullscreen enforcement after reload (desktop only) ----
function enforceFullscreenAfterReload() {
    if (examFinished) return;
    if (!isFullscreenSupported()) return; // Skip for devices without Fullscreen API (e.g. iPhone)

    const examWasStarted = localStorage.getItem(examStartKey());

    if (!examWasStarted) return;
    if (getFullscreenElement()) return;

    isWarningModalOpen = true;
    Swal.fire({
        icon: 'warning',
        title: 'Mode Fullscreen Wajib',
        text: 'Ujian harus dilakukan dalam mode fullscreen.',
        allowOutsideClick: false,
        allowEscapeKey: false,
        confirmButtonText: 'Masuk Fullscreen'
    }).then(function (result) {
        isWarningModalOpen = false;
        if (result.isConfirmed) {
            enterFullscreen();
        }
    });
}

// ---- fullscreen overlay: exam content is hidden until fullscreen is active ----
// Only created when the browser really supports the Fullscreen API (desktop/Android);
// iPhone and iPad (isFullscreenSupported() false) get no overlay.
function ensureFullscreenOverlay() {
    if (!isFullscreenSupported()) return;
    if (document.getElementById('anticheat-fullscreen-overlay')) return;

    const overlay = document.createElement('div');
    overlay.id = 'anticheat-fullscreen-overlay';
    overlay.style.cssText = 'position:fixed;inset:0;z-index:2147483647;background:#0f172a;color:#fff;' +
        'display:flex;flex-direction:column;align-items:center;justify-content:center;gap:16px;' +
        'font-family:system-ui,-apple-system,sans-serif;text-align:center;padding:24px;';
    overlay.innerHTML =
        '<div style="font-size:20px;font-weight:600;">Mode Fullscreen Wajib</div>' +
        '<div style="opacity:.8;max-width:420px;">Ujian hanya dapat dikerjakan dalam mode fullscreen. Klik tombol di bawah untuk melanjutkan.</div>' +
        '<button id="anticheat-fullscreen-btn" style="padding:12px 28px;border:0;border-radius:8px;background:#2563eb;color:#fff;font-size:16px;font-weight:600;cursor:pointer;">Masuk Fullscreen</button>';
    overlay.querySelector('#anticheat-fullscreen-btn').addEventListener('click', function () {
        enterFullscreen().then(function (entered) {
            // browser refused even a real click: never leave the exam locked behind the overlay
            if (entered === false) {
                fullscreenUnavailable = true;
                antiCheatCooldown = false;
            }
            updateFullscreenOverlay();
        });
        setTimeout(updateFullscreenOverlay, 300);
    });
    document.body.appendChild(overlay);

    document.addEventListener('fullscreenchange', updateFullscreenOverlay);
    document.addEventListener('webkitfullscreenchange', updateFullscreenOverlay);
    updateFullscreenOverlay();
}

function updateFullscreenOverlay() {
    const overlay = document.getElementById('anticheat-fullscreen-overlay');
    if (!overlay) return;

    // visible whenever fullscreen is supported but not currently active
    const hidden = getFullscreenElement() || !isFullscreenSupported() || examFinished || isPageReloading || window.isSelectingFile;
    overlay.style.display = hidden ? 'none' : 'flex';
}

// ---- teacher pause blockage: full-screen, blocks every input until resumed ----
const PAUSED_INPUT_EVENTS = ['keydown', 'keyup', 'keypress', 'mousedown', 'mouseup', 'click', 'dblclick',
    'contextmenu', 'wheel', 'touchstart', 'touchmove', 'touchend', 'pointerdown', 'pointerup'];

function showPausedBlockage() {
    if (document.getElementById('anticheat-paused-overlay')) return;
    const overlay = document.createElement('div');
    overlay.id = 'anticheat-paused-overlay';
    overlay.style.cssText = 'position:fixed;inset:0;z-index:2147483647;background:#0f172a;color:#fff;' +
        'display:flex;flex-direction:column;align-items:center;justify-content:center;gap:14px;' +
        'font-family:system-ui,-apple-system,sans-serif;text-align:center;padding:24px;cursor:not-allowed;';
    overlay.innerHTML =
        '<div style="width:44px;height:44px;border:4px solid rgba(255,255,255,.25);border-top-color:#fff;border-radius:50%;animation:anticheat-spin 1s linear infinite;"></div>' +
        '<div style="font-size:22px;font-weight:700;">Ujian Dijeda oleh Guru</div>' +
        '<div style="opacity:.85;max-width:460px;font-size:15px;">Waktu berhenti sementara dan akan berjalan lagi otomatis ketika guru melanjutkan ujian.<br>Jangan menutup atau memuat ulang halaman ini.</div>' +
        '<style>@keyframes anticheat-spin{to{transform:rotate(360deg)}}</style>';
    document.body.appendChild(overlay);
    document.body.style.overflow = 'hidden';
    PAUSED_INPUT_EVENTS.forEach(function (type) {
        window.addEventListener(type, blockPausedInput, true);
    });
}

// capture-phase: swallow every user input while the pause overlay is on screen
function blockPausedInput(e) {
    if (!document.getElementById('anticheat-paused-overlay')) return removePausedInputBlock();
    e.preventDefault();
    e.stopImmediatePropagation();
}

function removePausedInputBlock() {
    PAUSED_INPUT_EVENTS.forEach(function (type) {
        window.removeEventListener(type, blockPausedInput, true);
    });
}

function hidePausedBlockage() {
    document.getElementById('anticheat-paused-overlay')?.remove();
    document.body.style.overflow = '';
    removePausedInputBlock();
}

// ---- INIT: orchestrates content protection, heartbeat and platform layers ----
function initAntiCheatSystem() {
    if (antiCheatInitialized) return;
    antiCheatInitialized = true;

    // Content protection applies everywhere
    disableCopyPaste();
    disableRightClick();
    disableTextSelection();
    initClipboardGuard();
    initFocusTracking();

    // Overlay the exam while fullscreen is not active (fullscreen-capable devices)
    ensureFullscreenOverlay();

    // Server heartbeat works on every platform
    startHeartbeat();

    // Platform-specific detection (desktop / mobile / ios files self-select)
    window.AntiCheatPlatforms.forEach(function (platform) {
        if (typeof platform.init === 'function') {
            platform.init();
        }
    });

    // Enforce fullscreen on page reload (desktop only)
    enforceFullscreenAfterReload();

    // If device doesn't support HTML5 fullscreen (e.g. iPhone), activate anti-cheat after brief buffer
    setTimeout(function () {
        if (!isFullscreenSupported() && localStorage.getItem(examStartKey())) {
            antiCheatCooldown = false;
        }
    }, 1500);

    // Safety net: when window regains focus after native camera/gallery dialog, reset file selection with cooldown
    window.addEventListener('focus', function () {
        if (window.isSelectingFile) {
            setTimeout(function () {
                window.setSelectingFile(false);
            }, 800);
        }
    });
}
