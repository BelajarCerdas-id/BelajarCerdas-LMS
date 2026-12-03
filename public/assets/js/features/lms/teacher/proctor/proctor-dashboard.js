// Proctor dashboard: overview of today's exams; open one exam (#ujian-ID) for a student table and controls.
// Laravel snapshot is the source of truth; WS events only update the view in place.
// Rows that changed blink: changed keys are collected between renders and applied after the DOM is rebuilt.
(function () {
    const root = document.getElementById('proctor-root');
    if (!root) return;

    const cfg = root.dataset;
    // Approver flag covers both unlock and entry-revocation; administrators only get unlock (backend grants that alone).
    const canApprove = cfg.canApprove === '1';
    const canApproveUnlock = canApprove || cfg.isAdmin === '1';
    const isGuru = cfg.isGuru === '1';
    // The page's own school segment: actions on cards without school context (legacy payloads) fall back to it.
    const pageSchool = { name: cfg.schoolName, id: cfg.schoolId };
    const students = new Map();    // "examId:userId" -> student row
    const assessments = new Map(); // assessment_id -> { assessment_id, assessment_title, time, state }
    // Live presence by attempt. Kept outside the rows because the socket's presence_snapshot
    // arrives right after open, while the async snapshot has not built the rows yet.
    const onlineIds = new Set();
    const lateQueue = [];
    let showingLate = false;
    let ws = null;
    let snapshotTimer = null;
    let renderTimer = null;
    // The token is issued per page load and scoped to the exams known then; a short-lived socket
    // reconnects with a fresh token so exams created after the page opened still deliver events.
    let tokenRefreshTimer = null;
    let hiddenSince = null; // epoch ms the tab was hidden; a long absence also forces a fresh token
    const TOKEN_REFRESH_MS = 4 * 60 * 1000; // well inside the 10-minute token TTL
    const LONG_HIDDEN_MS = 60 * 1000;
    let sortMode = 'status';
    let autoAdmit = false; // per-school auto-admit; older snapshots omit the field
    let autoStart = false; // per-school schedule auto-start; older snapshots omit the field
    // Row blinks are color-coded by cause: routine traffic is green, a cheating attempt flashes red.
    const blinkKinds = new Map(); // key -> 'heartbeat' | 'answer' | 'cheat'

    // Only one kind may be on a row at a time; the harness has no classList.remove, so strip by name.
    function clearBlinkClasses(row) {
        row.className = row.className.replace(/\bproctor-blink-(?:heartbeat|answer|cheat)\b/g, '').trim();
        delete row.dataset.blinkToken;
    }

    const REASONS = {
        devtools_open: 'membuka developer tools',
        visibility_hidden: 'pindah aplikasi',
        window_blur: 'keluar dari jendela ujian',
        tab_shortcut: 'menekan shortcut tab',
        reload_shortcut: 'memuat ulang halaman',
        heartbeat_gap: 'koneksi terputus',
        page_hide: 'meninggalkan halaman',
        fullscreen_exit: 'keluar dari layar penuh',
        clipboard_paste: 'menempel teks dari clipboard',
        clipboard_bulk_insert: 'teks ditempel sekaligus (clipboard keyboard)',
        page_freeze: 'halaman dibekukan',
        alt_or_ctrl_tab: 'shortcut pindah aplikasi',
        devtools_shortcut: 'shortcut developer tools',
        f11_shortcut: 'shortcut F11',
        windows_key: 'tombol Windows',
        viewport_split_screen: 'split-screen terdeteksi',
        viewport_overlay: 'perubahan tampilan (kemungkinan aplikasi lain)',
        grammarly_extension: 'ekstensi Grammarly',
        js_freeze_detected: 'halaman macet (JS freeze)',
    };
    const reasonLabel = (r) => REASONS[r] || 'aktivitas mencurigakan';

    // ---- per-card school context ----
    // The all-schools admin view (schoolId=0) carries school_partner_id/school_name on each
    // assessment; action endpoints need the assessment's real school per call. Older snapshots
    // have neither field and keep using the page globals.
    function schoolOf(a) {
        if (a && (a.school_partner_id != null || a.school_name != null)) return { name: a.school_name, id: a.school_partner_id };
        return pageSchool;
    }

    // The page's schoolName is interpolated raw into these paths, so card names follow the same convention.
    function actionBase(a) {
        const s = schoolOf(a);
        const template = cfg.actionBase || String(cfg.sessionUrl || '').replace(/\/assessments$/, '');
        return template.replace('{schoolName}', s.name).replace('{schoolId}', s.id);
    }

    // The all-schools view always labels the school; school-scoped users only see a label when
    // a card names a school other than their own.
    function foreignSchool(a) {
        if (!a.school_name) return false;
        return String(cfg.schoolId) === '0' || a.school_name !== cfg.schoolName;
    }

    const STATUS_LABEL = {
        waiting: 'Menunggu izin',
        denied: 'Ditolak',
        not_joined: 'Belum masuk',
        in_progress: 'Mengerjakan',
        cheating: 'Terkunci',
        submitted: 'Selesai',
        timeout: 'Waktu habis',
    };

    const STATE_BADGE = {
        not_started: ['Belum dimulai', 'bg-gray-100 text-gray-700'],
        running: ['Berjalan', 'bg-green-100 text-green-800'],
        paused: ['Dijeda', 'bg-amber-100 text-amber-800'],
        stopped: ['Dihentikan', 'bg-red-100 text-red-800'],
    };

    const setStatus = (t) => { document.getElementById('proctor-status').textContent = t; };

    async function api(url, options = {}) {
        const res = await fetch(url, {
            ...options,
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf, 'Content-Type': 'application/json', ...(options.headers || {}) },
            credentials: 'same-origin',
        });
        const body = await res.json().catch(() => ({}));
        return { ok: res.ok, status: res.status, body };
    }

    // Snapshots are throttled, not debounced: a burst of events must not postpone the refresh forever.
    function scheduleSnapshot() {
        if (snapshotTimer) return;
        snapshotTimer = setTimeout(() => { snapshotTimer = null; loadSnapshot(); }, 500);
    }

    function renderSoon() {
        if (renderTimer) return;
        renderTimer = setTimeout(() => { renderTimer = null; render(); }, 150);
    }

    // Status/notice and the live answering progress share the Info cell: a strike must not hide
    // "Menjawab 12/40", and an answer save must not hide the last violation.
    function noticeOf(s) {
        const parts = [];
        if (s.attempt_paused && s.status === 'in_progress') parts.push('Dijeda guru (khusus siswa ini)');
        else if (s.status === 'cheating') parts.push(s.unlock_request_id ? 'Menunggu persetujuan buka kunci' : 'Terkunci');
        else if (s.status === 'waiting') parts.push('Menunggu izin masuk dari guru');
        else if (s.status === 'denied') parts.push(s.revocation_pending ? 'Menunggu PIC menyetujui pembatalan tolakan' : 'Tidak diizinkan mengikuti ujian ini');
        else if (s.notice) parts.push(s.notice);
        else if (s.count) parts.push(`Pindah tab (${s.count}/${s.limit})`);
        if (s.answerInfo) parts.push(s.answerInfo);
        if (s.awayInfo) parts.push(s.awayInfo);
        return parts.filter(Boolean).join(' · ');
    }

    let filterDate = null; // null -> today, the server default
    // The 30 s safety poll must not rebuild the DOM (and the buttons under the cursor) when nothing changed.
    let lastSnapshotJson = null;

    async function loadSnapshot() {
        const url = filterDate ? `${cfg.snapshotUrl}?date=${encodeURIComponent(filterDate)}` : cfg.snapshotUrl;
        const { ok, body } = await api(url);
        if (!ok) return setStatus('Gagal memuat data siswa.');
        const json = JSON.stringify(body);
        if (json === lastSnapshotJson) {
            // unchanged payload: never re-trigger a blink, but drop classes whose window has ended
            document.querySelectorAll('.proctor-blink-heartbeat, .proctor-blink-answer, .proctor-blink-cheat').forEach((row) => {
                if (!blinkKinds.has(row.dataset.studentKey)) clearBlinkClasses(row);
            });
            return;
        }
        lastSnapshotJson = json;
        applySnapshot(body);
        render();
    }

    // ---- date filter: today by default; snapshot and timeline both accept ?date= ----

    function setDateFilter(value) {
        // Invalid or cleared input simply refetches with the default.
        filterDate = /^\d{4}-\d{2}-\d{2}$/.test(value || '') && !Number.isNaN(new Date(`${value}T00:00:00Z`).getTime())
            ? value
            : null;
        lastSnapshotJson = null; // an equal payload for another date is still a different view
        const link = document.getElementById('proctor-timeline-link');
        if (link) link.href = filterDate ? `${cfg.timelineUrl}?date=${encodeURIComponent(filterDate)}` : cfg.timelineUrl;
        loadSnapshot();
    }

    function setupDateFilter() {
        const input = document.getElementById('proctor-date');
        if (!input) return;
        input.addEventListener('change', () => setDateFilter(input.value));
    }

    // Snapshot-side mirror of the WS violation toasts. `before` is the last local row (which live
    // events mutate), so a strike that already toasted does not toast again on the next snapshot.
    function snapshotToast(before, after) {
        if (!before) {
            if (after.status === 'cheating') enqueueToast(after.attempt_id || after.key, after.student_name || 'Siswa', 'Terkunci');
            return;
        }
        if (before.status !== 'cheating' && after.status === 'cheating') {
            enqueueToast(after.attempt_id || after.key, after.student_name || 'Siswa', 'Terkunci');
        } else if ((after.count || 0) > (before.count || 0)) {
            enqueueToast(after.attempt_id || after.key, after.student_name || 'Siswa', `Pindah tab (${after.count}/${after.limit})`);
        }
    }

    function applySnapshot(body) {
        const next = new Map();
        assessments.clear();
        autoAdmit = !!body.auto_admit;
        autoStart = !!body.auto_start;
        body.assessments.forEach((a) => assessments.set(a.assessment_id, a));
        body.students.forEach((s) => next.set(s.key, s));

        for (const [key, before] of students) {
            const after = next.get(key);
            if (after && rowChanged(before, after)) {
                // a row that just got locked is a cheating event, everything else is routine
                blinkKinds.set(key, after.status === 'cheating' && before.status !== 'cheating' ? 'cheat' : 'answer');
            } else if (!after) blinkKinds.delete(key);
            // A missed frame must not cost the teacher the toast: the snapshot is a fallback for
            // the WS path. Counts compare against the last snapshot, so an event already counted
            // locally (strike sets s.count) stays silent here.
            if (after) snapshotToast(before, after);
        }
        for (const [key, after] of next) {
            if (students.has(key)) continue;
            blinkKinds.set(key, 'answer');
            // a locked student already in the snapshot when the page (re)loads still deserves a toast
            if (after.status === 'cheating') snapshotToast(null, after);
        }
        const notices = new Map([...students].filter(([, s]) => s.notice).map(([k, s]) => [k, s.notice]));
        // answering progress is only known from live events, so a snapshot must not wipe it
        const progress = new Map([...students].filter(([, s]) => s.answerInfo).map(([k, s]) => [k, s.answerInfo]));
        // focus-loss duration also only comes from live events
        const away = new Map([...students].filter(([, s]) => s.awayInfo).map(([k, s]) => [k, s.awayInfo]));
        // presence is a live socket fact too: the snapshot has no such field, so without this
        // merge the poll would silently drop "Online" until the next connect/disconnect
        const presence = new Map([...students]
            .filter(([, s]) => s.online || s.presenceAt)
            .map(([k, s]) => [k, { online: s.online, presenceAt: s.presenceAt }]));
        students.clear();
        next.forEach((v, k) => students.set(k, {
            ...v, notice: notices.get(k), answerInfo: progress.get(k), awayInfo: away.get(k), ...(presence.get(k) || {}),
            // a row created after the presence_snapshot frame is already Online: the set outlives the rows
            online: onlineIds.has(v.attempt_id) || !!(presence.get(k) || {}).online,
        }));
    }

    function rowChanged(a, b) {
        const keys = ['status', 'count', 'limit', 'last_heartbeat_at', 'unlock_request_id', 'entry_request_id', 'attempt_paused'];
        return keys.some((k) => (a[k] ?? null) !== (b[k] ?? null));
    }

    // ---- navigation: overview or one exam, kept in the URL hash so a reload stays on the same exam ----

    function openedExam() {
        const m = location.hash.match(/^#ujian-(\d+)$/);
        return m ? assessments.get(Number(m[1])) || null : null;
    }

    function render() {
        const box = document.getElementById('proctor-cards');
        box.replaceChildren();
        // schedule auto-start is school-wide, so the banner shows on both views
        if (autoStart) box.append(text('span', 'Dibuka otomatis sesuai jadwal — tanpa Mulai guru',
            'inline-block w-max text-xs px-2 py-1 rounded-full bg-blue-100 text-blue-800', 'auto-start-badge'));
        const exam = openedExam();
        box.append(exam ? examDetailEl(exam) : dashboardEl());
        applyBlink();
    }

    // Re-render replaces the DOM; blinking is a CSS animation that restarts when the node is created.
    // A row can blink again without being rebuilt, so each blink re-applies the class with a forced
    // reflow and stamps a token: the cleanup timer must not strip a class added by a later blink.
    let blinkSeq = 0;

    function markBlink(row, kind = 'answer') {
        // only one kind per row: clear every variant before adding the current one
        clearBlinkClasses(row);
        void row.offsetWidth;
        blinkSeq += 1;
        row.dataset.blinkToken = String(blinkSeq);
        row.classList.add(`proctor-blink-${kind}`);
        return row.dataset.blinkToken;
    }

    function applyBlink() {
        if (!blinkKinds.size) return;
        const tokens = new Map();
        blinkKinds.forEach((kind, key) => {
            const row = document.querySelector(`[data-student-key="${CSS.escape(key)}"]`);
            if (row) tokens.set(row, markBlink(row, kind));
        });
        // schedule even when no row matched (overview open, another exam): otherwise the keys leak
        setTimeout(() => {
            tokens.forEach((token, row) => {
                if (row.dataset.blinkToken !== token) return;
                clearBlinkClasses(row);
            });
            blinkKinds.clear();
        }, 4000);
    }

    function openExam(id) { location.hash = `ujian-${id}`; }
    function backToDashboard() { location.hash = ''; }

    function dashboardEl() {
        const wrap = document.createElement('div');
        wrap.className = 'space-y-6';
        const all = [...assessments.values()];

        const waiting = [...students.values()].filter((s) => s.status === 'waiting').length;
        const locked = [...students.values()].filter((s) => s.status === 'cheating').length;
        const working = [...students.values()].filter((s) => s.status === 'in_progress').length;
        wrap.append(statRow([
            ['Ujian hari ini', all.length],
            ['Sedang berjalan', all.filter((a) => a.state === 'running').length],
            ['Menunggu masuk', waiting],
            ['Terkunci', locked],
            ['Mengerjakan', working],
        ]));

        if (all.length === 0) {
            wrap.append(text('p', 'Tidak ada ujian yang dijadwalkan hari ini.', 'text-gray-500 text-sm'));
            return wrap;
        }

        const grid = document.createElement('div');
        grid.className = 'grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4';
        all.forEach((a) => grid.append(examTileEl(a)));
        wrap.append(grid);
        return wrap;
    }

    function statRow(items) {
        const row = document.createElement('div');
        row.className = 'grid grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-4';
        items.forEach(([label, value]) => {
            const box = document.createElement('div');
            box.className = 'rounded-xl bg-gray-50 border border-gray-200 p-4';
            box.append(text('p', label, 'text-xs text-gray-500'));
            box.append(text('p', String(value), 'text-2xl font-bold text-gray-800 mt-1'));
            row.append(box);
        });
        return row;
    }

    function examStats(a) {
        const rows = [...students.values()].filter((s) => s.assessment_id === a.assessment_id);
        return {
            rows,
            waiting: rows.filter((s) => s.status === 'waiting'),
            working: rows.filter((s) => s.status === 'in_progress').length,
            locked: rows.filter((s) => s.status === 'cheating').length,
            finished: rows.filter((s) => s.status === 'submitted' || s.status === 'timeout').length,
        };
    }

    function examTileEl(a) {
        const s = examStats(a);
        const el = document.createElement('div');
        el.setAttribute('role', 'button');
        el.tabIndex = 0;
        el.className = 'cursor-pointer rounded-2xl border border-gray-200 bg-white p-5 shadow-sm hover:shadow-lg hover:-translate-y-0.5 transition';
        el.addEventListener('click', () => openExam(a.assessment_id));
        el.addEventListener('keydown', (ev) => { if (ev.key === 'Enter') openExam(a.assessment_id); });

        const head = document.createElement('div');
        head.className = 'flex items-start justify-between gap-2';
        head.append(text('h3', a.assessment_title || 'Ujian', 'font-semibold text-gray-800'));
        const headBadges = document.createElement('div');
        headBadges.className = 'flex items-center gap-1';
        headBadges.append(stateBadge(a.state));
        // virtual_running: opened by the schedule, not by the teacher's Mulai button
        if (a.virtual_running) headBadges.append(virtualChip());
        head.append(headBadges);
        el.append(head);
        if (foreignSchool(a)) el.append(text('p', a.school_name, 'text-xs font-medium text-blue-700 mt-1', 'school-label'));
        el.append(text('p', a.time || '', 'text-xs text-gray-500 mt-1'));

        const mini = document.createElement('div');
        mini.className = 'grid grid-cols-4 gap-2 mt-4 text-center';
        [['Menunggu', s.waiting.length], ['Mengerjakan', s.working], ['Terkunci', s.locked], ['Selesai', s.finished]].forEach(([label, value]) => {
            const cell = document.createElement('div');
            cell.append(text('p', String(value), 'text-lg font-bold text-gray-800'));
            cell.append(text('p', label, 'text-[11px] text-gray-500'));
            mini.append(cell);
        });
        el.append(mini);
        el.append(text('p', 'Buka ujian →', 'mt-4 text-sm font-medium text-blue-700'));
        return el;
    }

    function stateBadge(state) {
        const [label, badge] = STATE_BADGE[state] || STATE_BADGE.not_started;
        return text('span', label, `shrink-0 text-xs px-2 py-1 rounded-full ${badge}`);
    }

    // marks an exam the schedule opened on its own, so it is not confused with a teacher-started one
    function virtualChip() {
        return text('span', 'jadwal', 'shrink-0 text-[10px] px-1.5 py-0.5 rounded-full bg-blue-50 text-blue-700 border border-blue-200', 'virtual-chip');
    }

    function examDetailEl(a) {
        const s = examStats(a);
        const wrap = document.createElement('div');
        wrap.className = 'space-y-6';

        const top = document.createElement('div');
        top.className = 'flex flex-wrap items-center justify-between gap-3';
        const titleBox = document.createElement('div');
        titleBox.append(button('← Semua ujian', 'bg-transparent text-blue-700 hover:underline px-0', backToDashboard));
        const title = document.createElement('div');
        title.className = 'flex flex-wrap items-center gap-2 mt-1';
        title.append(text('h2', a.assessment_title || 'Ujian', 'text-xl font-bold text-gray-800'));
        title.append(stateBadge(a.state));
        if (a.virtual_running) title.append(virtualChip());
        titleBox.append(title);
        titleBox.append(text('p', a.time || '', 'text-sm text-gray-500'));
        if (foreignSchool(a)) titleBox.append(text('p', a.school_name, 'text-xs font-medium text-blue-700', 'school-label'));
        top.append(titleBox);

        const actions = document.createElement('div');
        actions.className = 'flex flex-wrap gap-2';
        if (a.state === 'not_started') actions.append(button('Mulai ujian', 'bg-blue-600 hover:bg-blue-700 text-white', () => control(a, 'start')));
        if (a.state === 'running') actions.append(button('Jeda', 'bg-amber-500 hover:bg-amber-600 text-white', () => control(a, 'pause')));
        if (a.state === 'paused') actions.append(button('Lanjutkan', 'bg-blue-600 hover:bg-blue-700 text-white', () => control(a, 'resume')));
        if (a.state === 'running' || a.state === 'paused') actions.append(button('Hentikan', 'bg-red-600 hover:bg-red-700 text-white', () => confirmStop(a)));
        top.append(actions);
        wrap.append(top);

        wrap.append(statRow([
            ['Menunggu masuk', s.waiting.length],
            ['Mengerjakan', s.working],
            ['Terkunci', s.locked],
            ['Selesai', s.finished],
            ['Total siswa', s.rows.length],
        ]));

        // auto-admit may come from the school (snapshot top level) or per assessment
        const admitAuto = autoAdmit || !!a.auto_admit;
        if (s.waiting.length || admitAuto) wrap.append(waitingEl(a, s.waiting, admitAuto));
        wrap.append(tableEl(s.rows));
        return wrap;
    }

    function waitingEl(a, waiting, admitAuto) {
        const box = document.createElement('div');
        box.className = 'rounded-lg bg-amber-50 border border-amber-200 p-3 space-y-2';

        if (admitAuto) {
            box.append(text('span', 'Admisi otomatis aktif — siswa masuk tanpa persetujuan',
                'inline-block text-xs px-2 py-0.5 rounded-full bg-green-100 text-green-800', 'auto-admit-notice'));
        }
        if (waiting.length) box.append(text('p', `Menunggu masuk: ${waiting.length} siswa`, 'text-sm font-medium text-amber-800'));

        if (a.state !== 'running') {
            const note = a.state === 'paused' ? 'Izin masuk ditangguhkan selama ujian dijeda.' : 'Siswa diperiksa setelah ujian dimulai.';
            box.append(text('p', note, 'text-xs text-amber-700'));
            return box;
        }

        waiting.forEach((e) => {
            const row = document.createElement('div');
            row.className = 'flex flex-wrap items-center justify-between gap-2';
            row.append(text('span', e.student_name, 'text-sm text-gray-800'));
            const actions = document.createElement('div');
            actions.className = 'flex gap-2';
            actions.append(button('Izinkan', 'bg-green-600 hover:bg-green-700 text-white', () => decideEntries([{ request_id: e.entry_request_id, approve: true }], a)));
            actions.append(button('Tolak', 'bg-gray-200 hover:bg-gray-300 text-gray-800', () => decideEntries([{ request_id: e.entry_request_id, approve: false }], a)));
            row.append(actions);
            box.append(row);
        });
        return box;
    }

    // ---- student list (table) ----

    const STATUS_ORDER = { cheating: 0, waiting: 1, in_progress: 2, denied: 3, not_joined: 4, submitted: 5, timeout: 6 };

    function tableEl(rows) {
        const wrap = document.createElement('div');
        wrap.className = 'overflow-x-auto';
        if (rows.length === 0) {
            wrap.append(text('p', 'Belum ada siswa pada kelas ujian ini.', 'text-gray-500 text-sm py-2'));
            return wrap;
        }

        const sortSel = document.createElement('select');
        sortSel.className = 'mb-2 border border-gray-300 rounded-lg px-2 py-1 text-sm';
        sortSel.append(new Option('Urutkan: status', 'status'), new Option('Urutkan: nama', 'name'), new Option('Urutkan: waktu terakhir aktif', 'heartbeat'));
        sortSel.value = sortMode;
        sortSel.addEventListener('change', () => { sortMode = sortSel.value; render(); });

        const table = document.createElement('table');
        table.className = 'w-full text-sm';
        const head = document.createElement('tr');
        head.className = 'text-left text-gray-500 border-b border-gray-200';
        [['Siswa', 'name'], ['Status', 'status'], ['Info', null], ['Terakhir aktif', 'heartbeat'], ['Aksi', null]].forEach(([label, mode]) => {
            const th = document.createElement('th');
            th.className = 'py-2 pr-3 cursor-pointer hover:text-gray-800';
            th.textContent = label;
            if (mode) {
                th.addEventListener('click', () => { sortMode = mode; render(); });
                if (sortMode === mode) th.className += ' text-gray-800';
            }
            head.append(th);
        });
        const thead = document.createElement('thead');
        const headerWrap = document.createElement('div');
        headerWrap.append(sortSel, table);
        thead.append(head);
        table.append(thead);

        const tbody = document.createElement('tbody');
        sortedRows(rows).forEach((s) => tbody.append(rowEl(s)));
        table.append(tbody);
        wrap.append(headerWrap);
        return wrap;
    }

    function sortedRows(rows) {
        const copy = [...rows];
        if (sortMode === 'name') copy.sort((a, b) => a.student_name.localeCompare(b.student_name));
        else if (sortMode === 'heartbeat') {
            copy.sort((a, b) => (b.last_heartbeat_at ?? '').localeCompare(a.last_heartbeat_at ?? ''));
        } else {
            copy.sort((a, b) => (STATUS_ORDER[a.status] ?? 9) - (STATUS_ORDER[b.status] ?? 9) || a.student_name.localeCompare(b.student_name));
        }
        return copy;
    }

    function rowEl(s) {
        const tr = document.createElement('tr');
        tr.className = 'border-b border-gray-100';
        tr.dataset.studentKey = s.key;

        const name = document.createElement('td');
        name.className = 'py-2 pr-3 font-medium text-gray-800';
        name.textContent = s.student_name;
        tr.append(name);

        const st = document.createElement('td');
        st.className = 'py-2 pr-3';
        st.append(text('span', STATUS_LABEL[s.status] || s.status, `text-xs px-2 py-1 rounded-full ${s.status === 'cheating' ? 'bg-red-100 text-red-800' : s.status === 'in_progress' ? 'bg-green-100 text-green-800' : s.status === 'waiting' ? 'bg-amber-100 text-amber-800' : 'bg-gray-100 text-gray-700'}`));
        tr.append(st);

        const info = document.createElement('td');
        info.className = 'py-2 pr-3 text-gray-600';
        info.textContent = noticeOf(s);
        tr.append(info);

        const hb = document.createElement('td');
        hb.className = 'py-2 pr-3 text-gray-600 whitespace-nowrap';
        hb.textContent = heartbeatLabel(s);
        hb.title = heartbeatTitle(s);
        tr.append(hb);

        const actions = document.createElement('td');
        actions.className = 'py-2 pr-3';
        actions.append(actionsBoxEl(s));
        tr.append(actions);
        return tr;
    }

    // Relative label; the absolute clock time stays in the cell's title tooltip.
    // Presence outranks it: a connected student reads "Online" no matter how old the last heartbeat is.
    function heartbeatLabel(s) {
        if (s.online) return 'Online';
        if (!s.last_heartbeat_at) return '—';
        var t = new Date(s.last_heartbeat_at).getTime();
        if (!isFinite(t)) return '—';
        var secs = Math.max(0, Math.round((Date.now() - t) / 1000));
        if (secs < 60) return `${secs} dtk lalu`;
        var mins = Math.floor(secs / 60);
        if (mins < 60) return `${mins} mnt lalu`;
        var hours = Math.floor(mins / 60);
        if (hours < 24) return `${hours} jam lalu`;
        return new Date(t).toLocaleDateString('id-ID');
    }

    function heartbeatTitle(s) {
        return s.last_heartbeat_at ? new Date(s.last_heartbeat_at).toLocaleString('id-ID') : '';
    }

    function actionsBoxEl(s) {
        const box = document.createElement('div');
        box.className = 'flex flex-wrap gap-2';
        box.dataset.role = 'actions';
        if (s.entry_request_id && openedExam()?.state === 'running') {
            const exam = assessments.get(s.assessment_id);
            box.append(button('Izinkan', 'bg-green-600 hover:bg-green-700 text-white', () => decideEntries([{ request_id: s.entry_request_id, approve: true }], exam)));
            box.append(button('Tolak', 'bg-gray-200 hover:bg-gray-300 text-gray-800', () => decideEntries([{ request_id: s.entry_request_id, approve: false }], exam)));
        } else if (s.status === 'cheating') {
            if (s.unlock_request_id && s.unlock_expires_at && new Date(s.unlock_expires_at) > Date.now()) {
                if (canApproveUnlock) {
                    box.append(button('Setujui', 'bg-green-600 hover:bg-green-700 text-white', () => resolveUnlock(s, 'approve')));
                    box.append(button('Tolak', 'bg-gray-200 hover:bg-gray-300 text-gray-800', () => resolveUnlock(s, 'deny')));
                    // fixed width: the digits dropping (30 -> 9) must not reflow the row and slide the buttons
                    const left = Math.ceil((new Date(s.unlock_expires_at).getTime() - Date.now()) / 1000);
                    const span = text('span', `Sisa ${Math.max(0, left)} detik`,
                        'text-sm text-amber-700 self-center whitespace-nowrap tabular-nums text-right w-30 shrink-0', 'countdown');
                    box.append(span);
                    box.dataset.expiresAt = new Date(s.unlock_expires_at).getTime();
                }
            } else {
                box.append(button('Minta buka kunci', 'bg-blue-600 hover:bg-blue-700 text-white', () => requestUnlock(s)));
            }
        } else if (s.status === 'denied') {
            if (s.revocation_pending) {
                if (canApprove) {
                    box.append(button('Setujui', 'bg-green-600 hover:bg-green-700 text-white', () => decideRevocation(s, true)));
                    box.append(button('Tolak', 'bg-gray-200 hover:bg-gray-300 text-gray-800', () => decideRevocation(s, false)));
                }
            } else if (isGuru) {
                box.append(button('Minta pembatalan tolakan', 'bg-blue-600 hover:bg-blue-700 text-white', () => requestRevocation(s)));
            }
        } else if (s.status === 'in_progress' && openedExam()?.state === 'running') {
            if (s.attempt_paused) {
                box.append(button('Lanjutkan', 'bg-blue-600 hover:bg-blue-700 text-white', () => controlAttempt(s, 'resume')));
            } else {
                box.append(button('Jeda', 'bg-amber-500 hover:bg-amber-600 text-white', () => controlAttempt(s, 'suspend')));
                box.append(button('Hentikan', 'bg-red-600 hover:bg-red-700 text-white', () => confirmTerminate(s)));
            }
        }
        return box;
    }

    function button(label, classes, onClick) {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = `px-3 py-1.5 rounded-lg text-sm font-medium whitespace-nowrap ${classes}`;
        b.textContent = label;
        b.addEventListener('click', onClick);
        return b;
    }

    function text(tag, value, className, role) {
        const el = document.createElement(tag);
        el.textContent = value;
        if (className) el.className = className;
        if (role) el.dataset.role = role;
        return el;
    }

    // ---- exam session: start, pause, resume, stop ----

    async function control(a, action) {
        const { ok, body } = await api(`${actionBase(a)}/assessments/${a.assessment_id}/${action}`, { method: 'POST' });
        if (!ok) return alert(body.message || 'Aksi gagal.');

        a.state = body.state;
        if (action === 'start') {
            render();
            return showChecklist(a);
        }
        render();
    }

    function confirmStop(a) {
        Swal.fire({
            icon: 'warning',
            title: 'Hentikan ujian?',
            text: 'Ujian berakhir untuk semua siswa yang sedang mengerjakan. Jawaban yang sudah tersimpan akan dikirim otomatis.',
            showCancelButton: true,
            confirmButtonText: 'Ya, hentikan',
            cancelButtonText: 'Batal',
            confirmButtonColor: '#dc2626',
        }).then((res) => {
            if (res.isConfirmed) control(a, 'stop');
        });
    }

    // Everyone waiting is listed and checked; unchecking a student denies them.
    function showChecklist(a) {
        const waiting = [...students.values()].filter((s) => s.assessment_id === a.assessment_id && s.status === 'waiting');
        if (waiting.length === 0) {
            return Swal.fire({
                icon: 'info',
                title: 'Ujian dimulai',
                text: 'Belum ada siswa yang menunggu. Siswa yang masuk setelah ini akan muncul satu per satu.',
            });
        }

        const list = document.createElement('div');
        list.className = 'text-left max-h-80 overflow-y-auto space-y-2';
        waiting.forEach((e) => {
            const label = document.createElement('label');
            label.className = 'flex items-center gap-2 text-sm text-gray-800';
            const box = document.createElement('input');
            box.type = 'checkbox';
            box.checked = true;
            box.dataset.requestId = e.entry_request_id;
            label.append(box, document.createTextNode(e.student_name));
            list.append(label);
        });

        Swal.fire({
            title: `Izinkan siswa masuk: ${a.assessment_title}`,
            html: list,
            confirmButtonText: 'Terapkan',
            allowOutsideClick: false,
        }).then((res) => {
            if (!res.isConfirmed) return;
            decideEntries(waiting.map((e) => ({
                request_id: e.entry_request_id,
                approve: list.querySelector(`[data-request-id="${e.entry_request_id}"]`).checked,
            })), a);
        });
    }

    // Students who arrive after the exam started get one modal each.
    function queueLate(e) {
        lateQueue.push(e);
        showNextLate();
    }

    function showNextLate() {
        if (showingLate) return;
        const e = lateQueue.shift();
        if (!e) return;
        const row = [...students.values()].find((s) => s.user_id === e.user_id && s.assessment_id === e.assessment_id && s.status === 'waiting');
        if (!row) return showNextLate();

        showingLate = true;
        const title = assessments.get(e.assessment_id)?.assessment_title || 'ujian';
        Swal.fire({
            icon: 'question',
            title: 'Siswa terlambat',
            text: `${row.student_name} ingin masuk ${title} yang sudah dimulai.`,
            showConfirmButton: true,
            showDenyButton: true,
            confirmButtonText: 'Izinkan',
            denyButtonText: 'Tolak',
            allowOutsideClick: false,
            allowEscapeKey: false,
        }).then(async (res) => {
            if (res.isConfirmed || res.isDenied) {
                await decideEntries([{ request_id: row.entry_request_id, approve: res.isConfirmed }], assessments.get(row.assessment_id));
            }
            showingLate = false;
            showNextLate();
        });
    }

    async function decideEntries(decisions, a) {
        const { ok, body } = await api(`${actionBase(a)}/entries/decide`, { method: 'POST', body: JSON.stringify({ decisions }) });
        if (!ok) alert(body.message || 'Keputusan gagal disimpan.');
        scheduleSnapshot();
    }

    // ---- unlock (strike-locked students) ----

    async function requestUnlock(s) {
        const { ok, body } = await api(`${actionBase(assessments.get(s.assessment_id))}/attempts/${s.attempt_id}/unlock-requests`, { method: 'POST' });
        if (!ok) return alert(body.message || 'Permintaan gagal dikirim.');
        scheduleSnapshot();
    }

    async function resolveUnlock(s, action) {
        const { ok, body } = await api(`${actionBase(assessments.get(s.assessment_id))}/unlock-requests/${s.unlock_request_id}/${action}`, { method: 'POST' });
        if (!ok) alert(body.message || 'Permintaan gagal diproses.');
        scheduleSnapshot();
    }

    // ---- entry-denial revocation (guru requests, PIC decides) ----

    async function requestRevocation(s) {
        const { ok, body } = await api(`${actionBase(assessments.get(s.assessment_id))}/entries/${s.denied_entry_id}/revoke-requests`, { method: 'POST' });
        if (!ok) return alert(body.message || 'Permintaan gagal dikirim.');
        scheduleSnapshot();
    }

    async function decideRevocation(s, approve) {
        const { ok, body } = await api(`${actionBase(assessments.get(s.assessment_id))}/entry-revocations/${s.denied_entry_id}/${approve ? 'approve' : 'deny'}`, { method: 'POST' });
        if (!ok) alert(body.message || 'Permintaan gagal diproses.');
        scheduleSnapshot();
    }

    // ---- per-student controls: suspend, resume, terminate ----
    async function controlAttempt(s, action) {
        const { ok, body } = await api(`${actionBase(assessments.get(s.assessment_id))}/attempts/${s.attempt_id}/${action}`, { method: 'POST' });
        if (!ok) return alert(body.message || 'Aksi gagal.');
        s.attempt_paused = action === 'suspend';
        renderSoon();
        scheduleSnapshot();
    }

    function confirmTerminate(s) {
        Swal.fire({
            icon: 'warning',
            title: 'Hentikan ujian siswa ini?',
            text: `${s.student_name} akan dihentikan waktunya dan jawaban tersimpan dikirim otomatis.`,
            showCancelButton: true,
            confirmButtonText: 'Ya, hentikan',
            cancelButtonText: 'Batal',
            confirmButtonColor: '#dc2626',
        }).then((res) => {
            if (res.isConfirmed) controlAttempt(s, 'terminate');
        });
    }

    // "Terakhir aktif" ticks every second: only the visible cells are rewritten, never the table.
    setInterval(() => {
        document.querySelectorAll('[data-student-key]').forEach((tr) => {
            const s = students.get(tr.dataset.studentKey);
            const cell = tr.children[3];
            if (!s || !cell) return;
            cell.textContent = heartbeatLabel(s);
            cell.title = heartbeatTitle(s);
        });
    }, 1000);

    // Countdown for pending unlock requests; the server enforces the deadline, this only shows it.
    setInterval(() => {
        document.querySelectorAll('[data-role="actions"][data-expires-at]').forEach((box) => {
            const left = Math.ceil((Number(box.dataset.expiresAt) - Date.now()) / 1000);
            const label = box.querySelector('[data-role="countdown"]');
            if (!label) return;
            if (left <= 0) return scheduleSnapshot();
            label.textContent = `Sisa ${left} detik`;
        });
    }, 500);

    // ---- live violation toasts: WS only, never a snapshot ----
    // One container, created by the first toast so an idle dashboard adds no node.
    let toastBox = null;
    const toasts = [];
    // Per attempt, only the latest message survives; a strike followed by a block shows "Terkunci".
    const toastQueue = new Map(); // attempt_id -> { name, message }
    let toastTimer = null;
    const TOAST_LIFETIME = 4000;
    const TOAST_GAP = 1000;
    const TOAST_MAX = 4;

    // A hidden or unfocused tab must not pop toasts nobody sees: queue them and wait for focus.
    function pageActive() {
        return !document.hidden && (typeof document.hasFocus !== 'function' || document.hasFocus());
    }

    function enqueueToast(attemptId, name, message) {
        // re-insert so Map order reflects recency: the cap drops the oldest attempt, not the oldest key
        if (toastQueue.has(attemptId)) toastQueue.delete(attemptId);
        toastQueue.set(attemptId, { name, message });
        if (!pageActive()) return;
        if (toastTimer) clearTimeout(toastTimer);
        toastTimer = setTimeout(flushToasts, TOAST_GAP);
    }

    function flushToasts() {
        toastTimer = null;
        // the page may have lost focus while the debounce ran: keep the queue for the focus resume
        if (!pageActive()) return;
        const items = [...toastQueue.values()].slice(-TOAST_MAX);
        toastQueue.clear();
        items.forEach((t) => pushToast(t.name, t.message));
    }

    // Focus returns: start the debounce again and let the buffered attempts through.
    function resumeToasts() {
        if (!toastQueue.size || !pageActive()) return;
        if (toastTimer) clearTimeout(toastTimer);
        toastTimer = setTimeout(flushToasts, TOAST_GAP);
    }

    function syncToasts() {
        toastBox.replaceChildren(...toasts);
    }

    function pushToast(name, message) {
        if (!toastBox) {
            toastBox = document.createElement('div');
            toastBox.id = 'proctor-toasts';
            toastBox.setAttribute('aria-live', 'polite');
            toastBox.style.cssText = 'position:fixed;top:1rem;right:1rem;z-index:60;display:flex;flex-direction:column;gap:.5rem;max-width:22rem;pointer-events:none;';
            (document.body || document.documentElement).appendChild(toastBox);
        }
        // the newest toast wins; the oldest visible one makes room
        if (toasts.length >= TOAST_MAX) toasts.shift();

        const card = document.createElement('div');
        card.className = 'rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 shadow-lg';
        card.dataset.role = 'proctor-toast';
        const who = document.createElement('span');
        who.className = 'font-semibold text-gray-900';
        who.textContent = name;
        const what = document.createElement('span');
        what.textContent = ` ${message}`;
        card.append(who, what);

        toasts.push(card);
        syncToasts();
        // a toast leaves on its own; the safety poll never touches it
        setTimeout(() => {
            const i = toasts.indexOf(card);
            if (i === -1) return;
            toasts.splice(i, 1);
            syncToasts();
        }, TOAST_LIFETIME);
    }

    // A saved answer is routine: refresh the row's cells and keep the progress in the Info cell.
    // No toast: only violations and locks are worth interrupting the teacher for.
    function answerSaved(e) {
        const row = e.attempt_id ? [...students.values()].find((s) => s.attempt_id === e.attempt_id) : null;
        if (!row) return; // another school/date: the next snapshot brings it in
        row.last_heartbeat_at = e.at || row.last_heartbeat_at;
        row.answerInfo = `Menjawab ${e.answered}/${e.total}${e.status_answer === 'draft' ? ' (draft)' : ''}`;
        blinkKinds.set(row.key, 'answer');
        refreshRow(row, false, 'answer'); // green blip + progress; no actions rebuild
    }

    function onEvent(e) {
        if (e.type === 'resync') return scheduleSnapshot();
        if (e.type === 'assessment_changed') return scheduleSnapshot();

        // exam-level pause/resume/stop have no attempt_id; per-student ones do
        if (['session_started', 'exam_paused', 'exam_resumed', 'exam_stopped'].includes(e.type) && !e.attempt_id) {
            const a = assessments.get(e.assessment_id);
            const next = { session_started: 'running', exam_paused: 'paused', exam_resumed: 'running', exam_stopped: 'stopped' }[e.type];
            if (a) { a.state = next; return renderSoon(); }
            return scheduleSnapshot();
        }
        if (e.type === 'entry_requested') {
            markBlinkByUser(e.assessment_id, e.user_id);
            if (assessments.get(e.assessment_id)?.state === 'running') queueLate(e);
            return scheduleSnapshot();
        }
        if (e.type === 'entry_resolved') {
            markBlinkByUser(e.assessment_id, e.user_id);
            return scheduleSnapshot();
        }

        if (['exam_paused', 'exam_resumed', 'exam_stopped'].includes(e.type) && e.attempt_id) {
            markBlinkByAttempt(e.attempt_id);
            return scheduleSnapshot();
        }

        // Unlock events carry their own payload, so the request row (buttons, countdown) and the
        // resolved row flip at once instead of waiting for the next snapshot.
        if (e.type === 'unlock_requested' || e.type === 'unlock_resolved') {
            const row = e.attempt_id ? [...students.values()].find((s) => s.attempt_id === e.attempt_id) : null;
            if (!row) return scheduleSnapshot();
            blinkKinds.set(row.key, 'answer');
            if (e.type === 'unlock_requested') {
                row.unlock_request_id = e.request_id;
                row.unlock_expires_at = e.expires_at;
            } else {
                if (e.status === 'approved') {
                    row.status = 'in_progress';
                    // strikes/blocks leave a stale notice that applySnapshot would keep re-importing
                    row.notice = null;
                }
                row.unlock_request_id = null;
                row.unlock_expires_at = null;
            }
            refreshRow(row, true);
            return scheduleSnapshot();
        }

        // Answer saves arrive per keystroke batch: throttle the toast, never reload the snapshot.
        if (e.type === 'answer_saved') return answerSaved(e);

        // On return the student reports how long it was away. Display only: the strike was already
        // recorded when they left, so no toast, no blink and no snapshot of its own.
        if (e.type === 'focus_duration') {
            const row = e.attempt_id ? [...students.values()].find((s) => s.attempt_id === e.attempt_id) : null;
            if (!row) return; // unknown attempt: nothing to update, the poll covers it
            const seconds = Number(e.duration_seconds);
            if (!Number.isFinite(seconds) || seconds < 0) return;
            row.awayInfo = `Keluar ${Math.round(seconds)} dtk`;
            return refreshRow(row, false, false);
        }

        // Presence is not traffic: no toast, no blink, no snapshot. The attempt joins the set even
        // when its row does not exist yet (a snapshot load may still be in flight).
        if (e.type === 'presence') {
            if (e.attempt_id != null) {
                if (e.online) onlineIds.add(e.attempt_id);
                else onlineIds.delete(e.attempt_id);
            }
            const row = e.attempt_id ? [...students.values()].find((s) => s.attempt_id === e.attempt_id) : null;
            if (!row) return;
            row.online = !!e.online;
            row.presenceAt = e.at || null;
            return refreshRow(row, false, false);
        }

        // Whole-roster presence on a proctor socket connect: replace the set, then rewrite only
        // the last-active cells (the 1 s label tick keeps running) instead of rebuilding the table.
        if (e.type === 'presence_snapshot') {
            onlineIds.clear();
            (e.online || []).forEach((p) => { if (p.attempt_id != null) onlineIds.add(p.attempt_id); });
            students.forEach((row) => { row.online = onlineIds.has(row.attempt_id); });
            document.querySelectorAll('[data-student-key]').forEach((tr) => {
                const s = students.get(tr.dataset.studentKey);
                const cell = tr.children[3];
                if (!s || !cell) return;
                cell.textContent = heartbeatLabel(s);
                cell.title = heartbeatTitle(s);
            });
            return;
        }

        const key = e.attempt_id ? [...students.values()].find((s) => s.attempt_id === e.attempt_id)?.key : null;
        if (!key) return scheduleSnapshot();

        const s = students.get(key);
        if (e.type === 'strike') {
            s.count = e.count;
            s.limit = e.limit;
            s.notice = `Pindah tab (${e.count}/${e.limit}): ${reasonLabel(e.reason)}`;
            blinkKinds.set(key, 'cheat');
            refreshRow(s, false, 'cheat');
            enqueueToast(e.attempt_id ?? key, s.student_name || 'Siswa', `Pindah tab (${e.count}/${e.limit}) · ${reasonLabel(e.reason)}`);
            // the server may flip the status to cheating once the limit is reached
            return scheduleSnapshot();
        }
        if (e.type === 'warning') {
            // no snapshot: a warning alone must not create traffic
            s.notice = `Peringatan: ${reasonLabel(e.reason)}`;
            blinkKinds.set(key, 'cheat');
            refreshRow(s, false, 'cheat');
            enqueueToast(e.attempt_id ?? key, s.student_name || 'Siswa', `Peringatan · ${reasonLabel(e.reason)}`);
            return;
        }
        if (e.type === 'blocked') {
            // keep the local count in step with the frame: a later snapshot with the same count stays silent
            s.count = e.count != null ? e.count : s.count;
            s.limit = e.limit != null ? e.limit : s.limit;
            s.notice = 'Terkunci';
            s.status = 'cheating';
            blinkKinds.set(key, 'cheat');
            refreshRow(s, true, 'cheat');
            enqueueToast(e.attempt_id ?? key, s.student_name || 'Siswa', 'Terkunci');
            return scheduleSnapshot();
        }
        if (e.type === 'heartbeat') {
            // keeps "Terakhir aktif" live without snapshots; a faint double green blip, not a strike flash
            s.last_heartbeat_at = e.at;
            blinkKinds.set(key, 'heartbeat');
            return refreshRow(s, false, 'heartbeat');
        }
        blinkKinds.set(key, 'answer');
        refreshRow(s);
    }

    function markBlinkByUser(assessmentId, userId) {
        const row = [...students.values()].find((s) => s.assessment_id === assessmentId && s.user_id === userId);
        if (row) blinkKinds.set(row.key, 'answer');
    }

    function markBlinkByAttempt(attemptId) {
        const row = [...students.values()].find((s) => s.attempt_id === attemptId);
        if (row) blinkKinds.set(row.key, 'answer');
    }

    // blink is false (no flash), or a kind: 'answer' for routine traffic, 'cheat' for violations.
    function refreshRow(s, withActions, blink = 'answer') {
        const tr = document.querySelector(`[data-student-key="${CSS.escape(s.key)}"]`);
        if (!tr) return renderSoon();

        const cells = tr.children;
        cells[2].textContent = noticeOf(s) || (s.count ? `Pindah tab (${s.count}/${s.limit})` : '');
        const badge = cells[1].firstElementChild;
        badge.textContent = STATUS_LABEL[s.status] || s.status;
        badge.className = `text-xs px-2 py-1 rounded-full ${s.status === 'cheating' ? 'bg-red-100 text-red-800' : s.status === 'in_progress' ? 'bg-green-100 text-green-800' : s.status === 'waiting' ? 'bg-amber-100 text-amber-800' : 'bg-gray-100 text-gray-700'}`;
        cells[3].textContent = heartbeatLabel(s);
        cells[3].title = heartbeatTitle(s);
        // status transitions change which controls apply (unlock buttons, pause/stop), not just text
        if (withActions) cells[4].replaceChildren(actionsBoxEl(s));
        // re-stamps the token so an earlier cleanup timer leaves this blink alone
        if (blink !== false) markBlink(tr, blink);
    }

    // A fresh token is the only way a newly created exam enters the socket scope: close and let
    // onclose reconnect. The timer is cleared whenever the socket itself closes.
    function scheduleTokenRefresh(sock) {
        if (tokenRefreshTimer) clearTimeout(tokenRefreshTimer);
        tokenRefreshTimer = setTimeout(() => {
            tokenRefreshTimer = null;
            try { sock.close(); } catch (_) { /* already gone */ }
        }, TOKEN_REFRESH_MS);
    }

    // A tab left hidden for long enough may have missed events; drop the socket so the reconnect
    // carries a fresh token. A short blur does nothing, so focus does not cause a reconnect loop.
    function refreshAfterLongAway() {
        if (hiddenSince === null || document.hidden) return;
        const away = Date.now() - hiddenSince;
        hiddenSince = null;
        if (away <= LONG_HIDDEN_MS) return;
        if (tokenRefreshTimer) { clearTimeout(tokenRefreshTimer); tokenRefreshTimer = null; }
        try { if (ws) ws.close(); } catch (_) { /* already gone */ }
    }

    function onVisibilityChange() {
        if (document.hidden) {
            if (hiddenSince === null) hiddenSince = Date.now();
            return;
        }
        resumeToasts();
        refreshAfterLongAway();
    }

    async function connect() {
        const { ok, body } = await api(cfg.tokenUrl);
        if (!ok) {
            setStatus('Gagal menghubungkan. Mencoba lagi...');
            return setTimeout(connect, 3000);
        }

        const scheme = location.protocol === 'https:' ? 'wss' : 'ws';
        const sock = new WebSocket(`${scheme}://${location.host}${body.url}?token=${encodeURIComponent(body.token)}`);
        ws = sock;
        sock.onopen = () => { setStatus('Terhubung. Pembaruan langsung aktif.'); loadSnapshot(); scheduleTokenRefresh(sock); };
        sock.onmessage = (msg) => { try { onEvent(JSON.parse(msg.data)); } catch (_) { /* ignore malformed frame */ } };
        sock.onclose = () => {
            // a socket replaced after its own close must not clear the live socket's timer or reconnect twice
            if (ws !== sock) return;
            if (tokenRefreshTimer) { clearTimeout(tokenRefreshTimer); tokenRefreshTimer = null; }
            setStatus('Koneksi terputus. Menghubungkan ulang...');
            setTimeout(connect, 2000);
        };
    }

    function setupApprovers() {
        const input = document.getElementById('proctor-approver-search');
        if (!input) return;
        const list = document.getElementById('proctor-approver-list');
        let timer = null;

        input.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(async () => {
                list.replaceChildren();
                if (input.value.trim().length < 3) return;
                const { body } = await api(`${cfg.approversUrl}?q=${encodeURIComponent(input.value.trim())}`);
                body.users.forEach((u) => {
                    const li = document.createElement('li');
                    li.className = 'flex items-center justify-between gap-3 border border-gray-200 rounded-lg px-3 py-2';
                    li.append(text('span', `${u.email} (${u.role})`, 'text-gray-700'));
                    li.append(button(u.can_approve_unlock ? 'Cabut izin' : 'Beri izin', u.can_approve_unlock ? 'bg-gray-200 text-gray-800' : 'bg-green-600 text-white', async () => {
                        await api(`${cfg.approverToggleUrl}/${u.id}`, { method: 'POST', body: JSON.stringify({ enabled: !u.can_approve_unlock }) });
                        input.dispatchEvent(new Event('input'));
                    }));
                    list.append(li);
                });
            }, 300);
        });
    }

    // Safety net for anything no event covers (missed frames, service restarts, students elsewhere).
    setInterval(loadSnapshot, 30000);

    window.addEventListener('hashchange', render);
    // Toasts buffered while the tab was hidden or unfocused start their debounce on return.
    window.addEventListener('focus', () => { resumeToasts(); refreshAfterLongAway(); });
    document.addEventListener('visibilitychange', onVisibilityChange);
    setupApprovers();
    setupDateFilter();
    connect();
})();
