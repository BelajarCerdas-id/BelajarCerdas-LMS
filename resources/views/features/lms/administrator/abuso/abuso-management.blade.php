@include('components/sidebar-beranda', ['headerSideNav' => 'ABUSO (BETA)'])

@php($abusoRole = $role ?? Auth::user()->role)
@php($abusoMode = in_array(request('mode'), ['school', 'subject', 'class', 'teacher'], true) ? request('mode') : 'school')

@if (in_array(strtolower(Auth::user()->role), ['administrator', 'admin']))
    <div id="abuso-root"
        class="relative left-0 md:left-72.5 w-full md:w-[calc(100%-290px)] min-h-screen bg-[#F8FAFC] transition-all duration-500 ease-in-out z-20 pb-20"
        data-options-url="{{ route('lms.office.abuso.options', ['role' => $abusoRole]) }}"
        data-data-url="{{ route('lms.office.abuso.data', ['role' => $abusoRole]) }}"
        data-export-url="{{ route('lms.office.abuso.export', ['role' => $abusoRole]) }}"
        data-export-stream-url="{{ Route::has('lms.office.abuso.export.stream') ? route('lms.office.abuso.export.stream', ['role' => $abusoRole]) : '' }}"
        data-mode="{{ $abusoMode }}"
        data-role="{{ $abusoRole }}">
        <div class="mt-4 sm:mt-6 mx-4 sm:mx-8 space-y-6">

            <!-- HERO HEADER -->
            <section>
                <div class="rounded-3xl p-4 sm:p-5 text-white shadow-xl overflow-hidden relative border border-white/10 bg-[#0071BC]" style="background: linear-gradient(135deg, #0071BC 0%, #004f84 60%, #002b49 100%) !important;">
                    <div class="absolute right-0 top-0 opacity-10 pointer-events-none select-none">
                        <i class="fa-solid fa-file-excel text-[180px] translate-x-12 -translate-y-8"></i>
                    </div>

                    <div class="relative z-10 flex flex-col md:flex-row md:items-center justify-between gap-4">
                        <div>
                            <div class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white/20 text-[11px] font-semibold tracking-wider uppercase mb-1.5">
                                <i class="fa-solid fa-shield-halved text-[10px]"></i>
                                Site Admin Tools
                            </div>
                            <h1 class="text-lg sm:text-xl font-extrabold tracking-tight whitespace-nowrap">
                                ABUSO (BETA)
                            </h1>
                            <p class="mt-1 text-sky-100/90 text-xs sm:text-sm max-w-2xl leading-snug">
                                Ekspor jawaban ujian siswa <span class="font-semibold text-white">tanpa menyertakan teks soal</span>.
                                Setiap baris memuat jawaban siswa, kunci jawaban, dan status penilaian:
                                <span class="font-semibold text-white">Benar, Salah, Parsial, Kosong, Belum Dinilai</span>.
                                Proses utama per sekolah, dengan sub-menu per mapel, kelas, atau guru.
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-2 shrink-0">
                            <button id="abuso-export-combined" type="button"
                                class="cursor-pointer inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-emerald-500 hover:bg-emerald-600 active:scale-95 text-white font-semibold text-xs transition-all shadow-md backdrop-blur-md border border-white/20 disabled:opacity-50 disabled:cursor-not-allowed"
                                title="Unduh seluruh grup terfilter dalam satu file Excel">
                                <i class="fa-solid fa-file-excel text-sm"></i>
                                <span class="abuso-btn-label">Export Combined (Excel)</span>
                            </button>
                            <button id="abuso-export-individual" type="button"
                                class="cursor-pointer inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-white/15 hover:bg-white/25 active:scale-95 text-white font-semibold text-xs transition-all shadow-md backdrop-blur-md border border-white/20 disabled:opacity-50 disabled:cursor-not-allowed"
                                title="Unduh ZIP berisi satu file Excel per grup">
                                <i class="fa-solid fa-file-zipper text-sm"></i>
                                <span class="abuso-btn-label">Export Individual (ZIP)</span>
                            </button>
                        </div>
                    </div>
                </div>
            </section>

            <!-- MODE TABS -->
            <nav class="flex flex-wrap items-center gap-3" aria-label="Mode pengelompokan ABUSO">
                @foreach ([
                    'school' => ['label' => 'Per Sekolah', 'icon' => 'fa-school'],
                    'subject' => ['label' => 'Per Mapel', 'icon' => 'fa-book'],
                    'class' => ['label' => 'Per Kelas', 'icon' => 'fa-people-roof'],
                    'teacher' => ['label' => 'Per Guru', 'icon' => 'fa-chalkboard-user'],
                ] as $modeValue => $modeMeta)
                    <a href="{{ route('lms.office.abuso.view', ['role' => $abusoRole, 'mode' => $modeValue]) }}"
                        data-abuso-mode="{{ $modeValue }}"
                        aria-current="{{ $abusoMode === $modeValue ? 'page' : 'false' }}"
                        class="abuso-tab cursor-pointer inline-flex items-center gap-2 px-5 py-3 rounded-2xl font-bold text-sm transition-all {{ $abusoMode === $modeValue ? 'bg-[#0071BC] text-white shadow-xs' : 'bg-white text-slate-700 border border-slate-200 hover:bg-slate-100' }}">
                        <i class="fa-solid {{ $modeMeta['icon'] }} text-base"></i>
                        <span>{{ $modeMeta['label'] }}</span>
                    </a>
                @endforeach
            </nav>

            <!-- FILTER BAR -->
            <section class="bg-white rounded-3xl p-4 sm:p-6 shadow-xs border border-slate-200">
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    <div class="flex flex-col gap-1.5">
                        <label for="abuso-school-filter" class="text-xs font-semibold text-slate-500 uppercase tracking-wider">
                            Sekolah
                        </label>
                        <select id="abuso-school-filter"
                            class="w-full h-11 bg-white border border-gray-300 rounded-xl px-4 pr-10 text-sm font-medium text-gray-700 outline-none transition-all duration-200 hover:border-gray-400 focus:border-[#0071BC] focus:ring-2 focus:ring-[#0071BC]/20 cursor-pointer">
                            <option value="all">Semua Sekolah</option>
                        </select>
                    </div>

                    <div id="abuso-group-wrap"
                        class="flex flex-col gap-1.5 {{ $abusoMode === 'school' ? 'invisible pointer-events-none' : '' }}">
                        <label for="abuso-group-filter" id="abuso-group-label" class="text-xs font-semibold text-slate-500 uppercase tracking-wider">
                            Mapel
                        </label>
                        <select id="abuso-group-filter"
                            class="w-full h-11 bg-white border border-gray-300 rounded-xl px-4 pr-10 text-sm font-medium text-gray-700 outline-none transition-all duration-200 hover:border-gray-400 focus:border-[#0071BC] focus:ring-2 focus:ring-[#0071BC]/20 cursor-pointer">
                            <option value="">Semua Mapel</option>
                        </select>
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <label for="abuso-search" class="text-xs font-semibold text-slate-500 uppercase tracking-wider">
                            Pencarian
                        </label>
                        <input id="abuso-search" type="search" autocomplete="OFF"
                            placeholder="Cari nama grup..."
                            class="w-full h-11 bg-white border border-gray-300 rounded-xl px-4 text-sm font-medium text-gray-700 outline-none transition-all duration-200 hover:border-gray-400 focus:border-[#0071BC] focus:ring-2 focus:ring-[#0071BC]/20">
                    </div>

                    <div class="flex flex-col justify-end">
                        <button id="abuso-reset" type="button"
                            class="cursor-pointer inline-flex items-center justify-center gap-2 h-11 px-4 rounded-xl bg-slate-100 hover:bg-slate-200 active:scale-95 text-slate-700 font-semibold text-sm transition-all border border-slate-200">
                            <i class="fa-solid fa-arrows-rotate text-sm"></i>
                            <span>Reset Filter</span>
                        </button>
                    </div>
                </div>

                <p class="mt-3 text-xs text-slate-500">
                    <i class="fa-solid fa-circle-info text-[11px] mr-1 text-[#0071BC]"></i>
                    Per status: Benar, Salah, Parsial, Kosong, Belum Dinilai.
                </p>
            </section>

            <!-- INLINE ALERT -->
            <div id="abuso-alert" class="hidden rounded-2xl border px-4 py-3 text-sm font-medium" role="alert"></div>

            <!-- SUMMARY CARDS -->
            <section class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="bg-white rounded-2xl p-4 sm:p-5 border border-slate-200 shadow-xs flex items-center gap-4">
                    <div class="w-12 h-12 rounded-xl bg-slate-100 text-slate-700 flex items-center justify-center text-xl shrink-0">
                        <i class="fa-solid fa-layer-group"></i>
                    </div>
                    <div>
                        <div class="text-xs font-semibold text-slate-500 uppercase tracking-wider">Grup</div>
                        <div class="text-xl sm:text-2xl font-bold text-slate-800" id="abuso-summary-groups">0</div>
                    </div>
                </div>

                <div class="bg-white rounded-2xl p-4 sm:p-5 border border-blue-200 bg-blue-50/20 shadow-xs flex items-center gap-4">
                    <div class="w-12 h-12 rounded-xl bg-blue-100 text-[#0071BC] flex items-center justify-center text-xl shrink-0">
                        <i class="fa-solid fa-clipboard-list"></i>
                    </div>
                    <div>
                        <div class="text-xs font-semibold text-blue-600 uppercase tracking-wider">Assessment</div>
                        <div class="text-xl sm:text-2xl font-bold text-blue-700" id="abuso-summary-assessments">0</div>
                    </div>
                </div>

                <div class="bg-white rounded-2xl p-4 sm:p-5 border border-emerald-200 bg-emerald-50/20 shadow-xs flex items-center gap-4">
                    <div class="w-12 h-12 rounded-xl bg-emerald-100 text-emerald-600 flex items-center justify-center text-xl shrink-0">
                        <i class="fa-solid fa-user-graduate"></i>
                    </div>
                    <div>
                        <div class="text-xs font-semibold text-emerald-600 uppercase tracking-wider">Siswa</div>
                        <div class="text-xl sm:text-2xl font-bold text-emerald-700" id="abuso-summary-students">0</div>
                    </div>
                </div>

                <div class="bg-white rounded-2xl p-4 sm:p-5 border border-amber-200 bg-amber-50/20 shadow-xs flex items-center gap-4">
                    <div class="w-12 h-12 rounded-xl bg-amber-100 text-amber-600 flex items-center justify-center text-xl shrink-0">
                        <i class="fa-solid fa-key"></i>
                    </div>
                    <div>
                        <div class="text-xs font-semibold text-amber-600 uppercase tracking-wider">Jawaban</div>
                        <div class="text-xl sm:text-2xl font-bold text-amber-700" id="abuso-summary-answers">0</div>
                    </div>
                </div>
            </section>

            <!-- DATA TABLE -->
            <section class="bg-white rounded-3xl shadow-xs border border-slate-200 overflow-hidden">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 px-4 sm:px-6 py-4 border-b border-slate-100">
                    <h2 class="text-sm font-bold text-slate-800">Daftar Grup Jawaban</h2>
                    <span id="abuso-total-info" class="text-xs font-semibold text-slate-500">0 grup</span>
                </div>

                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-slate-50 text-slate-600 font-semibold border-b border-slate-200 text-left">
                            <tr>
                                <th class="py-3 px-4">Grup</th>
                                <th class="py-3 px-4">Sekolah</th>
                                <th class="py-3 px-4 text-center">Assessment</th>
                                <th class="py-3 px-4 text-center">Siswa</th>
                                <th class="py-3 px-4 text-center">Jawaban</th>
                                <th class="py-3 px-4 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="abuso-table-body" class="divide-y divide-slate-100 text-slate-700">
                            <tr>
                                <td colspan="6" class="text-center py-10 text-slate-400">
                                    <i class="fa-solid fa-spinner fa-spin text-2xl text-[#0071BC] mb-2"></i>
                                    <p>Memuat grup jawaban...</p>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div id="abuso-empty" class="hidden flex-col items-center justify-center gap-2 px-4 py-14 text-center">
                    <div class="w-12 h-12 rounded-full bg-slate-100 text-slate-400 flex items-center justify-center text-xl">
                        <i class="fa-solid fa-folder-open"></i>
                    </div>
                    <p class="text-sm text-slate-500">Belum ada grup jawaban yang cocok dengan filter saat ini.</p>
                </div>

                <div class="flex flex-col sm:flex-row items-center justify-between gap-4 px-4 sm:px-6 py-4 border-t border-slate-100">
                    <div id="abuso-page-info" class="text-xs text-slate-500">Halaman 1 dari 1</div>
                    <div class="flex items-center gap-2">
                        <button id="abuso-prev" type="button" disabled
                            class="cursor-pointer inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white hover:bg-slate-100 text-slate-700 font-semibold text-xs border border-slate-200 transition-all disabled:opacity-50 disabled:cursor-not-allowed">
                            <i class="fa-solid fa-chevron-left text-[10px]"></i>
                            <span>Sebelumnya</span>
                        </button>
                        <button id="abuso-next" type="button" disabled
                            class="cursor-pointer inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white hover:bg-slate-100 text-slate-700 font-semibold text-xs border border-slate-200 transition-all disabled:opacity-50 disabled:cursor-not-allowed">
                            <span>Berikutnya</span>
                            <i class="fa-solid fa-chevron-right text-[10px]"></i>
                        </button>
                    </div>
                </div>
            </section>

        </div>
    </div>

    <!-- EXPORT PROGRESS OVERLAY -->
    <div id="abuso-export-overlay"
        class="hidden fixed inset-0 z-[999999] items-center justify-center bg-slate-900/50 px-4"
        role="dialog" aria-modal="true" aria-labelledby="abuso-export-title">
        <div class="w-full max-w-md bg-white rounded-3xl shadow-xl border border-slate-200 p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div class="flex items-center gap-3">
                    <div class="w-11 h-11 rounded-xl bg-emerald-100 text-emerald-600 flex items-center justify-center text-xl shrink-0">
                        <i class="fa-solid fa-file-excel"></i>
                    </div>
                    <div>
                        <h2 id="abuso-export-title" class="text-base font-bold text-slate-800">Export ABUSO</h2>
                        <p id="abuso-export-status" class="text-xs text-slate-500">Menyiapkan data export...</p>
                    </div>
                </div>
                <span id="abuso-export-percent" class="text-sm font-bold text-[#0071BC]">0%</span>
            </div>

            <div class="space-y-1.5">
                <div class="w-full h-2.5 rounded-full bg-slate-100 overflow-hidden">
                    <div id="abuso-export-bar" class="h-full rounded-full bg-[#0071BC] transition-all duration-300" style="width: 0%"></div>
                </div>
                <div class="flex items-center justify-between gap-3 text-xs text-slate-500">
                    <span id="abuso-export-count">0 dari 0</span>
                    <span id="abuso-export-filename" class="hidden truncate max-w-[60%] text-slate-400"></span>
                </div>
            </div>

            <p class="text-xs text-amber-600 leading-snug">
                <i class="fa-solid fa-triangle-exclamation text-[11px] mr-1"></i>
                Jangan tutup tab ini sampai proses export selesai.
            </p>

            <div class="flex justify-end">
                <button id="abuso-export-cancel" type="button"
                    class="cursor-pointer inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 active:scale-95 text-slate-700 font-semibold text-xs transition-all border border-slate-200">
                    <i class="fa-solid fa-xmark text-xs"></i>
                    <span>Tutup</span>
                </button>
            </div>
        </div>
    </div>

    <script src="{{ asset('assets/js/features/lms/administrator/abuso/abuso-management.js') }}?v=2"></script>
@else
    <div class="flex flex-col min-h-screen items-center justify-center">
        <p class="text-xl font-bold text-red-600">Akses Ditolak</p>
        <p class="text-sm text-gray-500">Halaman ini hanya dapat diakses oleh Administrator Utama.</p>
    </div>
@endif
