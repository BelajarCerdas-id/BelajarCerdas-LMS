// ============================================================
//  EXAM TIMER ONLY — anticheat detection lives in
//  anticheat/anticheat-core.js + platform files.
//  Shared state (examFinished, finalExamDuration, ...) and the
//  anticheat API (reportCheating, shouldSkipAntiCheat,
//  stopHeartbeat, enterFullscreen, ...) are provided by core.
// ============================================================

let countdown = null;
let lastTickTimestamp = 0;
let verifyingExpiry = false;
let teacherWait = null; // { poll, socket } while the teacher has not admitted this student

// Function to display modal when exam time expires
function emptyTime() {
    isWarningModalOpen = true;
    Swal.fire({
        icon: 'error',
        title: 'Oops...',
        text: 'Maaf, waktu ujian kamu sudah habis.',
        allowOutsideClick: false,
        allowEscapeKey: false
    });
}

// ---- pre-start wait: the exam window has not opened yet ----
// The student stays on the exam page: a dismissible dialog explains the
// wait and a 10s poll (same cadence as waitForTeacher) watches for the
// assessment to open, then the normal start flow takes over. No redirect
// ping-pong with the assessment list, no dead-end dialog.
let preStartWait = null; // { poll } while the assessment has not started yet

function waitForExamStart() {
    if (examFinished || preStartWait) return;
    isWarningModalOpen = true;
    Swal.fire({
        icon: 'info',
        title: 'Assessment Belum Dimulai',
        text: 'Ujian belum dibuka. Halaman ini memeriksa otomatis setiap 10 detik dan ujian akan terbuka sendiri saat sudah dimulai — jangan tutup halaman ini.',
        confirmButtonText: 'OK',
        allowOutsideClick: true,
        allowEscapeKey: true
    }).then(function () {
        // dismissing the dialog is not terminal: the poll below keeps running
        isWarningModalOpen = false;
    });
    preStartWait = { poll: setInterval(pollExamStart, 10000) };
}

// status check only: unlike start-timer this never opens an attempt, so the
// background poll cannot start the student's clock without their consent
function pollExamStart() {
    if (!preStartWait) return;
    $.ajax({
        url: `/lms/check-assessment-status/${assessmentId}`,
        method: 'GET',
        success: function (res) {
            if (!preStartWait) return;
            if (res.status === 'active') {
                stopWaitingForExamStart();
                // hand off to the normal start flow: a fresh form render
                // drives the "Mulai Assessment" confirmation (which opens
                // the attempt server-side)
                if (typeof studentFormAssessment === 'function') {
                    studentFormAssessment(0, true);
                } else {
                    startTimer();
                }
                return;
            }
            if (res.status === 'expired') {
                stopWaitingForExamStart();
                isWarningModalOpen = true;
                Swal.fire({
                    icon: 'warning',
                    title: 'Assessment Telah Berakhir',
                    text: res.message || 'Waktu pengerjaan Assessment telah berakhir.',
                    confirmButtonText: 'OK'
                }).then(function () {
                    isWarningModalOpen = false;
                });
            }
            // not_started (or anything else): keep waiting silently
        },
        error: function () {
            // transient failure: the 10s poll simply tries again
        }
    });
}

function stopWaitingForExamStart() {
    if (!preStartWait) return;
    clearInterval(preStartWait.poll);
    preStartWait = null;
    isWarningModalOpen = false;
    if (typeof Swal.close === 'function') Swal.close();
}

// ---- teacher control: pause / resume / stop (called from anticheat-core
//  handleExamSocketEvent, so these must stay top-level globals) ----
function stopWaitingForTeacher() {
    if (!teacherWait) return;
    clearInterval(teacherWait.poll);
    if (teacherWait.socket) {
        teacherWait.socket.onclose = null;
        try { teacherWait.socket.close(); } catch (e) {}
    }
    teacherWait = null;
    isWarningModalOpen = false;
    if (typeof Swal.close === 'function') Swal.close();
}

function handleExamPaused() {
    if (examFinished || examStopped || examPaused) return;
    stopWaitingForTeacher();
    stopWaitingForExamStart();
    examPaused = true;
    clearInterval(countdown);
    countdown = null;
    stopHeartbeat();

    isWarningModalOpen = true;
    // full-page blockage: no input and no exam content while the proctor pauses this student
    showPausedBlockage();
    connectUnlockSocket();
}

function handleExamResumed() {
    if (!examPaused) return;
    // the server answers success once running; that response clears the pause state
    startTimer();
}

