/**
 * ABUSO (BETA) - Site Administrator answer export controller
 * ----------------------------------------------------------
 * Sidecar script for
 * resources/views/features/lms/administrator/abuso/abuso-management.blade.php
 *
 * Exports exam answers (answers only, never question text) together with the
 * answer key and the correction status (Benar / Salah / Parsial / Kosong /
 * Belum Dinilai). Primary grouping is per school, with sub-modes per mapel,
 * class, and teacher.
 *
 * Everything lives inside an IIFE with an `abuso` prefix so this classic
 * script never collides with the other scripts sharing the window scope.
 */
(function () {
    'use strict';

    var root = document.getElementById('abuso-root');
    if (!root) {
        return;
    }

    var optionsUrl = root.dataset.optionsUrl || '';
    var dataUrl = root.dataset.dataUrl || '';
    var exportUrl = root.dataset.exportUrl || '';
    var streamUrl = root.dataset.exportStreamUrl || '';

    var state = {
        mode: root.dataset.mode || 'school',
        schoolId: 'all',
        groupId: '',
        search: '',
        page: 1,
        lastPage: 1,
        perPage: 15,
        groupCount: 0,
        options: null,
        optionsLoaded: false,
        loading: false,
        controller: null,
        exporting: false,
        exportToken: 0,
        exportSource: null
    };

    var els = {
        schoolFilter: document.getElementById('abuso-school-filter'),
        groupWrap: document.getElementById('abuso-group-wrap'),
        groupLabel: document.getElementById('abuso-group-label'),
        groupFilter: document.getElementById('abuso-group-filter'),
        search: document.getElementById('abuso-search'),
        reset: document.getElementById('abuso-reset'),
        alert: document.getElementById('abuso-alert'),
        summaryGroups: document.getElementById('abuso-summary-groups'),
        summaryAssessments: document.getElementById('abuso-summary-assessments'),
        summaryStudents: document.getElementById('abuso-summary-students'),
        summaryAnswers: document.getElementById('abuso-summary-answers'),
        tableBody: document.getElementById('abuso-table-body'),
        empty: document.getElementById('abuso-empty'),
        totalInfo: document.getElementById('abuso-total-info'),
        pageInfo: document.getElementById('abuso-page-info'),
        prev: document.getElementById('abuso-prev'),
        next: document.getElementById('abuso-next'),
        exportCombined: document.getElementById('abuso-export-combined'),
        exportIndividual: document.getElementById('abuso-export-individual'),
        exportOverlay: document.getElementById('abuso-export-overlay'),
        exportStatus: document.getElementById('abuso-export-status'),
        exportBar: document.getElementById('abuso-export-bar'),
        exportPercent: document.getElementById('abuso-export-percent'),
        exportCount: document.getElementById('abuso-export-count'),
        exportFilename: document.getElementById('abuso-export-filename'),
        exportCancel: document.getElementById('abuso-export-cancel')
    };

    var searchTimer = null;

    var MODE_META = {
        school: { label: 'Mapel', placeholder: 'Semua Mapel' },
        subject: { label: 'Mapel', placeholder: 'Semua Mapel' },
        class: { label: 'Kelas', placeholder: 'Semua Kelas' },
        teacher: { label: 'Guru', placeholder: 'Semua Guru' }
    };

    /* ---------------------------------------------
     * HELPERS
     * ------------------------------------------- */

    function escapeHtml(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatNumber(value) {
        var number = Number(value);
        if (!isFinite(number)) {
            return '0';
        }
        return number.toLocaleString('id-ID');
    }

    function showAlert(type, message) {
        if (!els.alert) {
            return;
        }
        var palette = {
            error: 'bg-red-50 border-red-200 text-red-700',
            info: 'bg-sky-50 border-sky-200 text-sky-700',
            success: 'bg-emerald-50 border-emerald-200 text-emerald-700'
        };
        els.alert.className = 'rounded-2xl border px-4 py-3 text-sm font-medium ' +
            (palette[type] || palette.info);
        els.alert.textContent = message;
    }

    function clearAlert() {
        if (!els.alert) {
            return;
        }
        els.alert.className = 'hidden rounded-2xl border px-4 py-3 text-sm font-medium';
        els.alert.textContent = '';
    }

    function requestJson(url, signal) {
        return fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            signal: signal,
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        }).then(function (response) {
            if (!response.ok) {
                var error = new Error('HTTP ' + response.status);
                error.status = response.status;
                throw error;
            }
            return response.json();
        });
    }

    function errorMessage(error) {
        if (error && error.status === 403) {
            return 'Akses ditolak. Halaman ini hanya dapat diakses oleh Administrator Utama.';
        }
        if (error && error.status === 419) {
            return 'Sesi Anda telah berakhir. Muat ulang halaman lalu coba lagi.';
        }
        if (error && error.status) {
            return 'Gagal memuat data (HTTP ' + error.status + '). Silakan coba lagi.';
        }
        return 'Gagal memuat data. Periksa koneksi Anda lalu coba lagi.';
    }

    /* ---------------------------------------------
     * OPTIONS (loaded once)
     * ------------------------------------------- */

    function schoolNameById(options, schoolId) {
        var schools = (options && options.schools) || [];
        for (var i = 0; i < schools.length; i++) {
            if (String(schools[i].id) === String(schoolId)) {
                return schools[i].nama_sekolah || '';
            }
        }
        return '';
    }

    function populateSchoolSelect(options) {
        if (!els.schoolFilter) {
            return;
        }
        var schools = options.schools || [];
        var html = '<option value="all">Semua Sekolah</option>';
        for (var i = 0; i < schools.length; i++) {
            var school = schools[i];
            var label = school.nama_sekolah || ('Sekolah #' + school.id);
            if (school.npsn) {
                label += ' • ' + school.npsn;
            }
            if (school.jenjang_sekolah) {
                label += ' (' + school.jenjang_sekolah + ')';
            }
            html += '<option value="' + escapeHtml(school.id) + '">' + escapeHtml(label) + '</option>';
        }
        els.schoolFilter.innerHTML = html;
        els.schoolFilter.value = state.schoolId;
    }

    function groupSourceForMode(options) {
        if (!options) {
            return [];
        }
        if (state.mode === 'subject') {
            return options.mapel || [];
        }
        if (state.mode === 'class') {
            return options.classes || [];
        }
        if (state.mode === 'teacher') {
            return options.teachers || [];
        }
        return [];
    }

    function populateGroupSelect(options) {
        if (!els.groupFilter) {
            return;
        }
        var meta = MODE_META[state.mode] || MODE_META.school;
        var source = groupSourceForMode(options);
        var allSchools = state.schoolId === 'all';
        var html = '<option value="">' + escapeHtml(meta.placeholder) + '</option>';
        var keepSelected = false;

        for (var i = 0; i < source.length; i++) {
            var item = source[i];
            if (!allSchools && String(item.school_partner_id) !== String(state.schoolId)) {
                continue;
            }
            var label = item.name || ('Grup #' + item.id);
            if (allSchools) {
                var schoolName = schoolNameById(options, item.school_partner_id);
                if (schoolName) {
                    label += ' — ' + schoolName;
                }
            }
            if (String(item.id) === String(state.groupId)) {
                keepSelected = true;
            }
            html += '<option value="' + escapeHtml(item.id) + '">' + escapeHtml(label) + '</option>';
        }

        els.groupFilter.innerHTML = html;
        if (keepSelected) {
            els.groupFilter.value = state.groupId;
        } else {
            state.groupId = '';
            els.groupFilter.value = '';
        }
    }

    function loadOptions() {
        if (!optionsUrl) {
            return Promise.resolve();
        }
        return requestJson(optionsUrl).then(function (json) {
            var payload = (json && json.data && !json.schools) ? json.data : json;
            state.options = payload || {};
            state.optionsLoaded = true;
            populateSchoolSelect(state.options);
            if (state.mode !== 'school') {
                populateGroupSelect(state.options);
            }
        });
    }

    /* ---------------------------------------------
     * MODE / FILTER UI
     * ------------------------------------------- */

    function setActiveTab(mode) {
        var tabs = document.querySelectorAll('.abuso-tab');
        for (var i = 0; i < tabs.length; i++) {
            var tab = tabs[i];
            var isActive = tab.dataset.abusoMode === mode;
            tab.classList.remove('bg-[#0071BC]', 'text-white', 'shadow-xs');
            tab.classList.remove('bg-white', 'text-slate-700', 'border', 'border-slate-200', 'hover:bg-slate-100');
            if (isActive) {
                tab.classList.add('bg-[#0071BC]', 'text-white', 'shadow-xs');
                tab.setAttribute('aria-current', 'page');
            } else {
                tab.classList.add('bg-white', 'text-slate-700', 'border', 'border-slate-200', 'hover:bg-slate-100');
                tab.setAttribute('aria-current', 'false');
            }
        }
    }

    function syncGroupFilterVisibility() {
        if (!els.groupWrap) {
            return;
        }
        var isSchool = state.mode === 'school';
        els.groupWrap.classList.toggle('invisible', isSchool);
        els.groupWrap.classList.toggle('pointer-events-none', isSchool);
        if (els.groupFilter) {
            els.groupFilter.disabled = isSchool;
        }
        if (els.groupLabel) {
            var meta = MODE_META[state.mode] || MODE_META.school;
            els.groupLabel.textContent = meta.label;
        }
    }

    function pushModeToUrl() {
        if (!window.history || !window.history.replaceState) {
            return;
        }
        try {
            var url = new URL(window.location.href);
            url.searchParams.set('mode', state.mode);
            window.history.replaceState(null, '', url.toString());
        } catch (e) {
            // Non-fatal: the tab still works, only the URL does not reflect it.
        }
    }

    function switchMode(mode) {
        if (MODE_META[mode] === undefined) {
            return;
        }
        var changed = mode !== state.mode;
        state.mode = mode;
        if (changed) {
            state.groupId = '';
            state.page = 1;
        }
        setActiveTab(mode);
        syncGroupFilterVisibility();
        pushModeToUrl();
        populateGroupSelect(state.options);
        loadData();
    }

    /* ---------------------------------------------
     * DATA
     * ------------------------------------------- */

    function buildDataParams() {
        var params = new URLSearchParams();
        params.set('mode', state.mode);
        params.set('school_id', state.schoolId);
        if (state.mode !== 'school' && state.groupId) {
            params.set('group_id', state.groupId);
        }
        if (state.search) {
            params.set('search', state.search);
        }
        params.set('page', String(state.page));
        params.set('per_page', String(state.perPage));
        return params;
    }

    function renderLoadingRow() {
        if (!els.tableBody) {
            return;
        }
        els.tableBody.innerHTML =
            '<tr>' +
                '<td colspan="6" class="text-center py-10 text-slate-400">' +
                    '<i class="fa-solid fa-spinner fa-spin text-2xl text-[#0071BC] mb-2"></i>' +
                    '<p>Memuat grup jawaban...</p>' +
                '</td>' +
            '</tr>';
    }

    function renderErrorRow() {
        if (!els.tableBody) {
            return;
        }
        els.tableBody.innerHTML =
            '<tr>' +
                '<td colspan="6" class="text-center py-10 text-red-500">' +
                    '<i class="fa-solid fa-triangle-exclamation text-2xl mb-2"></i>' +
                    '<p>Gagal memuat data.</p>' +
                '</td>' +
            '</tr>';
    }

    function renderRows(groups) {
        if (!els.tableBody) {
            return;
        }
        if (!groups.length) {
            els.tableBody.replaceChildren();
            if (els.empty) {
                els.empty.classList.remove('hidden');
                els.empty.classList.add('flex');
            }
            return;
        }

        if (els.empty) {
            els.empty.classList.add('hidden');
            els.empty.classList.remove('flex');
        }

        var html = '';
        for (var i = 0; i < groups.length; i++) {
            var group = groups[i];
            var subtitle = group.subtitle
                ? '<p class="text-xs text-slate-500">' + escapeHtml(group.subtitle) + '</p>'
                : '';
            html +=
                '<tr class="hover:bg-slate-50">' +
                    '<td class="py-3 px-4">' +
                        '<p class="font-semibold text-slate-800">' + escapeHtml(group.name) + '</p>' +
                        subtitle +
                    '</td>' +
                    '<td class="py-3 px-4 text-slate-600">' + escapeHtml(group.school_name) + '</td>' +
                    '<td class="py-3 px-4 text-center font-medium">' + formatNumber(group.assessment_count) + '</td>' +
                    '<td class="py-3 px-4 text-center font-medium">' + formatNumber(group.student_count) + '</td>' +
                    '<td class="py-3 px-4 text-center font-medium">' + formatNumber(group.answer_count) + '</td>' +
                    '<td class="py-3 px-4 text-right">' +
                        '<button type="button" class="abuso-row-export cursor-pointer inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100 active:scale-95 text-xs font-semibold transition-all" ' +
                            'data-school-id="' + escapeHtml(group.school_id) + '" ' +
                            'data-group-id="' + escapeHtml(group.group_id) + '" ' +
                            'title="Unduh grup ini sebagai Excel">' +
                            '<i class="fa-solid fa-file-excel"></i>' +
                            '<span class="abuso-row-label">Excel</span>' +
                        '</button>' +
                    '</td>' +
                '</tr>';
        }
        els.tableBody.innerHTML = html;
    }

    function renderSummary(summary) {
        var data = summary || {};
        if (els.summaryGroups) {
            els.summaryGroups.textContent = formatNumber(data.group_count);
        }
        if (els.summaryAssessments) {
            els.summaryAssessments.textContent = formatNumber(data.assessment_count);
        }
        if (els.summaryStudents) {
            els.summaryStudents.textContent = formatNumber(data.student_count);
        }
        if (els.summaryAnswers) {
            els.summaryAnswers.textContent = formatNumber(data.answer_count);
        }
    }

    function renderPagination(pagination, summary) {
        var currentPage = Number(pagination && pagination.current_page) || 1;
        var lastPage = Number(pagination && pagination.last_page) || 1;
        var total = Number(pagination && pagination.total);
        if (!isFinite(total)) {
            total = Number(summary && summary.group_count) || 0;
        }

        state.page = currentPage;
        state.lastPage = Math.max(lastPage, 1);

        if (els.pageInfo) {
            els.pageInfo.textContent = 'Halaman ' + state.page + ' dari ' + state.lastPage +
                ' • Total ' + formatNumber(total) + ' grup';
        }
        if (els.totalInfo) {
            els.totalInfo.textContent = 'Total ' + formatNumber(total) + ' grup';
        }
        if (els.prev) {
            els.prev.disabled = state.page <= 1;
        }
        if (els.next) {
            els.next.disabled = state.page >= state.lastPage;
        }
    }

    function syncExportButtons() {
        var disabled = state.exporting || state.groupCount === 0;
        if (els.exportCombined) {
            els.exportCombined.disabled = disabled;
        }
        if (els.exportIndividual) {
            els.exportIndividual.disabled = disabled;
        }
    }

    function loadData() {
        if (!dataUrl) {
            return;
        }

        // Supersede any in-flight request: the latest filters always win.
        if (state.controller) {
            state.controller.abort();
        }
        var controller = new AbortController();
        state.controller = controller;

        state.loading = true;
        renderLoadingRow();
        if (els.empty) {
            els.empty.classList.add('hidden');
            els.empty.classList.remove('flex');
        }

        var url = dataUrl + '?' + buildDataParams().toString();

        requestJson(url, controller.signal).then(function (json) {
            if (state.controller !== controller) {
                return;
            }
            var payload = (json && json.data && json.data.groups) ? json.data : (json || {});
            var groups = payload.groups || [];
            state.groupCount = Number(payload.summary && payload.summary.group_count);
            if (!isFinite(state.groupCount)) {
                state.groupCount = groups.length;
            }
            renderRows(groups);
            renderSummary(payload.summary);
            renderPagination(payload.pagination, payload.summary);
            syncExportButtons();
            clearAlert();
        }).catch(function (error) {
            if (error && error.name === 'AbortError') {
                return;
            }
            if (state.controller !== controller) {
                return;
            }
            renderErrorRow();
            if (els.empty) {
                els.empty.classList.add('hidden');
                els.empty.classList.remove('flex');
            }
            showAlert('error', errorMessage(error));
            state.groupCount = 0;
            state.lastPage = 1;
            syncExportButtons();
            if (els.pageInfo) {
                els.pageInfo.textContent = 'Halaman 1 dari 1';
            }
        }).finally(function () {
            if (state.controller === controller) {
                state.controller = null;
                state.loading = false;
            }
        });
    }

    /* ---------------------------------------------
     * EXPORT
     * ------------------------------------------- */

    function buildExportParams(overrides) {
        var options = overrides || {};
        var mode = options.mode || state.mode;
        var schoolId = options.schoolId !== undefined ? options.schoolId : state.schoolId;
        var groupId = options.groupId !== undefined ? options.groupId : state.groupId;
        var includeSearch = options.includeSearch !== false;

        var params = new URLSearchParams();
        params.set('mode', mode);
        if (schoolId && schoolId !== 'all') {
            params.set('school_id', schoolId);
        }
        if (mode !== 'school' && groupId) {
            params.set('group_id', groupId);
        }
        if (includeSearch && state.search) {
            params.set('search', state.search);
        }
        params.set('format', options.format || 'combined');
        return params;
    }

    function buildExportUrl(overrides) {
        var url = new URL(exportUrl, window.location.origin);
        var params = buildExportParams(overrides);
        params.forEach(function (value, key) {
            url.searchParams.set(key, value);
        });
        return url.toString();
    }

    /* -- export progress overlay -- */

    function showExportOverlay() {
        if (!els.exportOverlay) {
            return;
        }
        els.exportOverlay.classList.remove('hidden');
        els.exportOverlay.classList.add('flex');
    }

    function hideExportOverlay() {
        if (!els.exportOverlay) {
            return;
        }
        els.exportOverlay.classList.add('hidden');
        els.exportOverlay.classList.remove('flex');
    }

    function resetExportProgress() {
        if (els.exportBar) {
            els.exportBar.style.width = '0%';
        }
        if (els.exportPercent) {
            els.exportPercent.textContent = '0%';
        }
        if (els.exportCount) {
            els.exportCount.textContent = '0 dari 0';
        }
        if (els.exportFilename) {
            els.exportFilename.textContent = '';
            els.exportFilename.classList.add('hidden');
        }
    }

    function setExportProgress(percent, processed, total) {
        var value = Number(percent);
        if (!isFinite(value)) {
            value = 0;
        }
        value = Math.max(0, Math.min(100, value));
        if (els.exportBar) {
            els.exportBar.style.width = value + '%';
        }
        if (els.exportPercent) {
            els.exportPercent.textContent = value + '%';
        }
        if (els.exportCount) {
            els.exportCount.textContent = formatNumber(processed) + ' dari ' + formatNumber(total);
        }
    }

    function closeExportStream() {
        if (!state.exportSource) {
            return;
        }
        try {
            state.exportSource.close();
        } catch (error) {
            // Closing an already-closed EventSource is harmless.
        }
        state.exportSource = null;
    }

    function finishExport(delay, token) {
        closeExportStream();
        var wait = typeof delay === 'number' ? delay : 0;
        window.setTimeout(function () {
            if (state.exportToken !== token) {
                return;
            }
            state.exporting = false;
            syncExportButtons();
            hideExportOverlay();
        }, wait);
    }

    function cancelExport() {
        state.exportToken += 1;
        state.exporting = false;
        closeExportStream();
        syncExportButtons();
        hideExportOverlay();
    }

    function startExport(overrides) {
        if (state.exporting || (!streamUrl && !exportUrl)) {
            return;
        }
        var token = state.exportToken + 1;
        state.exportToken = token;
        state.exporting = true;
        syncExportButtons();
        resetExportProgress();
        if (els.exportStatus) {
            els.exportStatus.textContent = 'Menyiapkan data export...';
        }
        showExportOverlay();

        // Fallback for browsers without EventSource: plain download, no progress.
        if (!streamUrl || typeof window.EventSource === 'undefined') {
            window.location.assign(buildExportUrl(overrides));
            finishExport(1500, token);
            return;
        }

        var params = buildExportParams(overrides);
        var source = new EventSource(streamUrl + '?' + params.toString());
        state.exportSource = source;
        var settled = false;

        source.onmessage = function (event) {
            if (state.exportToken !== token) {
                return;
            }

            var payload;
            try {
                payload = JSON.parse(event.data);
            } catch (error) {
                return;
            }
            if (!payload || typeof payload !== 'object') {
                return;
            }

            if (payload.stage === 'preparing') {
                if (els.exportStatus) {
                    els.exportStatus.textContent = 'Menyiapkan data export...';
                }
                setExportProgress(payload.percent, payload.processed, payload.total);
                return;
            }

            if (payload.stage === 'exporting') {
                if (els.exportStatus) {
                    els.exportStatus.textContent = 'Memproses ' + formatNumber(payload.processed) +
                        ' dari ' + formatNumber(payload.total) + ' assessment...';
                }
                setExportProgress(payload.percent, payload.processed, payload.total);
                return;
            }

            if (payload.stage === 'done') {
                if (settled) {
                    return;
                }
                settled = true;
                closeExportStream();

                if (els.exportBar) {
                    els.exportBar.style.width = '100%';
                }
                if (els.exportPercent) {
                    els.exportPercent.textContent = '100%';
                }
                if (els.exportStatus) {
                    els.exportStatus.textContent = 'Selesai. Mengunduh file...';
                }
                if (els.exportFilename && payload.name) {
                    var fileName = String(payload.name);
                    els.exportFilename.textContent = fileName;
                    els.exportFilename.title = fileName;
                    els.exportFilename.classList.remove('hidden');
                }

                if (payload.download) {
                    window.location.assign(String(payload.download));
                }
                finishExport(1500, token);
                return;
            }

            if (payload.stage === 'error') {
                if (settled) {
                    return;
                }
                settled = true;
                closeExportStream();
                showAlert('error', String(payload.message || 'Export gagal diproses. Silakan coba lagi.'));
                finishExport(1500, token);
            }
        };

        source.onerror = function () {
            if (settled || state.exportToken !== token) {
                return;
            }
            settled = true;
            closeExportStream();
            showAlert('error', 'Koneksi export terputus. Silakan coba lagi.');
            finishExport(1500, token);
        };
    }

    /* ---------------------------------------------
     * EVENTS
     * ------------------------------------------- */

    function bindEvents() {
        var tabs = document.querySelectorAll('.abuso-tab');
        for (var i = 0; i < tabs.length; i++) {
            tabs[i].addEventListener('click', function (event) {
                event.preventDefault();
                switchMode(this.dataset.abusoMode);
            });
        }

        if (els.schoolFilter) {
            els.schoolFilter.addEventListener('change', function () {
                state.schoolId = this.value || 'all';
                state.groupId = '';
                state.page = 1;
                populateGroupSelect(state.options);
                loadData();
            });
        }

        if (els.groupFilter) {
            els.groupFilter.addEventListener('change', function () {
                state.groupId = this.value || '';
                state.page = 1;
                loadData();
            });
        }

        if (els.search) {
            els.search.addEventListener('input', function () {
                var value = this.value;
                if (searchTimer) {
                    window.clearTimeout(searchTimer);
                }
                searchTimer = window.setTimeout(function () {
                    state.search = value.trim();
                    state.page = 1;
                    loadData();
                }, 350);
            });
        }

        if (els.reset) {
            els.reset.addEventListener('click', function () {
                state.schoolId = 'all';
                state.groupId = '';
                state.search = '';
                state.page = 1;
                if (els.schoolFilter) {
                    els.schoolFilter.value = 'all';
                }
                if (els.search) {
                    els.search.value = '';
                }
                populateGroupSelect(state.options);
                loadData();
            });
        }

        if (els.prev) {
            els.prev.addEventListener('click', function () {
                if (state.page <= 1) {
                    return;
                }
                state.page -= 1;
                loadData();
            });
        }

        if (els.next) {
            els.next.addEventListener('click', function () {
                if (state.page >= state.lastPage) {
                    return;
                }
                state.page += 1;
                loadData();
            });
        }

        if (els.exportCombined) {
            els.exportCombined.addEventListener('click', function () {
                if (state.groupCount === 0) {
                    return;
                }
                startExport({ format: 'combined' });
            });
        }

        if (els.exportIndividual) {
            els.exportIndividual.addEventListener('click', function () {
                if (state.groupCount === 0) {
                    return;
                }
                startExport({ format: 'individual' });
            });
        }

        if (els.exportCancel) {
            els.exportCancel.addEventListener('click', function () {
                cancelExport();
            });
        }

        if (els.tableBody) {
            els.tableBody.addEventListener('click', function (event) {
                var button = event.target.closest('.abuso-row-export');
                if (!button) {
                    return;
                }
                startExport({
                    schoolId: button.dataset.schoolId,
                    groupId: button.dataset.groupId,
                    format: 'combined',
                    includeSearch: false
                });
            });
        }
    }

    /* ---------------------------------------------
     * INIT
     * ------------------------------------------- */

    function init() {
        if (state.mode === 'school') {
            state.mode = 'school';
        }
        if (MODE_META[state.mode] === undefined) {
            state.mode = 'school';
        }

        setActiveTab(state.mode);
        syncGroupFilterVisibility();
        if (els.exportCombined) {
            els.exportCombined.disabled = true;
        }
        if (els.exportIndividual) {
            els.exportIndividual.disabled = true;
        }

        bindEvents();

        loadOptions()
            .catch(function (error) {
                showAlert('error', 'Gagal memuat daftar opsi filter. ' + errorMessage(error));
            })
            .then(function () {
                loadData();
            });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
