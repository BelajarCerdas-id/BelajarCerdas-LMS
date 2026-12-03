// ============================================================
//  ANTI-CHEAT — MOBILE PLATFORM LAYER
//  Applies to: Android & other non-iOS mobile browsers
//  (Chrome Mobile, Samsung Internet, Firefox Mobile, etc.)
//
//  Detection here:
//   - visibilitychange (app switch / home screen / tab switch)
//   - pagehide (leaving the page)
//   - Page Lifecycle freeze (backgrounding suspends JS)
//   Return events (pageshow / resume) never strike: they close an absence
//   that the leave event already counted.
//   - viewport width-ratio heuristic (split-screen detection)
//   - viewport height-growth rule (recents/overlay preview that dismisses
//     the keyboard while the page stays visible and focused)
//  Note: iOS uses anticheat-ios.js instead — Safari's Page
//  Lifecycle events don't fire reliably there, so iOS relies on
//  the server heartbeat gap plus the timer freeze detection.
// ============================================================

function antiCheatIsAndroidMobile() {
    const ua = navigator.userAgent || '';
    if (/iphone|ipad|ipod/i.test(ua)) return false;
    if (/ipad/i.test(ua)) return false;
    // iPadOS masquerades as Macintosh with touch support
    if (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1) return false;
    return /android|mobile/i.test(ua);
}