function clearPausedState() {
    examPaused = false;
    isWarningModalOpen = false;
    hidePausedBlockage();
    startHeartbeat();
}

function handleExamStopped() {
    if (examStopped) return;
    examStopped = true;
    examPaused = false;
    hidePausedBlockage();
    stopWaitingForTeacher();
    stopWaitingForExamStart();
    stopHeartbeat();
    clearInterval(countdown);
    countdown = null;
    closeUnlockSocket();

    examFinished = true;
    finalExamDuration = getTotalExamDuration();
    // page scripts from other files (student form / per-question timer); guard
    // like anticheat-core does so a missing script cannot lose the stop event
    if (typeof saveQuestionDuration === 'function') saveQuestionDuration();

    isWarningModalOpen = true;
    Swal.fire({
        icon: 'info',
        title: 'Ujian dihentikan',
        text: 'Guru menghentikan ujian. Jawabanmu dikirim otomatis.',
        allowOutsideClick: false,
        allowEscapeKey: false,
        showConfirmButton: false
    });
    if (typeof autoSubmitUnSavedQuestions === 'function') {
        autoSubmitUnSavedQuestions(null, 'submitted');
    }
}

function startTimer() {
    if (!containerFormAssessment.length) return;
    if (countdown !== null) return;
    if (examFinished || verifyingExpiry) return;

    const timerExam = document.getElementById('timer-assessment-test');
    // scoped per user: a shared lab machine must not inherit another
    // student's timer state (see anticheat-core examStateKey)
    const START_KEY = examStartKey();
    const EXPIRE_KEY = examExpireKey();
    const TIMER_URL = `/lms/${role}/${schoolName}/${schoolId}/curriculum/${curriculumId}/subject/${mapelId}/learning/assessment/${assessmentTypeId}/semester/${semester}/form/${assessmentId}/start-timer`;

    // Selalu verifikasi dengan server: firstOrCreate attempt server adalah
    // satu-satunya sumber kebenaran. Kalau localStorage punya expire yang
    // masih berjalan tapi attempt server sudah tidak ada (reset/manual),
    // timer lokal tetap jalan padahal simpan jawaban akan 422 not_started.
    startNewCountdown();

    function startNewCountdown() {
        $.ajax({
            url: TIMER_URL,
            method: 'GET',
            success: function (response) {
                if (response.status === 'paused') return handleExamPaused();
                if (response.status === 'waiting_teacher') return waitForTeacher();
                stopWaitingForTeacher();
                stopWaitingForExamStart();
                if (examPaused) clearPausedState();
                applyExamServerClock(response);

                // the server withholds questions until an attempt exists; now that
                // start-timer has opened it, fetch the form (guarded by the helper so a
                // mid-exam reload with questions already loaded does not re-render)
                if (typeof fetchAssessmentFormAfterStart === 'function') fetchAssessmentFormAfterStart();

                const startTime = response.start_time;
                const expireTime = response.expire_time;
                localStorage.setItem(START_KEY, startTime);
                localStorage.setItem(EXPIRE_KEY, expireTime);

                // server expire vs the server-anchored clock, not raw Date.now()
                const remaining = Math.ceil((expireTime - serverNowMs()) / 1000);
                if (remaining > 0) {
                    connectUnlockSocket();
                    runCountdown(remaining);
                } else if (examClockTrusted()) {
                    // fresh server expire + trusted server clock: real expiry
                    // (server admits within a 1-minute grace of attempt expiry)
                    clearInterval(countdown);
                    countdown = null;
                    finishExpiredExam();
                } else {
                    // clock not anchored yet: never decide expiry locally
                    clearInterval(countdown);
                    countdown = null;
                    verifyTimeUp(0);
                }
            },
            error: function (xhr) {
                if (xhr.status === 403 && xhr.responseJSON?.status === 'not_eligible') return notEligibleForAssessment(xhr.responseJSON.message);
                if (xhr.status === 403 && xhr.responseJSON?.status === 'denied') return deniedByTeacher();
                if (xhr.status === 410) return handleExamStopped();

                if (xhr.status === 422) {
                    const response = xhr.responseJSON;
                    if (response?.status === 'not_started') {
                        // stay on the page and keep polling every 10s until the
                        // assessment opens — never bounce the student away
                        return waitForExamStart();
                    }

                    if (response?.status === 'expired') {
                        isWarningModalOpen = true;
                        Swal.fire({
                            icon: 'warning',
                            title: 'Assessment Telah Berakhir',
                            text: response.message,
                            confirmButtonText: 'OK'
                        }).then(() => {
                            isWarningModalOpen = false;
                        });
                        return;
                    }
                }

                // network / server error (not a business 422): retry, otherwise the timer never starts
                if (xhr.status !== 422) setTimeout(startNewCountdown, 3000);
            }
        });
    }

    function waitForTeacher() {
        if (examPaused) clearPausedState();
        stopWaitingForExamStart();
        if (teacherWait) return;
        isWarningModalOpen = true;
        Swal.fire({
            icon: 'info',
            title: 'Menunggu guru',
            text: 'Ujian akan dimulai setelah guru mengizinkan kamu masuk. Halaman ini akan terbuka otomatis.',
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false
        });
        // fallback when the socket is unavailable: retry the start every 10s
        teacherWait = { poll: setInterval(startTimer, 10000), socket: null };
        connectEntrySocket();
    }

    function connectEntrySocket() {
        if (!teacherWait || teacherWait.socket) return;

        $.ajax({
            url: examTokenUrl(),
            method: 'GET',
            success: function (res) {
                if (!teacherWait || teacherWait.socket) return;
                var scheme = window.location.protocol === 'https:' ? 'wss' : 'ws';
                var socket = new WebSocket(scheme + '://' + window.location.host + res.url + '?token=' + encodeURIComponent(res.token));
                teacherWait.socket = socket;

                socket.onmessage = function (msg) {
                    var event;
                    try { event = JSON.parse(msg.data); } catch (e) { return; }
                    if (event.type === 'exam_stopped') return handleExamStopped();
                    if (event.type !== 'entry_resolved') return;
                    if (event.status === 'approved') {
                        stopWaitingForTeacher();
                        startTimer();
                    } else {
                        deniedByTeacher();
                    }
                };
                socket.onclose = function () {
                    if (!teacherWait) return;
                    teacherWait.socket = null;
                    setTimeout(connectEntrySocket, 3000);
                };
            },
            error: function () {
                if (teacherWait) setTimeout(connectEntrySocket, 3000);
            }
        });
    }

    function deniedByTeacher() {
        stopWaitingForTeacher();
        stopWaitingForExamStart();
        isWarningModalOpen = true;
        Swal.fire({
            icon: 'error',
            title: 'Tidak diizinkan',
            text: 'Guru tidak mengizinkan kamu mengikuti ujian ini.',
            allowOutsideClick: false,
            allowEscapeKey: false,
            confirmButtonText: 'OK'
        }).then(() => {
            window.location.href = `/lms/${role}/${schoolName}/${schoolId}/curriculum/${curriculumId}/subject/${mapelId}/learning/assessment/${assessmentTypeId}`;
        });
    }

    function notEligibleForAssessment(message) {
        stopWaitingForTeacher();
        stopWaitingForExamStart();
        isWarningModalOpen = true;
        Swal.fire({
            icon: 'warning',
            title: 'Tidak bisa mengikuti assessment ini',
            text: message || 'Assessment ini tidak tersedia untukmu.',
            allowOutsideClick: false,
            allowEscapeKey: false,
            confirmButtonText: 'OK'
        }).then(() => {
            window.location.href = `/lms/${role}/${schoolName}/${schoolId}/curriculum/${curriculumId}/subject/${mapelId}/learning/assessment/${assessmentTypeId}`;
        });
    }

    // Devtools with a breakpoint or the debugger panel pauses on the statement below;
    // a long gap there means the student is inspecting the page.
    function startDevtoolsWatch() {
        if (devtoolsTimer) return;
        devtoolsTimer = setInterval(function () {
            var before = performance.now();
            debugger;
            if (performance.now() - before > 150) reportCheating('devtools_open');
        }, 1000);
    }

    // ---- expiry decision: the server confirms before the exam ends ----
    // The local countdown can hit zero early (skewed machine clock, stale
    // state). "Waktu Habis" + auto-submit only happen once the server
    // itself says the time is up; if the server still sees time remaining
    // the countdown resyncs to the server's expire and the exam continues.
    function finishExpiredExam() {
        if (examFinished) return;
        examFinished = true;

        if (timerExam) timerExam.textContent = 'Waktu Habis';

        saveQuestionDuration();
        finalExamDuration = getTotalExamDuration();
        emptyTime();
        autoSubmitUnSavedQuestions();

        localStorage.removeItem(EXPIRE_KEY);
        localStorage.removeItem(START_KEY);
    }

    function closeVerifyModal() {
        verifyingExpiry = false;
        isWarningModalOpen = false;
        if (typeof Swal.close === 'function') Swal.close();
    }

    function verifyTimeUp(attempt) {
        verifyingExpiry = true;
        // visible while the remaining time is being confirmed — never a
        // silent freeze of the page
        isWarningModalOpen = true;
        Swal.fire({
            icon: 'info',
            title: 'Memeriksa sisa waktu',
            text: 'Mengonfirmasi sisa waktu ujian ke server sebentar lagi.',
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false
        });

        $.ajax({
            url: TIMER_URL,
            method: 'GET',
            success: function (response) {
                if (response.status === 'paused') { closeVerifyModal(); return handleExamPaused(); }
                if (response.status === 'waiting_teacher') { closeVerifyModal(); return waitForTeacher(); }
                stopWaitingForTeacher();
                if (examPaused) clearPausedState();
                applyExamServerClock(response);

                if (typeof response.start_time !== 'number' || typeof response.expire_time !== 'number') {
                    // unexpected shape: same treatment as a network failure
                    if (attempt < 5) { setTimeout(function () { verifyTimeUp(attempt + 1); }, 3000); return; }
                    closeVerifyModal();
                    finishExpiredExam();
                    return;
                }

                const remaining = Math.ceil((response.expire_time - serverNowMs()) / 1000);
                if (remaining > 0) {
                    // the server says time remains: continue, never submit
                    localStorage.setItem(START_KEY, response.start_time);
                    localStorage.setItem(EXPIRE_KEY, response.expire_time);
                    closeVerifyModal();
                    connectUnlockSocket();
                    runCountdown(remaining);
                    return;
                }

                if (examClockTrusted()) {
                    // trusted server-anchored clock + fresh server expire:
                    // real expiry (within the server's 1-minute grace)
                    closeVerifyModal();
                    finishExpiredExam();
                    return;
                }

                // clock not anchored yet: never submit off local state
                // alone — re-check after a short grace pulse
                closeVerifyModal();
                runCountdown(60);
            },
            error: function (xhr) {
                if (xhr.status === 422 && xhr.responseJSON?.status === 'expired') {
                    closeVerifyModal();
                    return finishExpiredExam();
                }
                if (xhr.status === 410) { closeVerifyModal(); return handleExamStopped(); }
                if (xhr.status === 403 && xhr.responseJSON?.status === 'denied') { closeVerifyModal(); return deniedByTeacher(); }

                if (attempt < 5) {
                    setTimeout(function () { verifyTimeUp(attempt + 1); }, 3000);
                    return;
                }

                // server unreachable for ~15s: fail-safe and send the
                // answers; /end on the server stays the final authority
                closeVerifyModal();
                finishExpiredExam();
            }
        });
    }

    function runCountdown(seconds) {
        startDevtoolsWatch();
        updateTimerDisplay(seconds);

        // Initialize tick timestamp for freeze detection
        lastTickTimestamp = Date.now();

        countdown = setInterval(() => {
            const now = Date.now();

            // Freeze detection: if the gap between ticks is > 10 seconds (a 3s gap
            // is normal main-thread jank under CKEditor/MathJax),
            // the browser was likely backgrounded (especially iOS Safari).
            // JS execution is suspended when the app goes to background on mobile.
            if (lastTickTimestamp && (now - lastTickTimestamp) > 10000) {
                if (!shouldSkipAntiCheat()) {
                    reportCheating('js_freeze_detected');
                }
            }
            lastTickTimestamp = now;

            seconds--;
            updateTimerDisplay(seconds);

            if (seconds <= 0 && !examFinished) {
                clearInterval(countdown);
                countdown = null;

                // never end the exam off the local countdown alone —
                // confirm with the server first
                verifyTimeUp(0);
            }
        }, 1000);
    }

    function updateTimerDisplay(seconds) {
        if (!timerExam) return;
        const safeSeconds = Math.max(0, seconds);
        const hours = Math.floor(safeSeconds / 3600);
        const minutes = Math.floor((safeSeconds % 3600) / 60);
        const secs = safeSeconds % 60;
        timerExam.textContent = `${hours.toString().padStart(2, '0')}:${minutes.toString().padStart(2, '0')}:${secs.toString().padStart(2, '0')}`;
    }
}

function stopTimer() {
    clearInterval(countdown);
    countdown = null;
}

function getTotalExamDuration() {
    const startTime = parseInt(localStorage.getItem(examStartKey()));
    const expireTime = parseInt(localStorage.getItem(examExpireKey()));
    if (!startTime || !expireTime) return 0;

    const now = Date.now();
    const totalDuration = Math.floor((expireTime - startTime) / 1000);
    const remaining = Math.max(0, Math.floor((expireTime - now) / 1000));
    return totalDuration - remaining;
}
