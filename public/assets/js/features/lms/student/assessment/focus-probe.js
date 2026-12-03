/**
 * Focus probe (demo-only diagnostic).
 * Loaded only when the exam page is opened with ?probe=1.
 * Records device/visibility/viewport signals around recents/app-switch
 * and posts them to /focus-probe. Never blocks or alters the exam.
 */
(function () {
    'use strict';

    if (window.__focusProbeStarted) {
        return;
    }
    window.__focusProbeStarted = true;

    var session = (window.crypto && crypto.randomUUID && crypto.randomUUID()) || String(Date.now()) + '-' + Math.random().toString(36).slice(2);

    var ENDPOINT = '/focus-probe';
    var MAX_RUN_MS = 30 * 60 * 1000;
    var MAX_BUFFER = 200;
    var MAX_PAYLOAD = 50;
    var FLUSH_MS = 2000;
    var FLUSH_AT = 10;
    var SAMPLE_MS = 1000;

    var startedAt = Date.now();
    var buffer = [];
    var stopped = false;
    var sampleTimer = null;
    var flushTimer = null;

    // --- badge -------------------------------------------------------------
    try {
        var badge = document.createElement('div');
        badge.textContent = 'FOCUS PROBE ON';
        badge.setAttribute('aria-hidden', 'true');
        badge.style.cssText = 'position:fixed;top:0;left:0;z-index:2147483647;' +
            'background:#dc2626;color:#fff;font:11px/1.4 ui-monospace,monospace;' +
            'padding:4px 8px;border-radius:0 0 8px 0;pointer-events:none;' +
            'letter-spacing:.5px;opacity:.85;';
        (document.body || document.documentElement).appendChild(badge);
    } catch (e) {
        /* badge is cosmetic only */
    }

    // --- snapshot ----------------------------------------------------------
    function snapshot(type) {
        var vv = window.visualViewport || null;
        var scr = window.screen || null;
        var orient = null;
        if (scr && scr.orientation && scr.orientation.type) {
            orient = scr.orientation.type;
        } else if (typeof window.orientation !== 'undefined') {
            orient = window.orientation;
        }

        return {
            t: Date.now(),
            p: Math.round(performance.now()),
            type: type,
            hidden: !!document.hidden,
            state: document.visibilityState || null,
            focus: typeof document.hasFocus === 'function' ? !!document.hasFocus() : null,
            w: window.innerWidth,
            h: window.innerHeight,
            vw: vv ? Math.round(vv.width) : null,
            vh: vv ? Math.round(vv.height) : null,
            vs: vv ? Math.round(vv.scale * 1000) / 1000 : null,
            sw: scr ? scr.width : null,
            sh: scr ? scr.height : null,
            saw: scr ? scr.availWidth : null,
            sah: scr ? scr.availHeight : null,
            dpr: window.devicePixelRatio || 1,
            orient: orient
        };
    }

    // --- payload trimming --------------------------------------------------
    function trim(events, limit) {
        if (events.length <= limit) {
            return events;
        }
        var out = events.slice();
        while (out.length > limit) {
            var idx = -1;
            for (var i = 0; i < out.length; i++) {
                if (out[i].type === 'sample') {
                    idx = i;
                    break;
                }
            }
            out.splice(idx === -1 ? 0 : idx, 1);
        }
        return out;
    }

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.content : null;
    }

    // --- flush -------------------------------------------------------------
    function flush(useBeacon) {
        if (!buffer.length) {
            return;
        }
        var events = trim(buffer.splice(0, buffer.length), MAX_PAYLOAD);
        var token = csrfToken();

        if (useBeacon && navigator.sendBeacon) {
            try {
                var fd = new FormData();
                if (token) {
                    fd.append('_token', token);
                }
                fd.append('session', session);
                fd.append('events', JSON.stringify(events));
                if (navigator.sendBeacon(ENDPOINT, fd)) {
                    return;
                }
            } catch (e) {
                /* fall through to fetch */
            }
        }

        var headers = {
            'Content-Type': 'application/json',
            'Accept': 'application/json'
        };
        if (token) {
            headers['X-CSRF-TOKEN'] = token;
        }

        try {
            fetch(ENDPOINT, {
                method: 'POST',
                credentials: 'same-origin',
                headers: headers,
                body: JSON.stringify({ session: session, events: events }),
                keepalive: true
            }).catch(function () {
                /* drop the batch, never retry */
            });
        } catch (e) {
            /* drop the batch, never retry */
        }
    }

    // --- record ------------------------------------------------------------
    function record(type) {
        if (stopped) {
            return;
        }
        buffer.push(snapshot(type));
        while (buffer.length > MAX_BUFFER) {
            buffer.shift();
        }
        if (buffer.length >= FLUSH_AT) {
            flush(false);
        }
    }

    // --- listeners ---------------------------------------------------------
    document.addEventListener('visibilitychange', function () {
        record('visibilitychange');
        if (document.hidden) {
            flush(true);
        }
    });

    window.addEventListener('blur', function () {
        record('blur');
    });

    window.addEventListener('focus', function () {
        record('focus');
    });

    window.addEventListener('pagehide', function () {
        record('pagehide');
        flush(true);
    });

    window.addEventListener('pageshow', function () {
        record('pageshow');
    });

    document.addEventListener('freeze', function () {
        record('freeze');
    });

    document.addEventListener('resume', function () {
        record('resume');
    });

    window.addEventListener('resize', function () {
        record('resize');
    });

    window.addEventListener('orientationchange', function () {
        record('orientationchange');
    });

    if (window.visualViewport) {
        window.visualViewport.addEventListener('resize', function () {
            record('visualViewport.resize');
        });
    }

    // --- timers ------------------------------------------------------------
    sampleTimer = setInterval(function () {
        if (stopped) {
            return;
        }
        if (Date.now() - startedAt >= MAX_RUN_MS) {
            stop();
            return;
        }
        record('sample');
    }, SAMPLE_MS);

    flushTimer = setInterval(function () {
        flush(false);
    }, FLUSH_MS);

    function stop() {
        stopped = true;
        if (sampleTimer) {
            clearInterval(sampleTimer);
            sampleTimer = null;
        }
        if (flushTimer) {
            clearInterval(flushTimer);
            flushTimer = null;
        }
        flush(true);
    }

    record('start');
})();