window.AntiCheatPlatforms = window.AntiCheatPlatforms || [];
window.AntiCheatPlatforms.push({
    init: function () {
        if (!antiCheatIsAndroidMobile()) return;

        // ---- Page Visibility API: app switch / home screen / tab switch ----
        document.addEventListener("visibilitychange", function () {
            if (shouldSkipAntiCheat()) return;

            if (document.hidden) {
                reportCheating('visibility_hidden');
            }
        });

        // ---- pagehide: page unloading or hidden (app switch / navigation) ----
        window.addEventListener("pagehide", function () {
            if (shouldSkipAntiCheat()) return;
            reportCheating('page_hide');
        });

        // ---- Page Lifecycle: freeze (backgrounding) ----
        // "freeze" fires when the browser is about to suspend JS. No strike on
        // pageshow/resume: they close the same absence that the leave event struck.
        document.addEventListener("freeze", function () {
            if (shouldSkipAntiCheat()) return;
            reportCheating('page_freeze');
        });

        // ---- Viewport heuristics: app-overlay preview + split-screen ----
        const vv = window.visualViewport;
        if (!vv) return; // Not supported in very old browsers

        let lastReportedRatio = 1;
        // Capture initial viewport dimensions to distinguish keyboard from split-screen
        const initialWidth = vv.width;
        let lastViewportHeight = vv.height;
        let lastOverlayReportAt = 0;
        // The height with no soft keyboard: the tallest height seen so far. The
        // overlay rule needs a real keyboard-close -> full-restoration pair;
        // an IME toolbar/candidate bar that grows the viewport while the
        // keyboard stays open must not look like a dismissal.
        let fullViewportHeight = vv.height;
        let keyboardOpenedAt = 0; // last time the viewport was >=80 px below full
        // Rotation, pinch-zoom and fullscreen each resize the visual viewport for a
        // legitimate reason. Each one re-baselines the height rule instead of feeding
        // it a growth, so track the PREVIOUS state (not the state at page load).
        let lastOrientation = currentOrientation();
        let lastScale = vv.scale;
        let lastFullscreenAt = 0;

        function currentOrientation() {
            return screen.orientation?.type || window.orientation;
        }

        function resetViewportBaseline(orientation) {
            lastViewportHeight = vv.height;
            lastScale = vv.scale;
            lastOrientation = orientation;
        }

        // Entering fullscreen hides the browser chrome, which grows the viewport.
        function onFullscreenChange() {
            lastFullscreenAt = Date.now();
            lastViewportHeight = vv.height;
            // new geometry: forget any keyboard state measured before the change
            fullViewportHeight = vv.height;
            keyboardOpenedAt = 0;
        }
        document.addEventListener('fullscreenchange', onFullscreenChange);
        document.addEventListener('webkitfullscreenchange', onFullscreenChange);

        function checkViewportRatio() {
            // paused/finished/modal/file-picker: keep the baseline fresh, never report
            if (shouldSkipAntiCheat()) {
                fullViewportHeight = vv.height;
                keyboardOpenedAt = 0;
                resetViewportBaseline(currentOrientation());
                return;
            }

            const orientation = currentOrientation();
            const orientationChanged = orientation !== lastOrientation;
            const scaleChanged = Math.abs(vv.scale - lastScale) > 0.01;
            const fullscreenRecent = Date.now() - lastFullscreenAt < 2000;

            // Rotate / pinch-zoom / fullscreen: the viewport legitimately changes size
            // and will settle at a new height. Re-baseline and return — measuring
            // across the transition would read the restored height as a growth.
            if (orientationChanged || scaleChanged || fullscreenRecent || Math.abs(vv.scale - 1) > 0.01) {
                fullViewportHeight = vv.height;
                keyboardOpenedAt = 0;
                resetViewportBaseline(orientation);
                return;
            }

            // A recents/overlay preview can dismiss the keyboard while the page stays
            // visible and focused: the viewport grows. Ignore when the student is typing
            // an answer (keyboard open/close is legitimate then).
            //
            // Only a real keyboard close counts as an overlay peek: the keyboard must
            // first have shrunk the viewport, and the growth must restore it near the
            // full height. Otherwise the IME toolbar/candidate bar resizing while the
            // keyboard is still open (Android, IME-heavy essays) reads as a dismissal.
            const heightDelta = vv.height - lastViewportHeight;
            const shrunkFromFull = fullViewportHeight - vv.height;
            const keyboardWasOpen = keyboardOpenedAt > 0;

            // Keyboard open: remember it. The IME toolbar/candidate bar can grow the
            // viewport while the keyboard is still open; that is not a dismissal.
            if (shrunkFromFull >= 80) {
                keyboardOpenedAt = Date.now();
            } else if (shrunkFromFull <= 0) {
                // Chrome/URL bar collapsed: this is the new no-keyboard reference.
                fullViewportHeight = vv.height;
            }

            const restoredToFull = vv.height >= fullViewportHeight - 60;
            if (keyboardWasOpen
                && restoredToFull
                && heightDelta >= 80
                && !document.hidden
                && document.hasFocus()
                && !recentlyTypingInAnswer(1500)
                && !recentPagePointer(700)
                // the keyboard close alone is ambiguous (back button vs. peek);
                // a recents/Lens peek also blurs the window
                && recentWindowBlur(3000)) {
                // one strike per animation: the height can grow across several ticks
                const now = Date.now();
                if (now - lastOverlayReportAt >= 2000) {
                    lastOverlayReportAt = now;
                    reportCheating('viewport_overlay');
                }
            }
            // The keyboard is gone (or the gesture was compensated): consume the flag so a
            // later URL-bar/toolbar growth cannot reuse the same keyboard-open event.
            if (restoredToFull) keyboardOpenedAt = 0;
            resetViewportBaseline(orientation);

            // Skip the width heuristic if user is actively typing — virtual keyboard resizes the viewport
            if (isInteractingWithInput()) return;

            // Use screen.availWidth for more accurate comparison (excludes system UI)
            const screenWidth = screen.availWidth || screen.width;
            const widthRatio = vv.width / screenWidth;

            // Only check WIDTH ratio — virtual keyboard only shrinks height, not width.
            // Split-screen reduces the width. Also verify width actually changed from
            // initial (not just a height-only keyboard resize).
            const widthChanged = Math.abs(vv.width - initialWidth) > 50;

            if (widthRatio < 0.80 && lastReportedRatio >= 0.80 && widthChanged) {
                reportCheating('viewport_split_screen');
            }
            lastReportedRatio = widthRatio;
        }

        vv.addEventListener('resize', function () {
            // Delay to let the viewport settle (keyboard animation takes ~300ms)
            setTimeout(checkViewportRatio, 400);
        });

        // Also check on window resize as a fallback
        window.addEventListener('resize', function () {
            setTimeout(checkViewportRatio, 400);
        });
    }
});
