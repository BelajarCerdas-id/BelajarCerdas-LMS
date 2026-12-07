/**
 * Akses Fitur Sekolah (Administrator)
 * ------------------------------------
 * Sidecar script for
 * resources/views/features/lms/administrator/office-management/school-feature-access.blade.php
 *
 * Multi-role, table-based ACL with a local pending-change buffer.
 * The school list still uses jQuery + $.ajax; the apply step uses fetch + PUT.
 * Everything is scoped in an IIFE with an `sfa` prefix so it never collides
 * with the other classic scripts that share the window scope.
 */
(function () {
    'use strict';

    var sfaCurrentPage = 1;
    var sfaCurrentSchoolId = null;
    var sfaCurrentSchoolName = '';
    var sfaSearchTimer = null;

    // Local state for the currently opened school. Never replaced by the role
    // filter; only initialised on open and patched after a successful save.
    var sfaData = null;

    // Change list snapshot shown in the confirmation dialog.
    var sfaPendingApplyChanges = [];

    var sfaGroupOrder = ['pembelajaran', 'asesmen', 'administrasi', 'lainnya'];
    var sfaRoleOrder = [
        '*',
        'guru',
        'siswa',
        'orang_tua',
        'kepala_sekolah',
        'wakil_kepala_sekolah',
        'wakil_kesiswaan',
        'admin_sekolah',
        'yayasan'
    ];

    /* ---------------------------------------------
     * SMALL HELPERS
     * ------------------------------------------- */

    function sfaContainer() {
        return document.getElementById('container-school-feature-access');
    }

    function sfaRole() {
        var container = sfaContainer();
        return container ? container.dataset.role : null;
    }

    function sfaBaseUrl() {
        var role = sfaRole();
        if (!role) return null;
        return '/lms/' + role + '/office-management/school-feature-access';
    }

    function sfaCsrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.getAttribute('content')) {
            return meta.getAttribute('content');
        }

        var input = document.querySelector('input[name="_token"]');
        return input ? input.value : '';
    }

    function sfaHas(obj, key) {
        return !!obj && Object.prototype.hasOwnProperty.call(obj, key);
    }

    function sfaEscape(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function sfaDecode(value) {
        var holder = document.createElement('div');
        holder.innerHTML = String(value === null || value === undefined ? '' : value);
        return holder.textContent || '';
    }

    function sfaNotify(type, message) {
        if (window.Swal && typeof window.Swal.fire === 'function') {
            window.Swal.fire({
                icon: type === 'error' ? 'error' : 'success',
                title: type === 'error' ? 'Gagal' : 'Berhasil',
                text: message || (type === 'error'
                    ? 'Terjadi kesalahan, silakan coba lagi.'
                    : 'Pengaturan berhasil disimpan.'),
                confirmButtonColor: '#2563eb'
            });
            return;
        }

        window.alert(message || (type === 'error'
            ? 'Terjadi kesalahan, silakan coba lagi.'
            : 'Pengaturan berhasil disimpan.'));
    }

    function sfaRoleRank(role) {
        var index = sfaRoleOrder.indexOf(role);
        return index === -1 ? 99 : index;
    }

    function sfaAllRoles() {
        if (!sfaData) return [];
        return Object.keys(sfaData.roles || {})
            .filter(function (role) {
                return role !== '*';
            })
            .sort(function (a, b) {
                return sfaRoleRank(a) - sfaRoleRank(b);
            });
    }

    /**
     * Roles a feature actually applies to. A module uses its own `roles` array,
     * a sub-feature uses the sub's array; when absent, fall back to every role.
     */
    function sfaApplicableRoles(featureKey) {
        var info = (sfaData && sfaData.index) ? sfaData.index[featureKey] : null;
        var roles = info && info.roles ? info.roles : null;

        if (!roles || !roles.length) return sfaAllRoles();

        return roles
            .filter(function (role) {
                return role && role !== '*';
            })
            .filter(function (role, index, list) {
                return list.indexOf(role) === index;
            })
            .sort(function (a, b) {
                return sfaRoleRank(a) - sfaRoleRank(b);
            });
    }

    function sfaRoleLabel(role) {
        var roles = (sfaData && sfaData.roles) ? sfaData.roles : {};
        return roles[role] || role;
    }

    /* ---------------------------------------------
     * SCHOOL LIST
     * ------------------------------------------- */

    function sfaPaginateSchools(page, searchSchool) {
        var base = sfaBaseUrl();
        if (!base) return;

        sfaCurrentPage = page || 1;

        var $loading = $('#loading-school-feature-access');
        var $tbody = $('#table-list-school-feature-access');
        var $pagination = $('.pagination-container-school-feature-access');
        var $empty = $('#empty-message-school-feature-access');
        var $thead = $('.thead-school-feature-access');

        $.ajax({
            url: base + '/paginate',
            method: 'GET',
            data: {
                page: sfaCurrentPage,
                search_school: searchSchool || ''
            },
            beforeSend: function () {
                $loading.show();
                $tbody.empty();
                $pagination.empty();
                $empty.addClass('hidden');
                $thead.addClass('hidden');
            },
            success: function (response) {
                $loading.hide();
                $tbody.empty();
                $pagination.empty();

                var rows = (response && response.data) ? response.data : [];

                if (rows.length > 0) {
                    $.each(rows, function (index, item) {
                        var no = ((response.current_page - 1) * response.per_page) + index + 1;
                        var nama = sfaEscape(item.nama_sekolah || '-');
                        var npsn = sfaEscape(item.npsn || '-');
                        var jenjang = sfaEscape(item.jenjang_sekolah || '-');
                        var enabled = item.enabled_count === null || item.enabled_count === undefined ? 0 : item.enabled_count;
                        var total = item.total_count === null || item.total_count === undefined ? 0 : item.total_count;

                        $tbody.append('' +
                            '<tr class="text-xs bg-gray-100">' +
                                '<td class="px-4 py-4 text-center rounded-l-2xl">' + no + '</td>' +
                                '<td class="px-4 py-4">' +
                                    '<div class="flex items-center gap-3">' +
                                        '<div class="w-12 h-12 rounded-full bg-blue-100 flex items-center justify-center">' +
                                            '<i class="fa-solid fa-school text-blue-500"></i>' +
                                        '</div>' +
                                        '<div>' +
                                            '<h2 class="font-semibold text-gray-800">' + nama + '</h2>' +
                                            '<p class="text-xs text-gray-500 mt-0.5">NPSN: ' + npsn + '</p>' +
                                        '</div>' +
                                    '</div>' +
                                '</td>' +
                                '<td class="text-center px-4 py-4">' +
                                    '<span class="px-3 py-1 rounded-full bg-gray-200 text-gray-600 text-xs font-semibold">' + jenjang + '</span>' +
                                '</td>' +
                                '<td class="text-center px-4 py-4">' +
                                    '<span class="px-3 py-1 rounded-full bg-blue-100 text-blue-600 text-xs font-semibold">' +
                                        enabled + ' / ' + total +
                                    '</span>' +
                                '</td>' +
                                '<td class="px-4 py-4 text-center rounded-r-2xl">' +
                                    '<button type="button"' +
                                        ' class="btn-open-school-feature-access h-10 px-4 rounded-xl bg-[#4189e0] hover:bg-blue-500 text-white text-xs font-semibold transition-all cursor-pointer"' +
                                        ' data-school-id="' + sfaEscape(item.id) + '"' +
                                        ' data-school-name="' + nama + '">' +
                                        '<i class="fa-solid fa-sliders mr-1"></i>' +
                                        'Atur Fitur' +
                                    '</button>' +
                                '</td>' +
                            '</tr>'
                        );
                    });

                    $pagination.html(response.links || '');
                    sfaBindPaginationLinks();
                    $thead.removeClass('hidden');
                    $empty.addClass('hidden');
                } else {
                    $empty.removeClass('hidden');
                    $thead.addClass('hidden');
                }
            },
            error: function (xhr, status, error) {
                $loading.hide();
                console.error('Gagal memuat daftar sekolah:', status, error);
                $empty.removeClass('hidden');
                $thead.addClass('hidden');
            }
        });
    }

    function sfaBindPaginationLinks() {
        $('.pagination-container-school-feature-access').off('click.sfaPagination', 'a').on('click.sfaPagination', 'a', function (event) {
            event.preventDefault();

            var href = this.getAttribute('href');
            if (!href) return;

            var match = href.match(/[?&]page=(\d+)/);
            var page = match ? match[1] : 1;

            sfaPaginateSchools(page, $('#search_school').val());
        });
    }

    /* ---------------------------------------------
     * LOCAL STATE
     * ------------------------------------------- */

    function sfaBuildIndex() {
        var index = {};
        var order = [];

        (sfaData.modules || []).forEach(function (module) {
            var subs = module.sub_features || [];

            index[module.key] = {
                key: module.key,
                label: module.label || module.key,
                description: module.description || '',
                type: 'module',
                group: module.group || 'lainnya',
                default: module.default !== false,
                roles: module.roles || [],
                children: subs.map(function (sub) { return sub.key; })
            };

            order.push(module.key);

            subs.forEach(function (sub) {
                index[sub.key] = {
                    key: sub.key,
                    label: sub.label || sub.key,
                    description: sub.description || '',
                    type: 'sub',
                    group: module.group || 'lainnya',
                    default: sub.default !== false,
                    roles: sub.roles || [],
                    children: [],
                    parent: module.key
                };
                order.push(sub.key);
            });
        });

        sfaData.index = index;
        sfaData.order = order;
    }

    function sfaInitData(response) {
        var modules = response.modules || [];

        // Fallback for an older, flat payload without modules.
        if (!modules.length && response.features && response.features.length) {
            modules = response.features.map(function (feature) {
                return {
                    key: feature.key,
                    label: feature.label || feature.key,
                    description: feature.description || '',
                    group: feature.group || 'lainnya',
                    roles: feature.roles || [],
                    default: feature.default !== false,
                    sub_features: []
                };
            });
        }

        sfaData = {
            school: response.school || {},
            roles: response.roles || { '*': 'Semua Peran' },
            groups: response.groups || {},
            modules: modules,
            baseline: response.states || {},
            overrides: response.overrides || {},
            pending: {},
            selectedRoles: ['*'],
            index: {},
            order: []
        };

        sfaBuildIndex();
    }

    function sfaDefaultOf(key) {
        var info = (sfaData && sfaData.index) ? sfaData.index[key] : null;
        return info ? info.default !== false : false;
    }

    function sfaBaseValue(key, role) {
        var base = (sfaData && sfaData.baseline) ? sfaData.baseline[role] : null;
        if (base && sfaHas(base, key)) return !!base[key];
        return sfaDefaultOf(key);
    }

    function sfaValueFor(key, role) {
        var pending = (sfaData && sfaData.pending) ? sfaData.pending[role] : null;
        if (pending && sfaHas(pending, key)) return !!pending[key];
        return sfaBaseValue(key, role);
    }

    function sfaIsChanged(key, role) {
        return sfaValueFor(key, role) !== sfaBaseValue(key, role);
    }

    function sfaIsExplicit(key, role) {
        var list = (sfaData && sfaData.overrides) ? sfaData.overrides[role] : null;
        return !!(list && list.indexOf(key) !== -1);
    }

    function sfaDisplayRoles() {
        if (!sfaData) return ['*'];

        var selected = sfaData.selectedRoles || ['*'];
        if (selected.indexOf('*') !== -1) return ['*'];

        return selected.slice().sort(function (a, b) {
            return sfaRoleRank(a) - sfaRoleRank(b);
        });
    }

    function sfaSetValue(key, role, value) {
        if (!sfaData) return;

        var scope = role === '*' ? ['*'].concat(sfaApplicableRoles(key)) : [role];

        scope.forEach(function (targetRole) {
            sfaData.pending[targetRole] = sfaData.pending[targetRole] || {};
            sfaData.pending[targetRole][key] = value;
        });
    }

    /* ---------------------------------------------
     * PENDING CHANGE BUFFER
     * ------------------------------------------- */

    function sfaBuildChanges() {
        if (!sfaData) return [];

        var changes = [];
        var seen = {};

        function add(key, role, cascade) {
            var id = role + '|' + key;
            if (seen[id]) return;

            var from = sfaBaseValue(key, role);
            var to = sfaValueFor(key, role);
            if (from === to) return;

            // A sub-feature cannot be switched on while its parent module is off
            // for that role — the write would not persist, so skip it.
            var info = sfaData.index[key];
            if (info && info.type === 'sub' && info.parent && to) {
                if (sfaValueFor(info.parent, role) === false) return;
            }

            seen[id] = true;
            changes.push({
                feature_key: key,
                role: role,
                enabled: to,
                from: from,
                to: to,
                cascade: !!cascade
            });
        }

        var pending = sfaData.pending || {};

        Object.keys(pending).forEach(function (role) {
            Object.keys(pending[role] || {}).forEach(function (key) {
                if (role === '*') {
                    add(key, '*', false);
                    sfaApplicableRoles(key).forEach(function (targetRole) {
                        add(key, targetRole, false);
                    });
                } else {
                    add(key, role, false);
                }
            });
        });

        // Turning a module off also writes its enabled children to false.
        changes.slice().forEach(function (change) {
            if (change.enabled) return;

            var info = sfaData.index[change.feature_key];
            if (!info || info.type !== 'module') return;

            info.children.forEach(function (childKey) {
                if (!sfaBaseValue(childKey, change.role)) return;

                var id = change.role + '|' + childKey;
                if (seen[id]) return;

                seen[id] = true;
                changes.push({
                    feature_key: childKey,
                    role: change.role,
                    enabled: false,
                    from: true,
                    to: false,
                    cascade: true
                });
            });
        });

        changes.sort(function (a, b) {
            var byRole = sfaRoleRank(a.role) - sfaRoleRank(b.role);
            if (byRole !== 0) return byRole;
            return sfaData.order.indexOf(a.feature_key) - sfaData.order.indexOf(b.feature_key);
        });

        return changes;
    }

    /* ---------------------------------------------
     * RENDER: ROLE FILTER / TOOLBAR / TABLE
     * ------------------------------------------- */

    function sfaRenderRoleFilter() {
        var $target = $('#role-filter-school-feature-access');
        $target.empty();
        if (!sfaData) return;

        var allActive = (sfaData.selectedRoles || []).indexOf('*') !== -1;
        var keys = ['*'].concat(sfaAllRoles());

        keys.forEach(function (role) {
            var active = role === '*'
                ? allActive
                : (allActive || sfaData.selectedRoles.indexOf(role) !== -1);
            var disabled = role !== '*' && allActive;

            $target.append(
                '<button type="button" role="checkbox"' +
                    ' aria-checked="' + (active ? 'true' : 'false') + '"' +
                    ' class="role-filter-chip h-8 px-3 rounded-full border text-xs font-semibold transition-all ' +
                        (active
                            ? 'bg-[#2563eb] border-[#2563eb] text-white shadow-sm'
                            : 'bg-white border-gray-200 text-gray-600 hover:border-blue-300 hover:text-[#2563eb]') +
                        (disabled ? ' opacity-50 cursor-not-allowed' : ' cursor-pointer') + '"' +
                    ' data-role-key="' + sfaEscape(role) + '"' +
                    (disabled ? ' disabled' : '') + '>' +
                    sfaEscape(sfaRoleLabel(role)) +
                '</button>'
            );
        });
    }

    function sfaRenderToolbar() {
        var count = sfaBuildChanges().length;

        $('#pending-changes-count').text(count + ' perubahan tertunda');
        $('#apply-feature-changes').prop('disabled', count === 0);
        $('#reset-feature-changes').prop('disabled', count === 0);
    }

    function sfaOrderedGroups() {
        if (!sfaData) return [];

        var order = [];
        Object.keys(sfaData.groups || {}).forEach(function (key) { order.push(key); });

        sfaGroupOrder.forEach(function (key) {
            if (order.indexOf(key) === -1) order.push(key);
        });

        return order.filter(function (key) {
            return (sfaData.modules || []).some(function (module) {
                return (module.group || 'lainnya') === key;
            });
        });
    }

    function sfaStatusHtml(key, roles) {
        var explicit = roles.some(function (role) { return sfaIsExplicit(key, role); });
        var changed = roles.some(function (role) { return sfaIsChanged(key, role); });

        var html = '<span class="badge badge-sm text-[10px] font-semibold border ' +
            (explicit
                ? 'bg-blue-50 text-blue-600 border-blue-100'
                : 'bg-gray-100 text-gray-500 border-gray-200') + '">' +
            (explicit ? 'Eksplisit' : 'Mewarisi') +
        '</span>';

        if (changed) {
            html += ' <span class="badge badge-sm text-[10px] font-semibold border bg-amber-50 text-amber-600 border-amber-100">Berubah</span>';
        }

        return html;
    }

    function sfaRowHtml(key, roles, isSub) {
        var info = sfaData.index[key];
        if (!info) return '';

        var nameClass = isSub ? 'text-gray-700' : 'font-semibold text-gray-800';
        var description = info.description
            ? '<p class="text-[11px] text-gray-500 mt-0.5 leading-relaxed">' + sfaEscape(info.description) + '</p>'
            : '';

        var cells = '';
        var applicable = sfaApplicableRoles(key);

        roles.forEach(function (role) {
            // Only the aggregate column (or roles the feature applies to) is live.
            if (role !== '*' && applicable.indexOf(role) === -1) {
                cells += '<td class="text-center px-3 py-2 opacity-50">' +
                    '<input type="checkbox" class="checkbox checkbox-sm"' +
                        ' data-feature-key="' + sfaEscape(key) + '"' +
                        ' data-role="' + sfaEscape(role) + '"' +
                        ' data-not-applicable="1"' +
                        ' title="Tidak berlaku untuk peran ini"' +
                        ' aria-disabled="true" disabled />' +
                '</td>';
                return;
            }

            var disabled = isSub && info.parent && sfaValueFor(info.parent, role) === false;
            var checked = sfaValueFor(key, role);

            cells += '<td class="text-center px-3 py-2' + (disabled ? ' opacity-50' : '') + '">' +
                '<input type="checkbox" class="checkbox checkbox-sm checkbox-primary feature-cell"' +
                    ' data-feature-key="' + sfaEscape(key) + '"' +
                    ' data-role="' + sfaEscape(role) + '"' +
                    (checked ? ' checked' : '') +
                    (disabled ? ' disabled' : '') + ' />' +
            '</td>';
        });

        return '<tr class="border-t border-gray-100">' +
            '<td class="py-2 pr-3 ' + (isSub ? 'pl-8' : 'pl-3') + '">' +
                '<span class="' + nameClass + '">' + sfaEscape(info.label) + '</span>' +
                description +
                (info.roles && info.roles.length
                    ? ' <span class="inline-flex items-center rounded-full bg-gray-100 text-gray-500 px-2 py-0.5 text-[10px] font-medium">' +
                        sfaEscape(info.roles.map(sfaRoleLabel).join(', ')) +
                        '</span>'
                    : '') +
            '</td>' +
            '<td class="px-3 py-2">' +
                '<span class="badge badge-sm badge-ghost text-[10px] font-semibold">' + (isSub ? 'Sub-fitur' : 'Modul') + '</span>' +
            '</td>' +
            cells +
            '<td class="px-3 py-2">' + sfaStatusHtml(key, roles) + '</td>' +
        '</tr>';
    }

    function sfaRenderFeatureTable() {
        if (!sfaData) return;

        var roles = sfaDisplayRoles();
        var $head = $('#feature-table-head-school-feature-access');
        var $body = $('#feature-table-body-school-feature-access');

        var head = '<tr class="text-gray-500 text-xs">' +
            '<th class="text-left px-3 py-2.5 min-w-60">Fitur</th>' +
            '<th class="text-left px-3 py-2.5 min-w-20">Tipe</th>';

        roles.forEach(function (role) {
            head += '<th class="text-center px-3 py-2.5 min-w-28 whitespace-nowrap">' + sfaEscape(sfaRoleLabel(role)) + '</th>';
        });

        head += '<th class="text-left px-3 py-2.5 min-w-36">Status</th></tr>';
        $head.html(head);

        var html = '';
        var colspan = roles.length + 3;

        sfaOrderedGroups().forEach(function (groupKey) {
            html += '<tr>' +
                '<td colspan="' + colspan + '" class="bg-gray-50 px-3 py-2 text-[11px] font-bold uppercase tracking-wide text-gray-500">' +
                    sfaEscape(sfaData.groups[groupKey] || groupKey) +
                '</td>' +
            '</tr>';

            (sfaData.modules || []).forEach(function (module) {
                if ((module.group || 'lainnya') !== groupKey) return;

                html += sfaRowHtml(module.key, roles, false);

                (module.sub_features || []).forEach(function (sub) {
                    html += sfaRowHtml(sub.key, roles, true);
                });
            });
        });

        if (!html) {
            html = '<tr><td colspan="' + colspan + '" class="px-3 py-10 text-center text-sm text-gray-500">' +
                'Belum ada fitur yang dapat diatur untuk sekolah ini.' +
            '</td></tr>';
        }

        $body.html(html);
    }

    function sfaRenderAll() {
        sfaRenderRoleFilter();
        sfaRenderFeatureTable();
        sfaRenderToolbar();
    }

    /* ---------------------------------------------
     * OPEN SCHOOL
     * ------------------------------------------- */

    function sfaOpenSchool(schoolId, schoolName) {
        var base = sfaBaseUrl();
        if (!base || !schoolId) return;

        sfaCurrentSchoolId = schoolId;
        sfaCurrentSchoolName = schoolName || '';
        sfaData = null;
        sfaPendingApplyChanges = [];

        var $loading = $('#loading-feature-access-detail');
        var $error = $('#error-feature-access-detail');

        $('#school-feature-access-modal-school-name').text(sfaDecode(schoolName) || 'Akses Fitur Sekolah');
        $('#school-feature-access-modal-school-npsn').text('Atur fitur yang dapat diakses oleh sekolah ini.');
        $('#role-filter-school-feature-access').empty();
        $('#feature-table-head-school-feature-access').empty();
        $('#feature-table-body-school-feature-access').empty();
        $('#pending-changes-count').text('0 perubahan tertunda');
        $('#apply-feature-changes').prop('disabled', true);
        $('#reset-feature-changes').prop('disabled', true);

        $error.addClass('hidden');
        $loading.removeClass('hidden');

        var modal = document.getElementById('school-feature-access-modal');
        if (modal && typeof modal.showModal === 'function') {
            modal.showModal();
        }

        $.ajax({
            url: base + '/' + encodeURIComponent(schoolId),
            method: 'GET',
            success: function (response) {
                $loading.addClass('hidden');

                sfaInitData(response);

                var school = response.school || {};
                if (school.nama_sekolah) {
                    $('#school-feature-access-modal-school-name').text(school.nama_sekolah);
                }
                if (school.npsn) {
                    $('#school-feature-access-modal-school-npsn').text('NPSN: ' + school.npsn);
                }

                sfaRenderAll();
            },
            error: function (xhr, status, error) {
                $loading.addClass('hidden');
                $error.removeClass('hidden');
                console.error('Gagal memuat fitur sekolah:', status, error);
            }
        });
    }

    /* ---------------------------------------------
     * APPLY FLOW
     * ------------------------------------------- */

    function sfaBoolText(value) {
        return value
            ? '<span class="text-emerald-600 font-semibold text-xs">Aktif</span>'
            : '<span class="text-gray-400 font-semibold text-xs">Nonaktif</span>';
    }

    function sfaRenderChangeRows($tbody, changes) {
        var html = '';

        changes.forEach(function (change) {
            var info = (sfaData && sfaData.index) ? sfaData.index[change.feature_key] : null;
            var label = info ? info.label : change.feature_key;

            html += '<tr class="border-t border-gray-100">' +
                '<td class="px-3 py-2 text-gray-700">' +
                    sfaEscape(label) +
                    (change.cascade ? ' <span class="text-[10px] text-gray-400">(cascade)</span>' : '') +
                '</td>' +
                '<td class="px-3 py-2 text-gray-600">' + sfaEscape(sfaRoleLabel(change.role)) + '</td>' +
                '<td class="px-3 py-2 text-center">' + sfaBoolText(!!change.from) + '</td>' +
                '<td class="px-3 py-2 text-center">' + sfaBoolText(!!change.to) + '</td>' +
            '</tr>';
        });

        if (!html) {
            html = '<tr><td colspan="4" class="px-3 py-6 text-center text-sm text-gray-500">Tidak ada perubahan.</td></tr>';
        }

        $tbody.html(html);
    }

    function sfaOpenApplyModal() {
        var changes = sfaBuildChanges();
        if (!changes.length) return;

        sfaPendingApplyChanges = changes;

        $('#apply-changes-count').text(changes.length);
        sfaRenderChangeRows($('#apply-changes-table'), changes);

        var modal = document.getElementById('school-feature-apply-modal');
        if (modal && typeof modal.showModal === 'function') {
            modal.showModal();
        }
    }

    function sfaMergeApplied(applied) {
        if (!sfaData) return;

        applied.forEach(function (item) {
            var role = item.role;
            var key = item.feature_key;
            if (!role || !key) return;

            sfaData.baseline[role] = sfaData.baseline[role] || {};
            sfaData.baseline[role][key] = !!item.enabled;

            sfaData.overrides[role] = sfaData.overrides[role] || [];
            if (sfaData.overrides[role].indexOf(key) === -1) {
                sfaData.overrides[role].push(key);
            }
        });
    }

    function sfaReloadSchoolState(done) {
        var base = sfaBaseUrl();
        if (!base || !sfaCurrentSchoolId || !sfaData) {
            done(false);
            return;
        }

        var selected = sfaData.selectedRoles ? sfaData.selectedRoles.slice() : ['*'];

        $.ajax({
            url: base + '/' + encodeURIComponent(sfaCurrentSchoolId),
            method: 'GET',
            success: function (response) {
                sfaInitData(response);
                sfaData.selectedRoles = selected.length ? selected : ['*'];

                var school = response.school || {};
                if (school.nama_sekolah) {
                    $('#school-feature-access-modal-school-name').text(school.nama_sekolah);
                }
                if (school.npsn) {
                    $('#school-feature-access-modal-school-npsn').text('NPSN: ' + school.npsn);
                }

                done(true);
            },
            error: function (xhr, status, error) {
                console.error('Gagal menyegarkan pengaturan fitur sekolah:', status, error);
                done(false);
            }
        });
    }

    function sfaConfirmApply() {
        var base = sfaBaseUrl();
        if (!base || !sfaData || !sfaData.school || !sfaData.school.id) return;
        if (!sfaPendingApplyChanges.length) return;

        var sent = sfaPendingApplyChanges.slice();

        var payload = {
            changes: sent.map(function (change) {
                return {
                    feature_key: change.feature_key,
                    role: change.role,
                    enabled: change.enabled
                };
            }),
            _token: sfaCsrfToken()
        };

        var $confirm = $('#apply-changes-confirm');
        var $cancel = $('#apply-changes-cancel');

        $confirm.prop('disabled', true);
        $cancel.prop('disabled', true);
        $('#apply-feature-changes').prop('disabled', true);
        $('#reset-feature-changes').prop('disabled', true);

        fetch(base + '/' + encodeURIComponent(sfaData.school.id), {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': sfaCsrfToken()
            },
            body: JSON.stringify(payload)
        })
            .then(function (response) {
                return response.json().catch(function () {
                    return {};
                }).then(function (body) {
                    return { ok: response.ok, status: response.status, body: body };
                });
            })
            .then(function (result) {
                $confirm.prop('disabled', false);
                $cancel.prop('disabled', false);

                if (result.ok && result.body && result.body.status === 'success') {
                    var applied = (result.body.applied && result.body.applied.length)
                        ? result.body.applied
                        : sent;

                    var sentByKey = {};
                    sent.forEach(function (change) {
                        sentByKey[change.role + '|' + change.feature_key] = change;
                    });

                    var display = applied.map(function (item) {
                        var sentChange = sentByKey[item.role + '|' + item.feature_key];
                        var hasFrom = sfaHas(item, 'from') && item.from !== null && item.from !== undefined;

                        return {
                            feature_key: item.feature_key,
                            role: item.role,
                            enabled: !!item.enabled,
                            from: hasFrom ? !!item.from : (sentChange ? sentChange.from : !item.enabled),
                            to: !!item.enabled,
                            cascade: sentChange ? sentChange.cascade : false
                        };
                    });

                    sfaData.pending = {};
                    sfaPendingApplyChanges = [];

                    var applyModal = document.getElementById('school-feature-apply-modal');
                    if (applyModal) applyModal.close();

                    // Refresh baseline/overrides once from the server so the table
                    // reflects cascades and applicability authoritatively.
                    sfaReloadSchoolState(function (reloaded) {
                        if (!reloaded) {
                            // Fallback: merge what the server said it applied.
                            sfaMergeApplied(applied);
                        }

                        sfaRenderAll();

                        $('#result-changes-count').text(display.length);
                        sfaRenderChangeRows($('#result-changes-table'), display);

                        var resultModal = document.getElementById('school-feature-result-modal');
                        if (resultModal && typeof resultModal.showModal === 'function') {
                            resultModal.showModal();
                        }

                        sfaPaginateSchools(sfaCurrentPage, $('#search_school').val());
                    });

                    return;
                }

                var message = (result.body && result.body.message)
                    ? result.body.message
                    : 'Gagal menyimpan perubahan akses fitur.';

                sfaRenderToolbar();
                sfaNotify('error', message);
            })
            .catch(function (error) {
                $confirm.prop('disabled', false);
                $cancel.prop('disabled', false);
                $('#apply-feature-changes').prop('disabled', false);
                $('#reset-feature-changes').prop('disabled', false);
                console.error('Gagal menyimpan perubahan akses fitur:', error);
                sfaNotify('error', 'Terjadi kesalahan saat menyimpan perubahan akses fitur.');
            });
    }

    /* ---------------------------------------------
     * BINDINGS
     * ------------------------------------------- */

    $(document).ready(function () {
        if (!sfaContainer()) return;

        sfaPaginateSchools(1, '');

        $('#search_school').on('input', function () {
            var value = $(this).val();

            if (sfaSearchTimer) clearTimeout(sfaSearchTimer);

            sfaSearchTimer = setTimeout(function () {
                sfaPaginateSchools(1, value);
            }, 300);
        });
    });

    $(document).on('click', '.btn-open-school-feature-access', function (event) {
        event.preventDefault();

        sfaOpenSchool(
            this.getAttribute('data-school-id'),
            this.getAttribute('data-school-name')
        );
    });

    $(document).on('click', '.role-filter-chip', function (event) {
        event.preventDefault();
        if (!sfaData) return;

        var role = this.getAttribute('data-role-key');
        if (!role) return;

        // In "Semua Peran" mode every individual chip is disabled on purpose.
        if (sfaData.selectedRoles.indexOf('*') !== -1) return;

        if (role === '*') {
            sfaData.selectedRoles = ['*'];
        } else {
            var index = sfaData.selectedRoles.indexOf(role);

            if (index === -1) {
                sfaData.selectedRoles.push(role);
            } else if (sfaData.selectedRoles.length > 1) {
                sfaData.selectedRoles.splice(index, 1);
            } else {
                return; // at least one role must stay selected
            }
        }

        sfaRenderAll();
    });

    $(document).on('click', '#role-filter-select-all', function (event) {
        event.preventDefault();
        if (!sfaData) return;

        var roles = sfaAllRoles();
        sfaData.selectedRoles = roles.length ? roles : ['*'];
        sfaRenderAll();
    });

    $(document).on('click', '#role-filter-clear', function (event) {
        event.preventDefault();
        if (!sfaData) return;

        sfaData.selectedRoles = ['*'];
        sfaRenderAll();
    });

    $(document).on('change', '#feature-table-school-feature-access .feature-cell', function () {
        if (!sfaData) return;

        var key = this.getAttribute('data-feature-key');
        var role = this.getAttribute('data-role');
        if (!key || !role) return;

        sfaSetValue(key, role, this.checked);

        sfaRenderFeatureTable();
        sfaRenderToolbar();
    });

    $(document).on('click', '#reset-feature-changes', function (event) {
        event.preventDefault();
        if (!sfaData) return;

        sfaData.pending = {};
        sfaPendingApplyChanges = [];
        sfaRenderAll();
    });

    $(document).on('click', '#apply-feature-changes', function (event) {
        event.preventDefault();
        sfaOpenApplyModal();
    });

    $(document).on('click', '#apply-changes-cancel', function (event) {
        event.preventDefault();

        var modal = document.getElementById('school-feature-apply-modal');
        if (modal) modal.close();
    });

    $(document).on('click', '#apply-changes-confirm', function (event) {
        event.preventDefault();
        sfaConfirmApply();
    });

    $(document).on('click', '#result-close', function (event) {
        event.preventDefault();

        var modal = document.getElementById('school-feature-result-modal');
        if (modal) modal.close();
    });

    // Expose the entry points for inline callers / debugging.
    window.sfaOpenSchool = sfaOpenSchool;
    window.sfaPaginateSchools = sfaPaginateSchools;
})();
