/**
 * Akses Fitur Sekolah (Administrator)
 * ------------------------------------
 * Sidecar script for
 * resources/views/features/lms/administrator/office-management/school-feature-access.blade.php
 *
 * Classic (non-module) script: jQuery + $.ajax for reads, fetch for the PUT
 * update. Everything is scoped in an IIFE with an `sfa` prefix so it never
 * collides with the other ~200 classic scripts that share the window scope.
 */
(function () {
    'use strict';

    var sfaCurrentPage = 1;
    var sfaCurrentSchoolId = null;
    var sfaCurrentSchoolName = '';
    var sfaIsSaving = false;
    var sfaSearchTimer = null;

    var sfaSelectedRole = '*';
    var sfaRoles = {};
    var sfaIsLoadingRole = false;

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
     * FEATURE DETAIL MODAL
     * ------------------------------------------- */

    function sfaOrderedGroups(groups, items, groupOf) {
        var order = [];

        if (groups && typeof groups === 'object') {
            Object.keys(groups).forEach(function (key) {
                order.push(key);
            });
        }

        sfaGroupOrder.forEach(function (key) {
            if (order.indexOf(key) === -1) order.push(key);
        });

        // Keep only groups that actually own at least one item, in order.
        return order.filter(function (key) {
            return items.some(function (item) {
                return groupOf(item) === key;
            });
        });
    }

    function sfaDefaultBadge(isOverride) {
        return '<span class="feature-default-badge badge badge-sm badge-ghost text-[10px] font-semibold"' +
            (isOverride ? ' hidden' : '') + '>' +
            'Default' +
            '</span>';
    }

    function sfaDescription(text, sizeClass) {
        if (!text) return '';
        return '<p class="' + sizeClass + ' text-gray-500 mt-1 leading-relaxed">' + sfaEscape(text) + '</p>';
    }

    function sfaGroupShell(groupKey, label, listClass) {
        return '' +
            '<div class="feature-group" data-group-key="' + sfaEscape(groupKey) + '">' +
                '<div class="flex items-center gap-2 mb-3">' +
                    '<div class="w-8 h-8 rounded-lg bg-blue-100 flex items-center justify-center">' +
                        '<i class="fa-solid fa-layer-group text-[#2563eb] text-sm"></i>' +
                    '</div>' +
                    '<h4 class="font-semibold text-gray-800">' + sfaEscape(label) + '</h4>' +
                '</div>' +
                '<div class="' + listClass + ' feature-card-list"></div>' +
            '</div>';
    }

    /* ---- ROLE TABS + CHIPS ---- */

    function sfaRoleLabel(key) {
        return (sfaRoles && sfaRoles[key]) ? sfaRoles[key] : key;
    }

    function sfaRoleChips(roles) {
        if (!roles || !roles.length) return '';

        var labels = [];
        roles.forEach(function (key) {
            labels.push(sfaRoleLabel(key));
        });

        if (!labels.length) return '';

        return '<span class="role-chip inline-flex items-center rounded-full bg-gray-100 text-gray-500 px-2 py-0.5 text-[10px] font-medium">' +
            sfaEscape(labels.join(', ')) +
            '</span>';
    }

    function sfaRenderRoleTabs(roles, selected) {
        var $target = $('#role-tabs-school-feature-access');
        $target.empty();

        if (!roles || !Object.keys(roles).length) {
            $target.addClass('hidden');
            return;
        }

        $target.removeClass('hidden');

        var keys = [];
        sfaRoleOrder.forEach(function (key) {
            if (roles[key] !== undefined) keys.push(key);
        });
        Object.keys(roles).forEach(function (key) {
            if (keys.indexOf(key) === -1) keys.push(key);
        });

        keys.forEach(function (key) {
            var active = key === selected;

            $target.append(
                '<button type="button" role="tab"' +
                    ' aria-selected="' + (active ? 'true' : 'false') + '"' +
                    ' class="role-tab h-9 px-4 rounded-full border text-xs font-semibold transition-all cursor-pointer disabled:cursor-not-allowed disabled:opacity-50 ' +
                        (active
                            ? 'bg-[#2563eb] border-[#2563eb] text-white shadow-sm'
                            : 'bg-white border-gray-200 text-gray-600 hover:border-blue-300 hover:text-[#2563eb]') + '"' +
                    ' data-role-key="' + sfaEscape(key) + '">' +
                    sfaEscape(roles[key] || key) +
                '</button>'
            );
        });
    }

    function sfaSetRoleTabsDisabled(disabled) {
        $('#role-tabs-school-feature-access .role-tab').prop('disabled', !!disabled);
    }

    /* ---- MODULE CARDS (module + sub-features) ---- */

    function sfaSubFeatureRow(sub, parentKey) {
        return '' +
            '<label class="feature-sub-row flex items-start gap-3 cursor-pointer">' +
                '<input type="checkbox"' +
                    ' class="toggle toggle-sm feature-toggle sub-feature-toggle mt-0.5"' +
                    ' data-feature-key="' + sfaEscape(sub.key) + '"' +
                    ' data-parent-key="' + sfaEscape(parentKey) + '"' +
                    (sub.enabled ? ' checked' : '') + ' />' +
                '<div class="min-w-0">' +
                    '<div class="flex flex-wrap items-center gap-2">' +
                        '<span class="text-xs font-medium text-gray-700">' + sfaEscape(sub.label || sub.key) + '</span>' +
                        sfaDefaultBadge(sub.is_override === true) +
                        sfaRoleChips(sub.roles) +
                    '</div>' +
                    sfaDescription(sub.description, 'text-[11px]') +
                '</div>' +
            '</label>';
    }

    function sfaModuleCard(module) {
        var subs = (module.sub_features && module.sub_features.length) ? module.sub_features : [];
        var enabledSubs = 0;
        var subRows = '';

        $.each(subs, function (index, sub) {
            if (sub.enabled) enabledSubs++;
            subRows += sfaSubFeatureRow(sub, module.key);
        });

        var subCount = subs.length
            ? '<span class="module-sub-count badge badge-sm bg-blue-50 text-blue-600 border border-blue-100 text-[10px] font-semibold">' +
                    enabledSubs + '/' + subs.length + ' sub-fitur aktif' +
                '</span>'
            : '';

        var subBlock = subs.length
            ? '<div class="feature-sub-list pl-4 border-l-2 border-gray-100 space-y-3 mt-4">' + subRows + '</div>'
            : '';

        return '' +
            '<div class="feature-module rounded-2xl border border-gray-200 p-4" data-module-key="' + sfaEscape(module.key) + '">' +
                '<label class="flex items-start gap-3 cursor-pointer">' +
                    '<input type="checkbox"' +
                        ' class="toggle feature-toggle module-toggle mt-1"' +
                        ' data-feature-key="' + sfaEscape(module.key) + '"' +
                        (module.enabled ? ' checked' : '') + ' />' +
                    '<div class="min-w-0 flex-1">' +
                        '<div class="flex flex-wrap items-center gap-2">' +
                            '<span class="font-semibold text-sm text-gray-800">' + sfaEscape(module.label || module.key) + '</span>' +
                            sfaDefaultBadge(module.is_override === true) +
                            sfaRoleChips(module.roles) +
                            subCount +
                        '</div>' +
                        sfaDescription(module.description, 'text-xs') +
                    '</div>' +
                '</label>' +
                subBlock +
            '</div>';
    }

    function sfaUpdateModuleCount($card) {
        var $subs = $card.find('.sub-feature-toggle');
        if (!$subs.length) return;

        var checked = $subs.filter(':checked').length;
        $card.find('.module-sub-count').text(checked + '/' + $subs.length + ' sub-fitur aktif');
    }

    function sfaSyncModuleState(card) {
        var $card = $(card);
        var enabled = $card.find('.module-toggle').prop('checked');
        var $subList = $card.find('.feature-sub-list');

        if (enabled) {
            $subList.removeClass('opacity-50 pointer-events-none');
        } else {
            $subList.addClass('opacity-50 pointer-events-none');
        }

        // Children keep their own stored value; they are only frozen visually
        // and disabled while the parent module is off.
        $card.find('.sub-feature-toggle').each(function () {
            this.disabled = !enabled;
        });

        sfaUpdateModuleCount($card);
    }

    function sfaRenderModules(response, modules) {
        var $target = $('#feature-groups-school-feature-access');
        var groups = response.groups || {};
        var ordered = sfaOrderedGroups(groups, modules, function (module) {
            return module.group;
        });

        if (!ordered.length) ordered = ['lainnya'];

        ordered.forEach(function (groupKey) {
            var groupModules = modules.filter(function (module) {
                return module.group === groupKey;
            });

            if (!groupModules.length) return;

            var $group = $(sfaGroupShell(groupKey, groups[groupKey] || groupKey, 'grid grid-cols-1 gap-3'));
            var $list = $group.find('.feature-card-list');

            groupModules.forEach(function (module) {
                var $card = $(sfaModuleCard(module));
                $list.append($card);
                sfaSyncModuleState($card);
            });

            $target.append($group);
        });
    }

    /* ---- FLAT FALLBACK (legacy payload without modules) ---- */

    function sfaRenderFlatFeatures(response) {
        var $target = $('#feature-groups-school-feature-access');
        var groups = response.groups || {};
        var features = (response.features && response.features.length) ? response.features : [];

        if (!features.length) {
            $target.append(
                '<div class="py-10 text-center text-sm text-gray-500">' +
                    'Belum ada fitur yang dapat diatur untuk sekolah ini.' +
                '</div>'
            );
            return;
        }

        sfaOrderedGroups(groups, features, function (feature) {
            return feature.group;
        }).forEach(function (groupKey) {
            var groupFeatures = features.filter(function (feature) {
                return feature.group === groupKey;
            });

            var $group = $(sfaGroupShell(groupKey, groups[groupKey] || groupKey, 'grid grid-cols-1 md:grid-cols-2 gap-3'));
            var $list = $group.find('.feature-card-list');

            groupFeatures.forEach(function (feature) {
                $list.append(
                    '<label class="flex items-start gap-3 p-4 rounded-2xl border border-gray-200 hover:border-blue-300 transition cursor-pointer">' +
                        '<input type="checkbox"' +
                            ' class="toggle feature-toggle mt-1"' +
                            ' data-feature-key="' + sfaEscape(feature.key) + '"' +
                            (feature.enabled ? ' checked' : '') + ' />' +
                        '<div class="min-w-0">' +
                            '<div class="flex flex-wrap items-center gap-2">' +
                                '<span class="font-semibold text-sm text-gray-800">' + sfaEscape(feature.label || feature.key) + '</span>' +
                                sfaDefaultBadge(feature.is_override === true) +
                            '</div>' +
                            sfaDescription(feature.description, 'text-xs') +
                        '</div>' +
                    '</label>'
                );
            });

            $target.append($group);
        });
    }

    function sfaRenderFeatureCards(response) {
        var $target = $('#feature-groups-school-feature-access');
        $target.empty();

        var modules = response.modules;

        if (Object.prototype.toString.call(modules) === '[object Array]' && modules.length) {
            sfaRenderModules(response, modules);
            return;
        }

        sfaRenderFlatFeatures(response);
    }

    function sfaRenderSchoolHeader(response) {
        var school = response.school || {};
        var nama = school.nama_sekolah || sfaDecode(sfaCurrentSchoolName);
        var npsn = school.npsn ? 'NPSN: ' + school.npsn : 'Atur fitur yang dapat diakses oleh sekolah ini.';

        $('#school-feature-access-modal-school-name').text(nama || 'Akses Fitur Sekolah');
        $('#school-feature-access-modal-school-npsn').text(npsn);
    }

    function sfaLoadSchoolFeatures(schoolId, role, isInitial) {
        var base = sfaBaseUrl();
        if (!base || !schoolId) return;

        sfaCurrentSchoolId = schoolId;
        sfaIsLoadingRole = true;

        var $loading = $('#loading-feature-access-detail');
        var $error = $('#error-feature-access-detail');
        var $target = $('#feature-groups-school-feature-access');
        var $button = $('#save-school-feature-access');

        $error.addClass('hidden');
        sfaSetRoleTabsDisabled(true);

        if (isInitial) {
            $target.empty();
            $loading.removeClass('hidden');
        } else {
            $loading.addClass('hidden');
            $target.html(
                '<div class="py-10 flex items-center justify-center gap-2 text-sm text-gray-500">' +
                    '<span class="w-5 h-5 rounded-full border-2 border-blue-200 border-t-[#4189e0] animate-spin"></span>' +
                    'Memuat fitur peran...' +
                '</div>'
            );
        }

        $button.prop('disabled', true);

        $.ajax({
            url: base + '/' + encodeURIComponent(schoolId) + '?role=' + encodeURIComponent(role || '*'),
            method: 'GET',
            success: function (response) {
                sfaIsLoadingRole = false;
                $loading.addClass('hidden');

                sfaRoles = response.roles || sfaRoles;
                sfaSelectedRole = response.selected_role || role || '*';

                sfaRenderSchoolHeader(response);
                sfaRenderRoleTabs(sfaRoles, sfaSelectedRole);
                sfaRenderFeatureCards(response);

                sfaSetRoleTabsDisabled(false);
                $button.prop('disabled', false);
            },
            error: function (xhr, status, error) {
                sfaIsLoadingRole = false;
                $loading.addClass('hidden');
                $error.removeClass('hidden');
                $target.empty();
                sfaSetRoleTabsDisabled(false);
                $button.prop('disabled', false);
                console.error('Gagal memuat fitur sekolah:', status, error);
            }
        });
    }

    function sfaOpenSchool(schoolId, schoolName) {
        if (!sfaBaseUrl() || !schoolId) return;

        sfaCurrentSchoolId = schoolId;
        sfaCurrentSchoolName = schoolName || '';
        sfaSelectedRole = '*';

        var modal = document.getElementById('school-feature-access-modal');

        $('#school-feature-access-modal-school-name').text(sfaDecode(schoolName) || 'Akses Fitur Sekolah');
        $('#school-feature-access-modal-school-npsn').text('Atur fitur yang dapat diakses oleh sekolah ini.');
        $('#role-tabs-school-feature-access').empty();

        if (modal && typeof modal.showModal === 'function') {
            modal.showModal();
        }

        sfaLoadSchoolFeatures(schoolId, '*', true);
    }

    /* ---------------------------------------------
     * SAVE
     * ------------------------------------------- */

    function sfaSaveSchoolFeatures() {
        var base = sfaBaseUrl();
        if (!base || !sfaCurrentSchoolId) return;
        if (sfaIsSaving) return;

        var features = {};

        $('#feature-groups-school-feature-access').find('.feature-toggle').each(function () {
            features[this.dataset.featureKey] = this.checked;
        });

        if (!Object.keys(features).length) {
            sfaNotify('error', 'Tidak ada fitur yang dapat disimpan.');
            return;
        }

        sfaIsSaving = true;

        var $button = $('#save-school-feature-access');
        $button.prop('disabled', true);
        sfaSetRoleTabsDisabled(true);

        fetch(base + '/' + encodeURIComponent(sfaCurrentSchoolId), {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': sfaCsrfToken()
            },
            body: JSON.stringify({
                role: sfaSelectedRole || '*',
                features: features,
                _token: sfaCsrfToken()
            })
        })
            .then(function (response) {
                return response.json().catch(function () {
                    return {};
                }).then(function (body) {
                    return { ok: response.ok, status: response.status, body: body };
                });
            })
            .then(function (result) {
                sfaIsSaving = false;
                $button.prop('disabled', false);
                sfaSetRoleTabsDisabled(false);

                if (result.ok && result.body && result.body.status === 'success') {
                    var modal = document.getElementById('school-feature-access-modal');
                    if (modal) modal.close();

                    sfaNotify('success', result.body.message);
                    sfaPaginateSchools(sfaCurrentPage, $('#search_school').val());
                    return;
                }

                var message = (result.body && result.body.message)
                    ? result.body.message
                    : 'Gagal menyimpan pengaturan fitur.';

                sfaNotify('error', message);
            })
            .catch(function (error) {
                sfaIsSaving = false;
                $button.prop('disabled', false);
                sfaSetRoleTabsDisabled(false);
                console.error('Gagal menyimpan pengaturan fitur:', error);
                sfaNotify('error', 'Terjadi kesalahan saat menyimpan pengaturan fitur.');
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

    $(document).on('change', '#feature-groups-school-feature-access .module-toggle', function () {
        sfaSyncModuleState($(this).closest('.feature-module'));
    });

    $(document).on('change', '#feature-groups-school-feature-access .sub-feature-toggle', function () {
        sfaUpdateModuleCount($(this).closest('.feature-module'));
    });

    $(document).on('click', '#role-tabs-school-feature-access .role-tab', function (event) {
        event.preventDefault();

        if (sfaIsSaving || sfaIsLoadingRole) return;

        var role = this.getAttribute('data-role-key');
        if (!role || role === sfaSelectedRole || !sfaCurrentSchoolId) return;

        sfaSelectedRole = role;
        sfaSetRoleTabsDisabled(true);
        sfaLoadSchoolFeatures(sfaCurrentSchoolId, role, false);
    });

    $(document).on('click', '.btn-open-school-feature-access', function (event) {
        event.preventDefault();

        sfaOpenSchool(
            this.getAttribute('data-school-id'),
            this.getAttribute('data-school-name')
        );
    });

    $(document).on('click', '#save-school-feature-access', function (event) {
        event.preventDefault();
        sfaSaveSchoolFeatures();
    });

    // Expose the entry points for inline callers / debugging.
    window.sfaOpenSchool = sfaOpenSchool;
    window.sfaPaginateSchools = sfaPaginateSchools;
})();
