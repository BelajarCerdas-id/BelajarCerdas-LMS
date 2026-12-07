@include('components.sidebar-beranda', [
    'headerSideNav' => 'Akses Fitur Sekolah',
])

@if (in_array(strtolower((string) Auth::user()->role), ['administrator', 'superadmin', 'super admin']))
    <div class="relative left-0 md:left-72.5 w-full md:w-[calc(100%-290px)] min-h-screen bg-white transition-all duration-500 ease-in-out z-20">
        <div class="mt-4 sm:mt-6 mb-10 mx-4 sm:mx-7.5">

            <main>
                <section id="container-school-feature-access" data-role="{{ $role }}"
                    class="bg-white shadow-sm p-4 sm:p-6 rounded-2xl border border-gray-200">

                    <!-- Header -->
                    <div class="flex flex-col gap-5">

                        <!-- TITLE -->
                        <div>
                            <h1 class="text-2xl font-bold text-gray-800">
                                Akses Fitur Sekolah
                            </h1>

                            <p class="text-sm text-gray-500 mt-1 leading-relaxed">
                                Atur fitur LMS mana saja yang dapat diakses oleh setiap sekolah.
                                Fitur yang tidak diaktifkan akan disembunyikan dari menu dan diblokir
                                saat diakses oleh pengguna sekolah tersebut.
                            </p>
                        </div>

                        <!-- ACTION -->
                        <div class="flex flex-col sm:flex-row gap-3 sm:items-center sm:justify-between">

                            <!--- search bar --->
                            <div class="">
                                <label class="input input-bordered outline-none border-gray-300 flex items-center gap-2 w-full">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 opacity-70" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35m0 0A7.5 7.5 0 1111 3a7.5 7.5 0 015.65 13.65z" />
                                    </svg>
                                    <input id="search_school" type="search" class="grow text-sm" placeholder="Cari nama sekolah atau NPSN..." autocomplete="OFF" />
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Table -->
                    <div class="overflow-x-auto mt-8">
                        <table class="min-w-full text-sm border-separate border-spacing-y-3">
                            <thead class="thead-school-feature-access hidden">
                                <tr class="text-gray-500">
                                    <th class="text-center px-4">
                                        No
                                    </th>
                                    <th class="text-left px-4">
                                        Sekolah
                                    </th>
                                    <th class="text-center px-4">
                                        Jenjang
                                    </th>
                                    <th class="text-center px-4">
                                        Fitur Aktif
                                    </th>
                                    <th class="text-center px-4">
                                        Aksi
                                    </th>
                                </tr>
                            </thead>

                            <tbody id="table-list-school-feature-access">
                                <!-- show data in ajax -->
                            </tbody>
                        </table>
                    </div>

                    <div class="pagination-container-school-feature-access flex justify-center my-4 sm:my-0"></div>

                    <!-- EMPTY MESSAGE -->
                    <div id="empty-message-school-feature-access" class="hidden py-16">

                        <div class="mx-auto bg-linear-to-br from-gray-50 to-gray-100 border-2 border-dashed border-gray-300 rounded-3xl p-10">

                            <div class="flex flex-col items-center justify-center text-center">

                                <!-- icon -->
                                <div class="w-24 h-24 rounded-full bg-white shadow-md flex items-center justify-center">
                                    <i class="fa-solid fa-school text-4xl text-blue-400"></i>
                                </div>

                                <!-- title -->
                                <h2 class="text-2xl font-bold text-gray-700 mt-6">
                                    Sekolah Tidak Ditemukan
                                </h2>

                                <!-- subtitle -->
                                <p class="text-sm text-gray-500 mt-3 max-w-lg leading-relaxed">
                                    Tidak ada data sekolah yang cocok dengan pencarian.
                                    Coba gunakan kata kunci nama sekolah atau NPSN yang lain.
                                </p>
                            </div>
                        </div>
                    </div>

                    <!-- LOADING SCREEN -->
                    <div id="loading-school-feature-access" class="py-16">
                        <div class="mx-auto bg-linear-to-br from-blue-50 to-white border border-blue-100 rounded-3xl p-10 shadow-sm">
                            <div class="flex flex-col items-center justify-center text-center">

                                <!-- loading animation -->
                                <div class="relative">

                                    <!-- outer pulse -->
                                    <div class="w-20 h-20 rounded-full bg-blue-100 animate-pulse"></div>

                                    <!-- inner -->
                                    <div class="absolute inset-0 flex items-center justify-center">
                                        <div class="w-14 h-14 rounded-full border-4 border-blue-200 border-t-[#4189e0] animate-spin"></div>
                                    </div>
                                </div>

                                <!-- title -->
                                <h2 class="text-2xl font-bold text-gray-700 mt-7">
                                    Memuat Data Sekolah
                                </h2>

                                <!-- subtitle -->
                                <p class="text-sm text-gray-500 mt-3 max-w-md leading-relaxed">
                                    Mohon tunggu sebentar, sistem sedang mengambil daftar sekolah dan pengaturan akses fiturnya.
                                </p>

                                <!-- skeleton info -->
                                <div class="mt-8 w-full max-w-lg space-y-3">
                                    <div class="h-4 rounded-full bg-gray-200 animate-pulse"></div>
                                    <div class="h-4 rounded-full bg-gray-200 animate-pulse w-11/12 mx-auto"></div>
                                    <div class="h-4 rounded-full bg-gray-200 animate-pulse w-10/12 mx-auto"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>
            </main>

            <!-- MODAL AKSES FITUR -->
            <dialog id="school-feature-access-modal" class="modal">

                <div class="modal-box bg-white w-11/12 max-w-6xl p-0 rounded-3xl overflow-hidden h-auto max-h-[92vh] flex flex-col">

                    <!-- HEADER -->
                    <div class="shrink-0 bg-linear-to-r from-[#1d4ed8] via-[#2563eb] to-[#3b82f6] px-5 md:px-8 py-6 md:py-7 relative overflow-hidden">

                        <!-- close -->
                        <form method="dialog">
                            <button
                                class="absolute right-4 top-4 md:right-5 md:top-5 w-9 h-9 rounded-full bg-white/20 hover:bg-white/30 text-white transition-all
                                z-10 cursor-pointer flex items-center justify-center">

                                <i class="fa-solid fa-xmark"></i>

                            </button>
                        </form>

                        <div class="relative z-9 flex items-start sm:items-center gap-4 pr-10">

                            <!-- icon -->
                            <div class="w-13 h-13 md:w-15 md:h-15 shrink-0 rounded-2xl bg-white/20 backdrop-blur-sm flex items-center justify-center shadow-lg">
                                <i class="fa-solid fa-toggle-on text-white text-xl md:text-2xl"></i>
                            </div>

                            <!-- title -->
                            <div>
                                <h3 id="school-feature-access-modal-school-name" class="text-xl md:text-2xl font-bold text-white leading-tight">
                                    Akses Fitur Sekolah
                                </h3>

                                <p id="school-feature-access-modal-school-npsn" class="text-blue-100 text-xs md:text-sm mt-1 leading-relaxed max-w-md">
                                    Atur fitur yang dapat diakses oleh sekolah ini.
                                </p>
                            </div>
                        </div>
                    </div>

                    <!-- SCROLLABLE BODY -->
                    <div class="overflow-y-auto px-5 md:px-8 py-6 md:py-7">

                        <!-- LOADING DETAIL -->
                        <div id="loading-feature-access-detail" class="hidden py-10">
                            <div class="flex flex-col items-center justify-center text-center">
                                <div class="w-12 h-12 rounded-full border-4 border-blue-200 border-t-[#4189e0] animate-spin"></div>
                                <p class="text-sm text-gray-500 mt-4">
                                    Memuat pengaturan fitur sekolah...
                                </p>
                            </div>
                        </div>

                        <!-- ERROR DETAIL -->
                        <div id="error-feature-access-detail" class="hidden py-10">
                            <div class="flex flex-col items-center justify-center text-center">
                                <i class="fa-solid fa-triangle-exclamation text-4xl text-amber-400"></i>
                                <p class="text-sm text-gray-500 mt-4">
                                    Gagal memuat pengaturan fitur sekolah. Silakan coba lagi.
                                </p>
                            </div>
                        </div>

                        <div id="feature-groups-school-feature-access" class="space-y-4">

                            <!-- FILTER PERAN -->
                            <div>
                                <p class="text-xs text-gray-400 leading-relaxed">
                                    Pilih peran untuk mengatur fitur khusus peran. 'Semua Peran' menjadi nilai dasar yang diwarisi peran lain.
                                </p>

                                <div id="role-filter-school-feature-access" class="flex flex-wrap gap-2 mt-3" role="group" aria-label="Filter peran">
                                    <!-- chip peran dirender oleh JS -->
                                </div>

                                <div class="flex flex-wrap items-center gap-2 mt-2">
                                    <button type="button" id="role-filter-select-all"
                                        class="text-[11px] font-semibold text-[#2563eb] hover:underline cursor-pointer">
                                        Pilih semua
                                    </button>
                                    <span class="text-gray-300 text-[11px]">|</span>
                                    <button type="button" id="role-filter-clear"
                                        class="text-[11px] font-semibold text-gray-500 hover:underline cursor-pointer">
                                        Kosongkan
                                    </button>
                                </div>
                            </div>

                            <!-- TOOLBAR PERUBAHAN -->
                            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-4">
                                <p id="pending-changes-count" class="text-xs font-semibold text-gray-600">
                                    0 perubahan tertunda
                                </p>

                                <div class="flex items-center gap-2">
                                    <button type="button" id="reset-feature-changes"
                                        class="h-9 px-4 rounded-xl border border-gray-200 bg-white text-gray-600 text-xs font-semibold hover:border-gray-300 transition-all cursor-pointer disabled:cursor-not-allowed disabled:opacity-50">
                                        Reset
                                    </button>

                                    <button type="button" id="apply-feature-changes" disabled
                                        class="h-9 px-4 rounded-xl bg-linear-to-r from-[#2563eb] to-[#3b82f6] text-white text-xs font-semibold transition-all shadow-sm hover:shadow cursor-pointer disabled:cursor-not-allowed disabled:opacity-50">
                                        <i class="fa-solid fa-paper-plane mr-1"></i>
                                        Terapkan Perubahan
                                    </button>
                                </div>
                            </div>

                            <p class="text-[11px] text-gray-400 leading-relaxed">
                                Matikan modul utama untuk menutup seluruh sub-fitur di dalamnya.
                                Sub-fitur tetap menyimpan pilihannya dan bisa diaktifkan kembali.
                            </p>

                            <!-- TABEL FITUR -->
                            <div class="overflow-x-auto border border-gray-200 rounded-2xl">
                                <table id="feature-table-school-feature-access" class="min-w-full text-sm">
                                    <thead id="feature-table-head-school-feature-access" class="bg-gray-50"></thead>
                                    <tbody id="feature-table-body-school-feature-access"></tbody>
                                </table>
                            </div>
                        </div>

                        <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    </div>
                </div>

                <form method="dialog" class="modal-backdrop">
                    <button>Close</button>
                </form>
            </dialog>

            <!-- MODAL KONFIRMASI PERUBAHAN -->
            <dialog id="school-feature-apply-modal" class="modal">

                <div class="modal-box bg-white w-11/12 max-w-3xl p-0 rounded-3xl overflow-hidden h-auto max-h-[92vh] flex flex-col">

                    <div class="shrink-0 bg-linear-to-r from-[#1d4ed8] via-[#2563eb] to-[#3b82f6] px-5 md:px-8 py-5 relative overflow-hidden">

                        <form method="dialog">
                            <button
                                class="absolute right-4 top-4 w-9 h-9 rounded-full bg-white/20 hover:bg-white/30 text-white transition-all z-10 cursor-pointer flex items-center justify-center">
                                <i class="fa-solid fa-xmark"></i>
                            </button>
                        </form>

                        <div class="relative z-9 flex items-center gap-3 pr-10">
                            <div class="w-12 h-12 shrink-0 rounded-2xl bg-white/20 backdrop-blur-sm flex items-center justify-center">
                                <i class="fa-solid fa-list-check text-white text-lg"></i>
                            </div>
                            <div>
                                <h3 class="text-lg md:text-xl font-bold text-white leading-tight">
                                    Konfirmasi Perubahan
                                </h3>
                                <p class="text-blue-100 text-xs mt-1">
                                    Tinjau perubahan sebelum disimpan.
                                </p>
                            </div>
                        </div>
                    </div>

                    <div class="overflow-y-auto px-5 md:px-8 py-5">
                        <p class="text-xs text-gray-500 mb-3">
                            <span id="apply-changes-count" class="font-semibold text-gray-700">0</span>
                            perubahan akan disimpan.
                        </p>

                        <div class="overflow-x-auto overflow-y-auto max-h-80 border border-gray-200 rounded-2xl">
                            <table class="min-w-full text-sm">
                                <thead class="bg-gray-50 text-gray-500 text-xs">
                                    <tr>
                                        <th class="text-left px-3 py-2">Fitur</th>
                                        <th class="text-left px-3 py-2">Peran</th>
                                        <th class="text-center px-3 py-2">Dari</th>
                                        <th class="text-center px-3 py-2">Ke</th>
                                    </tr>
                                </thead>
                                <tbody id="apply-changes-table"></tbody>
                            </table>
                        </div>
                    </div>

                    <div class="shrink-0 flex flex-col sm:flex-row justify-end gap-3 px-5 md:px-8 py-4 border-t border-gray-100">
                        <button type="button" id="apply-changes-cancel"
                            class="h-11 px-6 rounded-2xl border border-gray-200 bg-white text-gray-600 text-sm font-semibold cursor-pointer">
                            Batal
                        </button>

                        <button type="button" id="apply-changes-confirm"
                            class="h-11 px-6 rounded-2xl bg-linear-to-r from-[#2563eb] to-[#3b82f6] text-white text-sm font-semibold shadow-lg cursor-pointer disabled:cursor-not-allowed disabled:opacity-50">
                            <i class="fa-solid fa-floppy-disk mr-2"></i>
                            Konfirmasi & Simpan
                        </button>
                    </div>
                </div>

                <form method="dialog" class="modal-backdrop">
                    <button>Close</button>
                </form>
            </dialog>

            <!-- MODAL HASIL PENYIMPANAN -->
            <dialog id="school-feature-result-modal" class="modal">

                <div class="modal-box bg-white w-11/12 max-w-3xl p-0 rounded-3xl overflow-hidden h-auto max-h-[92vh] flex flex-col">

                    <div class="shrink-0 bg-linear-to-r from-emerald-600 via-emerald-500 to-teal-500 px-5 md:px-8 py-5 relative overflow-hidden">

                        <form method="dialog">
                            <button
                                class="absolute right-4 top-4 w-9 h-9 rounded-full bg-white/20 hover:bg-white/30 text-white transition-all z-10 cursor-pointer flex items-center justify-center">
                                <i class="fa-solid fa-xmark"></i>
                            </button>
                        </form>

                        <div class="relative z-9 flex items-center gap-3 pr-10">
                            <div class="w-12 h-12 shrink-0 rounded-2xl bg-white/20 backdrop-blur-sm flex items-center justify-center">
                                <i class="fa-solid fa-circle-check text-white text-lg"></i>
                            </div>
                            <div>
                                <h3 class="text-lg md:text-xl font-bold text-white leading-tight">
                                    Perubahan Diterapkan
                                </h3>
                                <p class="text-emerald-50 text-xs mt-1">
                                    Pengaturan akses fitur sekolah berhasil disimpan.
                                </p>
                            </div>
                        </div>
                    </div>

                    <div class="overflow-y-auto px-5 md:px-8 py-5">
                        <p class="text-xs text-gray-500 mb-3">
                            <span id="result-changes-count" class="font-semibold text-gray-700">0</span>
                            perubahan tersimpan.
                        </p>

                        <div class="overflow-x-auto overflow-y-auto max-h-80 border border-gray-200 rounded-2xl">
                            <table class="min-w-full text-sm">
                                <thead class="bg-gray-50 text-gray-500 text-xs">
                                    <tr>
                                        <th class="text-left px-3 py-2">Fitur</th>
                                        <th class="text-left px-3 py-2">Peran</th>
                                        <th class="text-center px-3 py-2">Dari</th>
                                        <th class="text-center px-3 py-2">Ke</th>
                                    </tr>
                                </thead>
                                <tbody id="result-changes-table"></tbody>
                            </table>
                        </div>
                    </div>

                    <div class="shrink-0 flex justify-end px-5 md:px-8 py-4 border-t border-gray-100">
                        <button type="button" id="result-close"
                            class="h-11 px-6 rounded-2xl bg-[#2563eb] hover:bg-[#1d4ed8] text-white text-sm font-semibold transition-all cursor-pointer">
                            Tutup
                        </button>
                    </div>
                </div>

                <form method="dialog" class="modal-backdrop">
                    <button>Close</button>
                </form>
            </dialog>
        </div>
    </div>
@else
    <div class="flex flex-col min-h-screen items-center justify-center">
        <p>ALERT SEMENTARA</p>
        <p>Anda tidak memiliki akses ke halaman ini.</p>
    </div>
@endif

<script src="{{ asset('assets/js/features/lms/administrator/office-management/school-feature-access.js') }}"></script>
