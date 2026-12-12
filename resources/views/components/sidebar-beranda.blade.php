<x-script></x-script>

<link rel="stylesheet" href="{{ asset('assets/css/sidebar.css') }}?v={{ file_exists(public_path('assets/css/sidebar.css')) ? filemtime(public_path('assets/css/sidebar.css')) : time() }}">
@if (session('sudo_original_id'))
    <div class="fixed top-0 inset-x-0 z-[9999] bg-amber-500 text-white text-sm shadow-md">
        <div class="max-w-7xl mx-auto px-4 py-2 flex flex-wrap items-center justify-between gap-2">
            <span>
                <i class="fa-solid fa-user-secret mr-1"></i>
                Sesi sudo: kamu masuk sebagai <strong>{{ Auth::user()->email }}</strong> ({{ Auth::user()->role }})
            </span>
            <form method="POST" action="{{ route('admin.sudo.leave', [Auth::user()->role]) }}" class="flex items-center gap-2">
                @csrf
                <button type="submit" class="px-3 py-1 rounded-lg bg-white/20 hover:bg-white/30 font-medium">Kembali ke akun admin</button>
            </form>
        </div>
    </div>
@endif

@if (Auth::user()->role === 'Siswa')
    <aside class="sidebar-beranda-student hidden md:flex flex-col w-72 bg-linear-to-b from-[#0B7FCB] to-[#004f84] text-white">

        <!-- HEADER (SCHOOL LOGO) -->
        <div class="h-28 bg-white flex flex-col items-center justify-center border-b border-slate-100 px-6 shrink-0">
            <div id="logo-wrapper" class="flex items-center justify-center overflow-hidden">
                @if(!empty(Auth::user()->StudentProfile->SchoolPartner->logo))
                    <img id="school-logo-preview" src="{{ asset(Auth::user()->StudentProfile->SchoolPartner->logo) }}" class="h-16 w-auto object-contain">
                @else
                    <div class="w-14 h-14 rounded-2xl bg-[#0071BC] text-white flex items-center justify-center text-xl shadow-sm">
                        <i class="fa-solid fa-school"></i>
                    </div>
                @endif
            </div>
            @if(empty(Auth::user()->StudentProfile->SchoolPartner->logo))
                <span class="text-center text-[11px] text-slate-400 mt-2">
                    Logo sekolah tidak tersedia.
                </span>
            @endif
        </div>

        <div class="flex-1 flex flex-col px-3 py-4 overflow-y-auto">
            <span class="px-3 mb-2 text-[11px] font-bold uppercase tracking-wider text-white/60">Menu Utama</span>
            <ul class="space-y-1">
                <li class="list-menu-sidebar-dekstop-student">
                    @php $isDashboardActive = request()->routeIs('lms.student.dashboard'); @endphp
                    <a href="{{ route('lms.student.dashboard', [
                        'role'       => Auth::user()->role,
                        'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                        'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
                    ]) }}"
                        class="flex items-center gap-3 px-3.5 py-2.5 text-[15px] font-medium rounded-xl transition
                        {{ $isDashboardActive ? 'bg-white text-[#0071BC] font-semibold shadow-sm' : 'text-white/85 hover:bg-white/10 hover:text-white' }}">
                        <i class="fa-solid fa-gauge {{ $isDashboardActive ? 'text-[#0071BC]' : 'text-white/60' }}"></i>
                        <span>Beranda</span>
                    </a>
                </li>
                <li class="list-menu-sidebar-dekstop-student">
                    @php $isLmsActive = request()->routeIs('lms.student.view'); @endphp
                    <a href="{{ route('lms.student.view', [
                            'role'       => Auth::user()->role,
                            'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                            'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
                        ]) }}"
                        class="flex items-center gap-3 px-3.5 py-2.5 text-[15px] font-medium rounded-xl transition
                        {{ $isLmsActive ? 'bg-white text-[#0071BC] font-semibold shadow-sm' : 'text-white/85 hover:bg-white/10 hover:text-white' }}">
                        <i class="fa-solid fa-school-flag {{ $isLmsActive ? 'text-[#0071BC]' : 'text-white/60' }}"></i>
                        <span>LMS</span>
                    </a>
                </li>

                @feature('tka_tryout')
                <li class="list-menu-sidebar-dekstop-student">
                    @php $isTryoutActive = request()->routeIs('lms.student.tka-tryout-period.view'); @endphp
                    @feature('tka_tryout.exam')
                    <a href="{{ route('lms.student.tka-tryout-period.view', [
                            'role'       => Auth::user()->role,
                            'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                            'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
                        ]) }}"
                        class="flex items-center gap-3 px-3.5 py-2.5 text-[15px] font-medium rounded-xl transition
                        {{ $isTryoutActive ? 'bg-white text-[#0071BC] font-semibold shadow-sm' : 'text-white/85 hover:bg-white/10 hover:text-white' }}">
                        <i class="fa-solid fa-stopwatch {{ $isTryoutActive ? 'text-[#0071BC]' : 'text-white/60' }}"></i>
                        <span>Tryout TKA</span>
                    </a>
                    @endfeature
                </li>
                @endfeature

                <!-- LIBRARY -->
                @feature('library')
                <li class="list-item">
                    <div class="flex flex-col">

                        @php
                            $isLibraryActive =
                                request()->routeIs('student.library') ||
                                request()->routeIs('student.library.ppt') ||
                                request()->routeIs('student.library.lks') ||
                                request()->routeIs('student.library.video');
                        @endphp

                        <!-- MAIN MENU -->
                        @feature('library.books')
                        <a href="{{ route('student.library') }}"
                        class="flex items-center justify-between px-3.5 py-2.5 text-[15px] font-medium rounded-xl transition cursor-pointer
                        {{ $isLibraryActive
                                ? 'bg-white text-[#0071BC] font-semibold shadow-sm'
                                : 'text-white/85 hover:bg-white/10 hover:text-white' }}">

                            <div class="flex items-center gap-3">
                                <i class="fa-solid fa-book {{ $isLibraryActive ? 'text-[#0071BC]' : 'text-white/60' }}"></i>
                                <span>Library</span>
                            </div>

                            <i class="fa-solid fa-chevron-down text-xs
                                {{ $isLibraryActive ? 'rotate-180' : '' }}"></i>
                        </a>
                        @endfeature

                        <!-- DROPDOWN -->
                        <div class="{{ $isLibraryActive
                                ? 'ml-4 mt-1 flex flex-col gap-0.5 border-l-2 border-white/25 pl-3'
                                : 'hidden ml-4 mt-1 flex flex-col gap-0.5 border-l-2 border-white/25 pl-3' }}">

                            @feature('library.ppt')
                            <a href="{{ route('student.library.ppt') }}"
                            class="{{ request()->routeIs('student.library.ppt')
                                    ? 'px-3 py-2 text-sm rounded-lg bg-white text-[#0071BC] font-semibold'
                                    : 'px-3 py-2 text-sm rounded-lg text-white/80 hover:bg-white/10 hover:text-white' }}">
                                Power Point
                            </a>
                            @endfeature

                            @feature('library.lks')
                            <a href="{{ route('student.library.lks') }}"
                            class="{{ request()->routeIs('student.library.lks')
                                    ? 'px-3 py-2 text-sm rounded-lg bg-white text-[#0071BC] font-semibold'
                                    : 'px-3 py-2 text-sm rounded-lg text-white/80 hover:bg-white/10 hover:text-white' }}">
                                LKPD
                            </a>
                            @endfeature

                            @feature('library.videos')
                            <a href="{{ route('student.library.video') }}"
                            class="{{ request()->routeIs('student.library.video')
                                    ? 'px-3 py-2 text-sm rounded-lg bg-white text-[#0071BC] font-semibold'
                                    : 'px-3 py-2 text-sm rounded-lg text-white/80 hover:bg-white/10 hover:text-white' }}">
                                Video
                            </a>
                            @endfeature
                        </div>
                    </div>
                </li>
                @endfeature

                @feature('tka_tryout')
                @feature('tka_tryout.simulation')
                <li class="list-menu-sidebar-dekstop-student">
                    @php $isSimulationActive = request()->routeIs('student.tka-subject-list.view'); @endphp
                    <a href="{{ route('student.tka-subject-list.view', [
                            'role' => Auth::user()->role,
                        ]) }}"
                        class="flex items-center gap-3 px-3.5 py-2.5 text-[15px] font-medium rounded-xl transition
                        {{ $isSimulationActive ? 'bg-white text-[#0071BC] font-semibold shadow-sm' : 'text-white/85 hover:bg-white/10 hover:text-white' }}">
                        <i class="fa-solid fa-file-pen {{ $isSimulationActive ? 'text-[#0071BC]' : 'text-white/60' }}"></i>
                        <span>Simulasi Soal TKA</span>
                    </a>
                </li>
                @endfeature
                @endfeature
            </ul>
        </div>

        <!-- FOOTER -->
        <div class="px-3 pb-5 shrink-0">
            <div class="rounded-2xl bg-white/10 border border-white/15 py-4 flex flex-col items-center gap-2">
                <span class="text-[10px] uppercase tracking-wider text-white/60 font-bold">
                    Powered By
                </span>
                <img src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" alt="Belajar Cerdas" class="h-6 object-contain">
            </div>
        </div>
    </aside>

    <div class="relative left-72.5 w-[calc(100%-290px)] transition-all duration-500 ease-in-out hidden md:block">
        <div class="content">
            <div class="sticky top-0 z-40 w-full h-16 sm:h-18 bg-[#0071BC] shadow-sm flex items-center justify-between px-6 sm:px-8 snap-top">
                <header class="text-[20px] font-bold flex items-center gap-3.5">
                    @if (isset($linkBackButton))
                        <a href="{{ $linkBackButton }}">
                            @if (isset($backButton))
                                <div class="flex items-center gap-2">
                                    <button class="font-bold text-xl cursor-pointer text-white">{!! $backButton !!}</button>
                                    <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                                </div>
                            @endif
                        </a>
                    @else
                        @if (isset($backButton))
                            <div class="flex items-center gap-2">
                                <button class="font-bold text-xl cursor-pointer">{!! $backButton !!}</button>
                                <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                            </div>
                        @else
                            <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                        @endif
                    @endif
                </header>

                <div class="list-item-button-profile m-2 z-40">
                    <div class="dropdown-menu hidden lg:block">
                        <div class="flex items-center gap-3.5 relative">
                            <div class="flex flex-col">
                                <span class="text-[12px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->StudentProfile->nama_lengkap ?? '', 20) }}
                                </span>
                                <span class="text-[11px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->role ?? '', 20) }}
                                </span>
                            </div>
                            <i class="fas fa-circle-user text-4xl text-white opacity-85 toggle-menu-button-profile cursor-pointer"></i>

                            <div class="content-dropdown-button-profile absolute right-0 top-full mt-2 bg-white border border-gray-200 shadow-lg w-55 rounded-lg">
                                <a href="{{ route('lms.student.dashboard', [
                                    'role'       => Auth::user()->role,
                                    'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                                    'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
                                ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                        <i class="fa-solid fa-house"></i> Beranda
                                    </div>
                                </a>
                                <a href="{{ route('profile-account-school-partner.view', [
                                    'role'       => Auth::user()->role,
                                    'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                                    'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
                                ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                        <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                    </div>
                                </a>
                                <form action="{{ route('logout') }}" method="POST">
                                    @csrf
                                    <button class="w-full flex items-center pl-3.5 py-3 gap-2 text-[13px] hover:bg-gray-100 cursor-pointer">
                                        <i class="fa-solid fa-arrow-right-from-bracket text-base"></i> Keluar
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Dropdown Profile (Mobile Version Inside Desktop Wrapper?) --}}
                <div class="list-item-button-profile relative lg:hidden z-40">
                    <div class="dropdown-menu">
                        <div class="toggle-menu-button-profile cursor-pointer">
                            <i class="fas fa-circle-user text-4xl text-white"></i>
                        </div>
                        <div class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                            <a href="{{ route('lms.student.dashboard', [
                                'role'       => Auth::user()->role,
                                'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                                'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
                            ]) }}">
                                <div class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                    <i class="fa-solid fa-house"></i> Beranda
                                </div>
                            </a>
                            <a href="{{ route('profile-account-school-partner.view', [
                                'role'       => Auth::user()->role,
                                'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                                'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
                            ]) }}">
                                <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                    <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                </div>
                            </a>
                            <form action="{{ route('logout') }}" method="POST">
                                @csrf
                                <button class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                    <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i> Keluar
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>            
        </div>
    </div>

    <nav class="navbar-beranda-phone sticky top-0 z-40 w-full h-20 flex justify-between items-center md:hidden bg-white shadow-lg px-6">
        <div class="flex items-center h-full">
            <label for="my-drawer-1">
                <i class="fas fa-bars text-2xl relative top-1 cursor-pointer"></i>
            </label>
            <a href="{{ route('lms.student.dashboard', [
                'role'       => Auth::user()->role,
                'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
            ]) }}">
                <img src="{{ asset('assets/images/logo-bc/main-logo-bc.svg') }}" alt="" class="w-30 ml-4">
            </a>
        </div>
        <div class="flex items-center gap-8 text-2xl relative top-1 z-40">
            <div class="list-item-button-profile relative md:hidden">
                <div class="dropdown-menu">
                    <div class="toggle-menu-button-profile cursor-pointer">
                        <i class="fas fa-circle-user text-4xl text-[#0071BC] font-bold"></i>
                    </div>
                    <div class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                        <a href="{{ route('lms.student.dashboard', [
                            'role'       => Auth::user()->role,
                            'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                            'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
                        ]) }}">
                            <div class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                <i class="fa-solid fa-house"></i> Beranda
                            </div>
                        </a>
                        <a href="{{ route('profile-account-school-partner.view', [
                            'role'       => Auth::user()->role,
                            'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                            'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
                        ]) }}">
                            <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                            </div>
                        </a>
                        <form action="{{ route('logout') }}" method="POST">
                            @csrf
                            <button class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i> Keluar
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </nav>

    <div class="drawer md:hidden z-9999">
        <input id="my-drawer-1" type="checkbox" class="drawer-toggle"/>

        <div class="drawer-side">
            <label for="my-drawer-1" class="drawer-overlay"></label>

            <div class="bg-gray-50 min-h-full min-w-[65vw] flex flex-col">
                <header class="h-20 px-4 bg-[#0071BC] flex items-center justify-between shadow-sm">
                    <img src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" class="h-9 object-contain" alt="Belajar Cerdas">
                    <label for="my-drawer-1">
                        <i class="fas fa-xmark text-2xl text-white cursor-pointer"></i>
                    </label>
                </header>

                <!-- CARD SEKOLAH -->
                <div class="relative flex flex-col items-center">

                    <div class="mx-4 mt-4 p-4 flex flex-col items-center">
                        <!-- LOGO -->
                        @if(!empty(Auth::user()->StudentProfile->SchoolPartner->logo))
                            <img src="{{ asset(Auth::user()->StudentProfile->SchoolPartner->logo) }}"
                                class="w-32 h-20 rounded-full object-contain bg-white" alt="Logo Sekolah">
                        @else
                            <div class="w-20 h-20 rounded-full bg-gray-100 flex items-center justify-center border border-gray-200 mb-2">
                                <i class="fa-solid fa-school text-3xl text-gray-400"></i>
                            </div>

                            <span class="text-center text-sm">
                                Logo sekolah tidak tersedia.
                            </span>
                        @endif
                    </div>

                </div>

                <div class="border border-gray-200"></div>

                <div class="flex items-center gap-3 px-4 py-4 mt-2">
                    <i class="fas fa-circle-user text-3xl text-gray-400"></i>
                    <div>
                        <p class="text-sm font-semibold leading-tight">
                            {{ Str::limit(Auth::user()->StudentProfile->nama_lengkap ?? '', 20) }}
                        </p>
                        <p class="text-xs text-gray-500">
                            {{ Auth::user()->role }}
                        </p>
                    </div>
                </div>

                <div class="border border-gray-200"></div>

                <!-- MENU -->
                <ul class="px-3 py-2 space-y-1 text-sm mt-6 flex flex-col gap-4">
                    <li class="list-menu-sidebar-mobile-student">
                        <a href="{{ route('lms.student.dashboard', [
                            'role'       => Auth::user()->role,
                            'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                            'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
                        ]) }}"
                        class="flex items-center gap-3 px-4 py-3 text-md hover:bg-gray-200 transition">
                            <i class="fa-solid fa-home"></i>
                            <span>Beranda</span>
                        </a>
                    </li>

                    <li class="list-menu-sidebar-mobile-student">
                        <a href="{{ route('lms.student.view', [
                            'role'       => Auth::user()->role,
                            'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                            'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
                        ]) }}"
                        class="flex items-center gap-3 px-4 py-3 text-md hover:bg-gray-200 transition">
                            <i class="fa-solid fa-school-flag"></i>
                            <span>LMS</span>
                        </a>
                    </li>

                    @feature('tka_tryout')
                    <li class="list-menu-sidebar-mobile-student">
                        @feature('tka_tryout.exam')
                        <a href="{{ route('lms.student.tka-tryout-period.view', [
                            'role'       => Auth::user()->role,
                            'schoolName' => Auth::user()->StudentProfile->SchoolPartner->nama_sekolah,
                            'schoolId'   => Auth::user()->StudentProfile->SchoolPartner->id
                        ]) }}"
                        class="flex items-center gap-3 px-4 py-3 text-md hover:bg-gray-200 transition">
                            <i class="fa-solid fa-stopwatch"></i>
                            <span>Tryout TKA</span>
                        </a>
                        @endfeature
                    </li>
                    @endfeature

                    <!-- LIBRARY -->
                    @feature('library')
                    @php
                        $isLibraryActive =
                            request()->routeIs('student.library') ||
                            request()->routeIs('teacher.library') ||
                            request()->routeIs('teacher.library.ppt') ||
                            request()->routeIs('teacher.library.lks') ||
                            request()->routeIs('teacher.library.video');
                    @endphp

                    <li class="list-menu-sidebar-mobile-student">
                        <div class="flex flex-col">

                            <!-- MAIN MENU LIBRARY -->
                            @feature('library.books')
                            <a href="{{ route('student.library') }}"
                            class="flex items-center justify-between gap-3 px-4 py-3 text-md hover:bg-gray-200 transition">

                                <div class="flex items-center gap-3">
                                    <i class="fa-solid fa-book"></i>
                                    <span>Library</span>
                                </div>

                                <i class="fa-solid fa-chevron-down text-xs {{ $isLibraryActive ? 'rotate-180' : '' }}"></i>
                            </a>
                            @endfeature

                            <!-- DROPDOWN LIBRARY -->
                            <div class="{{ $isLibraryActive
                                    ? 'ml-7 mt-1 flex flex-col gap-1'
                                    : 'hidden ml-7 mt-1 flex flex-col gap-1' }}">

                                @feature('library.ppt')
                                <a href="{{ route('teacher.library.ppt') }}"
                                class="{{ request()->routeIs('teacher.library.ppt')
                                        ? 'px-3 py-2 text-sm rounded-md bg-[#0071BC] text-white'
                                        : 'px-3 py-2 text-sm rounded-md hover:bg-gray-200' }}">
                                    Power Point
                                </a>
                                @endfeature

                                @feature('library.lks')
                                <a href="{{ route('teacher.library.lks') }}"
                                class="{{ request()->routeIs('teacher.library.lks')
                                        ? 'px-3 py-2 text-sm rounded-md bg-[#0071BC] text-white'
                                        : 'px-3 py-2 text-sm rounded-md hover:bg-gray-200' }}">
                                    LKPD
                                </a>
                                @endfeature

                                @feature('library.videos')
                                <a href="{{ route('teacher.library.video') }}"
                                class="{{ request()->routeIs('teacher.library.video')
                                        ? 'px-3 py-2 text-sm rounded-md bg-[#0071BC] text-white'
                                        : 'px-3 py-2 text-sm rounded-md hover:bg-gray-200' }}">
                                    Video
                                </a>
                                @endfeature
                            </div>
                        </div>
                    </li>
                    @endfeature

                    @feature('tka_tryout')
                    @feature('tka_tryout.simulation')
                    <li class="list-menu-sidebar-mobile-student">
                        <a href="{{ route('student.tka-subject-list.view', [
                            'role' => Auth::user()->role
                        ]) }}"
                        class="flex items-center gap-3 px-4 py-3 text-md transition {{ request()->routeIs('student.tka-subject-list.view') ? 'bg-[#0071BC] text-white' : 'hover:bg-gray-200' }}">
                            <i class="fa-solid fa-file-pen"></i>
                            <span>Simulasi Soal TKA</span>
                        </a>
                    </li>
                    @endfeature
                    @endfeature
                </ul>

            <div class="p-4 border-t border-gray-300">
                <form action="{{ route('logout') }}" method="POST">
                    @csrf

                    <button
                        class="w-full flex items-center justify-center py-3 bg-red-300 rounded-full gap-2 cursor-pointer transition-all duration-300 hover:bg-red-400 focus:ring-2 focus:ring-red-400 active:scale-95 text-slate-900 font-medium">
                        <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                        Keluar
                    </button>
                </form>
            </div>

            </div>
        </div>
    </div>

@elseif(in_array(strtolower(Auth::user()->role), ['administrator', 'admin']))
    <aside class="sidebar-beranda-administrator hidden md:flex flex-col h-screen overflow-hidden">
        <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}" class="block shrink-0">
            <div class="logo_details h-20 flex items-center justify-center px-4 bg-white border-b border-slate-100">
                <img src="{{ asset('assets/images/logo-bc/main-logo-bc.svg') }}" alt="Belajar Cerdas" class="h-9 sm:h-10 w-auto max-w-[190px] object-contain">
            </div>
        </a>
        <ul class="flex-1 min-h-0 overflow-y-auto overflow-x-hidden pb-6 custom-sidebar-scroll px-2 pt-3">
            <li class="text-[11px] font-bold uppercase tracking-wider text-white/60 px-3 pb-2">Menu Utama</li>
            <li class="list-item pb-2 px-1">
                <div class="content-menu flex items-center gap-2.5 px-3 py-2">
                    <i class="fa-solid fa-house text-[15px] w-5 text-center"></i>
                    <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}" class="link-href text-[14px]">
                        Beranda
                    </a>
                </div>
            </li>

            @feature('proctor')
            @include('components.proctor-menu')
            @endfeature

                <li class="list-item pb-4">
                    <div class="dropdown-menu">
                        <div class="content-menu text-sm flex items-center gap-2.5 px-3.75">
                            <div class="">
                                <i class="fa-solid fa-layer-group"></i>
                            </div>
                            <a href="{{ route('kurikulum.view') }}" class="link-href flex flex-col text-[14px]">Management Curriculum</a>
                        </div>
                    </div>
                </li>

                <li class="list-item pb-4">
                    <div class="dropdown-menu">
                        <div class="content-menu text-sm flex items-center gap-3 px-3.75">
                            <div class="">
                                <i class="fa-solid fa-stopwatch"></i>
                            </div>
                            <a href="{{ route('lms.office.tka-tryout-period-management.view', [
                                'role' => Auth::user()->role
                            ]) }}" class="link-href flex flex-col text-[14px]">Tryout TKA</a>
                        </div>
                    </div>
                </li>

            <!-- Menu Analytics -->
            <li class="list-item pb-2 px-1">
                <div class="content-menu flex items-center gap-3 px-3 py-2 {{ request()->routeIs('lms.office.analytics.view') ? 'text-[#0071BC] font-bold' : '' }}">
                    <i class="fa-solid fa-chart-line text-[15px] w-5 text-center"></i>
                    <a href="{{ route('lms.office.analytics.view', Auth::user()->role) }}" class="link-href text-[14px]">
                        Site Analytics
                    </a>
                </div>
            </li>

            <!-- Menu Exam Debugger -->
            <li class="list-item pb-2 px-1">
                <div class="content-menu flex items-center gap-3 px-3 py-2 {{ request()->routeIs('lms.office.assessmentDebug.view') ? 'text-[#0071BC] font-bold' : '' }}">
                    <i class="fa-solid fa-wrench text-[15px] w-5 text-center"></i>
                    <a href="{{ route('lms.office.assessmentDebug.view', Auth::user()->role) }}" class="link-href text-[14px]">
                        Exam Debugger
                    </a>
                </div>
            </li>

                <!-- Menu ABUSO (BETA) -->
                <li class="list-item pb-4 px-4">
                    <div class="dropdown-menu w-full flex flex-col items-start">

                        <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer {{ request()->routeIs('lms.office.abuso.view') ? 'text-[#0071BC] font-bold' : '' }}">
                            <i class="fa-solid fa-file-excel text-[14px]"></i>
                            <span class="text-[14px]">ABUSO (BETA)</span>
                            <i class="fas fa-chevron-down absolute right-0 text-[14px]"></i>
                        </div>

                        <div class="content-dropdown px-2 w-full !block">

                            <a href="{{ route('lms.office.abuso.view', ['role' => Auth::user()->role, 'mode' => 'school']) }}"
                                class="link-href block py-2 text-[13px] {{ request()->routeIs('lms.office.abuso.view') && request('mode', 'school') === 'school' ? 'text-[#0071BC] font-bold' : '' }}">
                                Per Sekolah
                            </a>

                            <a href="{{ route('lms.office.abuso.view', ['role' => Auth::user()->role, 'mode' => 'subject']) }}"
                                class="link-href block py-2 text-[13px] {{ request()->routeIs('lms.office.abuso.view') && request('mode') === 'subject' ? 'text-[#0071BC] font-bold' : '' }}">
                                Per Mapel
                            </a>

                            <a href="{{ route('lms.office.abuso.view', ['role' => Auth::user()->role, 'mode' => 'class']) }}"
                                class="link-href block py-2 text-[13px] {{ request()->routeIs('lms.office.abuso.view') && request('mode') === 'class' ? 'text-[#0071BC] font-bold' : '' }}">
                                Per Kelas
                            </a>

                            <a href="{{ route('lms.office.abuso.view', ['role' => Auth::user()->role, 'mode' => 'teacher']) }}"
                                class="link-href block py-2 text-[13px] {{ request()->routeIs('lms.office.abuso.view') && request('mode') === 'teacher' ? 'text-[#0071BC] font-bold' : '' }}">
                                Per Guru
                            </a>
                        </div>
                    </div>
                </li>

                <!-- Menu Library -->
                <li class="list-item pb-4 px-4">
                    <div class="dropdown-menu w-full flex flex-col items-start">

                        <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                            <i class="fa-solid fa-book text-[14px]"></i>
                            <span class="text-[14px]">Library</span>
                            <i class="fas fa-chevron-down absolute right-0 text-[14px]"></i>
                        </div>

                        <div class="content-dropdown px-2 w-full !block">

                            <a href="{{ route('library.administrator') }}"
                                class="link-href block py-2 text-[13px]">
                                Library
                            </a>

                            <a href="{{ route('topik.management') }}"
                                class="link-href flex py-2 text-[13px]">
                                Topik Management
                            </a>
                        </div>
                    </div>
                </li>

                <li class="list-item pb-4 px-4">
                    <div class="dropdown-menu w-full flex flex-col items-start">

                        <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                            <i class="fa-solid fa-building-user text-[14px]"></i>
                            <span class="text-[14px] relative -left-1">Office Management</span>
                            <i class="fas fa-chevron-down absolute right-0 text-[14px]"></i>
                        </div>

                        <div class="content-dropdown pl-6">
                            <a href="{{ route('lms.officeManagement.manage-user.view', [
                                'role' => Auth::user()->role
                            ]) }}"
                                class="link-href flex py-2 text-[14px]">
                                Manage User
                            </a>

                            <a href="{{ route('lms.officeManagement.schoolFeatureAccess.view', ['role' => Auth::user()->role]) }}"
                               class="link-href flex py-2 text-[14px]">
                                Akses Fitur Sekolah
                            </a>
                        </div>
                    </div>
                </li>

                <li class="list-item pb-4 px-4">
                    <div class="dropdown-menu w-full flex flex-col items-start">

                        <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                            <i class="fa-solid fa-book-bookmark text-[14px]"></i>
                            <span class="text-[14px]">Belajar Cerdas LMS</span>
                            <i class="fas fa-chevron-down absolute right-0 text-[14px]" id="rotate-icon"></i>
                        </div>

                        <div class="content-dropdown pl-6 w-full">
                            <div class="flex flex-col">
                                <div
                                    class="toggle-sub-menu-sidebar flex items-center justify-between cursor-pointer py-2 text-[14px]">
                                    <span>Content</span>
                                    <i class="fas fa-chevron-down text-[12px]" id="rotate-icon-2"></i>
                                </div>

                                <div class="list-content-dropdown pl-4">
                                    <a href="{{ route('lms.contentManagement.view.noSchoolPartner', [
                                        'role' => Auth::user()->role
                                    ]) }}" class="link-href block py-2 text-[12px]">
                                        Manage Content
                                    </a>
                                </div>
                            </div>

                            <div class="flex flex-col">
                                <div
                                    class="toggle-sub-menu-sidebar flex items-center justify-between cursor-pointer py-2 text-[14px]">
                                    <span>Question</span>
                                    <i class="fas fa-chevron-down text-[12px]" id="rotate-icon-2"></i>
                                </div>

                                <div class="list-content-dropdown pl-4">
                                    <a href="{{ route('lms.questionBankManagement.view.noSchoolPartner', [
                                        'role' => Auth::user()->role,
                                    ]) }}" class="link-href block py-2 text-[12px]">
                                        Manage Question
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                </li>

                <li class="list-item pb-4 px-4">
                    <div class="dropdown-menu w-full flex flex-col items-start">
                        <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                            <i class="fa-solid fa-school-flag text-[12px]"></i>
                            <span class="text-[14px]">School Partner</span>
                            <i class="fas fa-chevron-down absolute right-0 text-[14px]" id="rotate-icon"></i>
                        </div>

                        <div class="content-dropdown pl-6">
                            <a href="{{ route('lms.schoolSubscription.view', [
                                'role' => Auth::user()->role
                            ]) }}"
                                class="link-href flex py-2 text-[14px]">
                                LMS
                            </a>
                        </div>
                    </div>
                </li>

                <li class="list-item pb-4 px-4">
                    <div class="dropdown-menu w-full flex flex-col items-start">
                        <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                            <i class="fa-solid fa-building-columns text-[12px]"></i>
                            <span class="text-[14px]">Yayasan</span>
                            <i class="fas fa-chevron-down absolute right-0 text-[14px]" id="rotate-icon"></i>
                        </div>

                        <div class="content-dropdown pl-6">
                            <a href="{{ route('lms.schoolFoundation.manage.view', [
                                'role' => Auth::user()->role
                            ]) }}"
                                class="link-href flex py-2 text-[14px]">
                                Manajemen Yayasan
                            </a>
                        </div>
                    </div>
                </li>
            </div>
        </ul>
    </aside>

    <div class="relative left-72.5 w-[calc(100%-290px)] transition-all duration-500 ease-in-out hidden md:block">
        <div class="content">
            <div class="sticky top-0 z-40 w-full h-16 sm:h-18 bg-[#0071BC] shadow-sm flex items-center justify-between px-6 sm:px-8 snap-top">
                <header class="text-lg sm:text-[19px] font-bold text-white flex items-center gap-3.5">
                    @if (isset($linkBackButton))
                        <a href="{{ $linkBackButton }}">
                            @if (isset($backButton))
                                <div class="flex items-center gap-2">
                                    <button class="font-bold text-lg cursor-pointer text-white">{!! $backButton !!}</button>
                                    <span class="font-bold text-lg cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                                </div>
                            @endif
                        </a>
                    @else
                        @if (isset($backButton))
                            <div class="flex items-center gap-2">
                                <button class="font-bold text-lg cursor-pointer text-white">{!! $backButton !!}</button>
                                <span class="font-bold text-lg cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                            </div>
                        @else
                            <span class="font-bold text-lg cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                        @endif
                    @endif
                </header>

                <div class="list-item-button-profile m-2 z-40">
                    <div class="dropdown-menu hidden lg:block">
                        <div class="toggle-menu-button-profile flex items-center gap-3.5 relative cursor-pointer">
                            <div class="flex items-center justify-between gap-2.5 w-52 h-11 rounded-xl px-3 py-1.5 bg-[#005B94] hover:bg-[#004e80] border border-white/15 transition-colors shadow-xs">
                                <div class="flex items-center gap-2">
                                    <i class="fas fa-circle-user text-xl text-white opacity-90"></i>
                                    <div class="flex flex-col justify-center">
                                        <span class="text-[12px] text-white font-semibold leading-tight">{{ Str::limit(Auth::user()->OfficeProfile->nama_lengkap ?? '', 20) }}</span>
                                        <span class="text-[10px] text-blue-100 font-medium leading-tight mt-0.5">{{ Str::limit(Auth::user()->role ?? '', 20) }}</span>
                                    </div>
                                </div>
                                <i id="rotate-icon" class="fas fa-chevron-down text-white opacity-85 text-xs transition-all duration-400"></i>
                            </div>
                        </div>
                        <div
                            class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-55 rounded-lg mt-2">
                            <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}">
                                <div
                                    class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                    <i class="fa-solid fa-house text-md"></i>
                                    Beranda
                                </div>
                            </a>

                            <a href="{{ route('profile-account-non-school-partner.view', [
                                'role' => Auth::user()->role,
                            ]) }}">
                                <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                    <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                </div>
                            </a>

                            <form action="{{ route('logout') }}" method="POST">
                                @csrf
                                <button
                                    class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                    <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                    Keluar
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="list-item-button-profile relative lg:hidden z-40">
                    <div class="dropdown-menu">
                        <div class="toggle-menu-button-profile cursor-pointer">
                            <i class="fas fa-circle-user text-4xl text-[#0071BC]"></i>
                        </div>
                        <div
                            class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                            <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}">
                                <div
                                    class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                    <i class="fa-solid fa-house"></i>
                                    Beranda
                                </div>
                            </a>

                            <a href="{{ route('profile-account-non-school-partner.view', [
                                'role' => Auth::user()->role,
                            ]) }}">
                                <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                    <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                </div>
                            </a>

                            <form action="{{ route('logout') }}" method="POST">
                                @csrf
                                <button
                                    class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                    <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                    Keluar
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <nav class="navbar-beranda-phone sticky top-0 z-40 w-full h-20 flex justify-between items-center md:hidden bg-white shadow-lg px-6">
        <div class="flex items-center h-full">
            <label for="my-drawer-1">
                <i class="fas fa-bars text-2xl relative top-1 cursor-pointer"></i>
            </label>
            <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}">
                <img src="{{ asset('assets/images/logo-bc/main-logo-bc.svg') }}" alt="" class="w-30 ml-4">
            </a>
        </div>
        <div class="flex items-center gap-8 text-2xl relative top-1 z-40">
            <div class="list-item-button-profile relative md:hidden">
                <div class="dropdown-menu">
                    <div class="toggle-menu-button-profile cursor-pointer">
                        <i class="fas fa-circle-user text-4xl text-[#005B94] font-bold"></i>
                    </div>
                    <div
                        class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                        <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}">
                            <div
                                class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                <i class="fa-solid fa-house"></i>
                                Beranda
                            </div>
                        </a>
                        
                        <a href="{{ route('profile-account-non-school-partner.view', [
                            'role' => Auth::user()->role,
                        ]) }}">
                            <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                            </div>
                        </a>

                        <form action="{{ route('logout') }}" method="POST">
                            @csrf
                            <button
                                class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                Keluar
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </nav>

    <div class="drawer md:hidden z-9999">
        <input id="my-drawer-1" type="checkbox" class="drawer-toggle"/>
        <div class="drawer-side">
            <label for="my-drawer-1" aria-label="close sidebar" class="drawer-overlay"></label>
            <div class="bg-base-200 min-h-full min-w-[60vw] p-0">
                <header class="w-full h-20 px-4 bg-[#005B94] flex items-center justify-between">
                    <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}">
                        <img src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" alt="" class="w-26">
                    </a>

                    <label for="my-drawer-1" aria-label="close sidebar">
                        <i class="fas fa-xmark text-2xl text-white cursor-pointer"></i>
                    </label>
                </header>

                <div class="profile-account flex flex-col items-center px-2 my-6">
                    <i class="fas fa-circle-user text-5xl text-gray-500"></i>
                    <span>{{ Str::limit(Auth::user()->OfficeProfile->nama_lengkap ?? '', 20) }}</span>
                    <span class="text-xs">{{ Auth::user()->role ?? '' }}</span>
                </div>

                <div class="border-b border-gray-300 mb-6"></div>

                <ul class="w-full max-h-screen overflow-y-auto">
                    <li class="list-item m-2 pb-3">
                        <div class="dropdown-menu">
                            <div class="content-menu text-sm flex items-center gap-3">
                                <i class="fas fa-house"></i>
                                <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}" class="link-href flex flex-col text-[13px]">Beranda</a>
                            </div>
                        </div>
                    </li>

                    <li class="list-item m-2 pb-3">
                        <div class="dropdown-menu">
                            <div class="content-menu text-sm flex items-center gap-3">
                                <div class="">
                                    <i class="fa-solid fa-layer-group"></i>
                                </div>
                                <a href="{{ route('kurikulum.view') }}" class="link-href flex flex-col text-[13px]">Management Curriculum</a>
                            </div>
                        </div>
                    </li>

                    <li class="list-item m-2 pb-4">
                        <div class="dropdown-menu">
                            <div class="content-menu text-sm flex items-center gap-3">
                                <div class="">
                                    <i class="fa-solid fa-stopwatch"></i>
                                </div>
                                <a href="{{ route('lms.office.tka-tryout-period-management.view', [
                                    'role' => Auth::user()->role
                                ]) }}" class="link-href flex flex-col text-[13px]">Tryout TKA</a>
                            </div>
                        </div>
                    </li>
                    
                    <li class="list-item m-2 pb-3">
                        <div class="dropdown-menu">
                            <div class="content-menu text-sm flex items-center gap-3 {{ request()->routeIs('lms.office.analytics.view') ? 'text-[#0071BC] font-bold' : '' }}">
                                <i class="fa-solid fa-chart-line"></i>
                                <a href="{{ route('lms.office.analytics.view', Auth::user()->role) }}" class="link-href flex flex-col text-[13px]">Site Analytics</a>
                            </div>
                        </div>
                    </li>

                    <li class="list-item m-2 pb-3">
                        <div class="dropdown-menu">
                            <div class="content-menu text-sm flex items-center gap-3 {{ request()->routeIs('lms.office.assessmentDebug.view') ? 'text-[#0071BC] font-bold' : '' }}">
                                <i class="fa-solid fa-wrench"></i>
                                <a href="{{ route('lms.office.assessmentDebug.view', Auth::user()->role) }}" class="link-href flex flex-col text-[13px]">Exam Debugger</a>
                            </div>
                        </div>
                    </li>

                    <li class="list-item m-2 pb-3 px-0.5">
                        <div class="dropdown-menu w-full flex flex-col items-start">

                            <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer {{ request()->routeIs('lms.office.abuso.view') ? 'text-[#0071BC] font-bold' : '' }}">
                                <i class="fa-solid fa-file-excel text-[14px]"></i>
                                <span class="text-[14px]">ABUSO (BETA)</span>
                                <i class="fas fa-chevron-down absolute right-0 text-[14px]"></i>
                            </div>

                            <div class="content-dropdown px-2 w-full !block">

                                <a href="{{ route('lms.office.abuso.view', ['role' => Auth::user()->role, 'mode' => 'school']) }}"
                                    class="link-href block py-2 text-[13px] {{ request()->routeIs('lms.office.abuso.view') && request('mode', 'school') === 'school' ? 'text-[#0071BC] font-bold' : '' }}">
                                    Per Sekolah
                                </a>

                                <a href="{{ route('lms.office.abuso.view', ['role' => Auth::user()->role, 'mode' => 'subject']) }}"
                                    class="link-href block py-2 text-[13px] {{ request()->routeIs('lms.office.abuso.view') && request('mode') === 'subject' ? 'text-[#0071BC] font-bold' : '' }}">
                                    Per Mapel
                                </a>

                                <a href="{{ route('lms.office.abuso.view', ['role' => Auth::user()->role, 'mode' => 'class']) }}"
                                    class="link-href block py-2 text-[13px] {{ request()->routeIs('lms.office.abuso.view') && request('mode') === 'class' ? 'text-[#0071BC] font-bold' : '' }}">
                                    Per Kelas
                                </a>

                                <a href="{{ route('lms.office.abuso.view', ['role' => Auth::user()->role, 'mode' => 'teacher']) }}"
                                    class="link-href block py-2 text-[13px] {{ request()->routeIs('lms.office.abuso.view') && request('mode') === 'teacher' ? 'text-[#0071BC] font-bold' : '' }}">
                                    Per Guru
                                </a>
                            </div>
                        </div>
                    </li>

                    <li class="list-item m-2 pb-3 px-0.5">
                        <div class="dropdown-menu w-full flex flex-col items-start">

                            <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                                <i class="fa-solid fa-book text-[14px]"></i>
                                <span class="text-[14px]">Library</span>
                                <i class="fas fa-chevron-down absolute right-0 text-[14px]"></i>
                            </div>

                            <div class="content-dropdown px-2 w-full !block">

                                <a href="{{ route('library.administrator') }}"
                                    class="link-href block py-2 text-[13px]">
                                    Library
                                </a>

                                <a href="{{ route('topik.management') }}"
                                    class="link-href flex py-2 text-[13px]">
                                    Topik Management
                                </a>
                            </div>
                        </div>
                    </li>

                    <li class="list-item pb-4 px-2">
                        <div class="dropdown-menu w-full flex flex-col items-start">

                            <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                                <i class="fa-solid fa-building-user text-[14px]"></i>
                                <span class="text-[14px] relative -left-1">Office Management</span>
                                <i class="fas fa-chevron-down absolute right-0 text-[14px]"></i>
                            </div>

                            <div class="content-dropdown pl-2">
                                <a href="{{ route('lms.officeManagement.manage-user.view', [
                                    'role' => Auth::user()->role
                                ]) }}"
                                    class="link-href flex py-2 text-[14px]">
                                    Manage User
                                </a>

                                <a href="{{ route('lms.officeManagement.schoolFeatureAccess.view', ['role' => Auth::user()->role]) }}"
                                   class="link-href flex py-2 text-[14px]">
                                    Akses Fitur Sekolah
                                </a>
                            </div>
                        </div>
                    </li>

                    <li class="list-item m-2 pb-3">
                        <div class="dropdown-menu w-full flex flex-col items-start">

                            <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                                <i class="fa-solid fa-book-bookmark text-[14px]"></i>
                                <span class="text-[14px]">Belajar Cerdas LMS</span>
                                <i class="fas fa-chevron-down absolute right-0 text-[14px]" id="rotate-icon"></i>
                            </div>

                            <div class="content-dropdown px-2 w-full">
                                <div class="flex flex-col">
                                    <div
                                        class="toggle-sub-menu-sidebar flex items-center justify-between cursor-pointer py-2 text-[14px]">
                                        <span>Content</span>
                                        <i class="fas fa-chevron-down text-[12px]" id="rotate-icon-2"></i>
                                    </div>

                                    <div class="list-content-dropdown pl-4">
                                        <a href="{{ route('lms.contentManagement.view.noSchoolPartner', [
                                            'role' => Auth::user()->role
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                            Manage Content
                                        </a>
                                    </div>
                                </div>

                                <div class="flex flex-col">
                                    <div
                                        class="toggle-sub-menu-sidebar flex items-center justify-between cursor-pointer py-2 text-[13px]">
                                        <span>Question</span>
                                        <i class="fas fa-chevron-down text-[12px]" id="rotate-icon-2"></i>
                                    </div>

                                    <div class="list-content-dropdown pl-4">
                                        <a href="{{ route('lms.questionBankManagement.view.noSchoolPartner', [
                                            'role' => Auth::user()->role,
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                            Manage Question
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </li>

                    <li class="list-item m-2 pb-3">
                        <div class="dropdown-menu w-full flex flex-col items-start">
                            <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                                <i class="fa-solid fa-school-flag text-[12px]"></i>
                                <span class="text-[14px]">School Partner</span>
                                <i class="fas fa-chevron-down absolute right-0 text-[14px]" id="rotate-icon"></i>
                            </div>
                            <div class="content-dropdown px-2 w-full">
                                <a href="{{ route('lms.schoolSubscription.view', [
                                    'role' => Auth::user()->role
                                ]) }}" class="link-href flex py-2 text-[14px]">
                                    LMS
                                </a>
                            </div>
                        </div>
                    </li>

                    <li class="list-item m-2 pb-3">
                        <div class="dropdown-menu w-full flex flex-col items-start">
                            <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                                <i class="fa-solid fa-building-columns text-[12px]"></i>
                                <span class="text-[14px]">Yayasan</span>
                                <i class="fas fa-chevron-down absolute right-0 text-[14px]" id="rotate-icon"></i>
                            </div>
                            <div class="content-dropdown px-2 w-full">
                                <a href="{{ route('lms.schoolFoundation.manage.view', [
                                    'role' => Auth::user()->role
                                ]) }}" class="link-href flex py-2 text-[14px]">
                                    Manajemen Yayasan
                                </a>
                            </div>
                        </div>
                    </li>
                </ul>

                <div class="border-b border-gray-300 mb-6"></div>

                <form action="{{ route('logout') }}" method="POST">
                    @csrf
                    <button
                        class="flex items-center justify-center w-full max-w-62.5 px-4 py-2 mt-6 mx-auto font-bold bg-red-300 rounded-full gap-2 cursor-pointer transition-all duration-300 hover:bg-red-400 focus:ring-2 focus:ring-red-400 active:scale-95">
                            <i class="fas fa-right-from-bracket transform"></i>
                            <span>Keluar</span>
                    </button>
                </form>
            </div>
        </div>
    </div>
@elseif(Auth::user()->role === 'Finance')
    <aside class="sidebar-beranda-administrator hidden md:flex flex-col h-screen overflow-hidden">
        <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}" class="block shrink-0">
            <div class="logo_details h-20 flex items-center justify-center px-4 bg-white border-b border-slate-100">
                <img src="{{ asset('assets/images/logo-bc/main-logo-bc.svg') }}" alt="Belajar Cerdas" class="h-9 sm:h-10 w-auto max-w-[190px] object-contain">
            </div>
        </a>

        <ul class="flex-1 min-h-0 overflow-y-auto overflow-x-hidden pb-6 custom-sidebar-scroll px-2 pt-3">

            <!-- BERANDA -->
            <li class="list-item pb-2">
                <div class="content-menu flex items-center gap-3 px-3 py-2">
                    <i class="fa-solid fa-house text-[15px] w-5 text-center"></i>
                    <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}"
                        class="link-href text-[14px]">
                        Beranda
                    </a>
                </div>
            </li>
            
            <!-- CONTRACT -->
            <li class="list-item pb-4 px-4">
                <div class="dropdown-menu w-full flex flex-col items-start">

                    <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                        <i class="fa-solid fa-file-signature text-[12px]"></i>
                        <span class="text-[14px]">Contract</span>
                        <i class="fas fa-chevron-down absolute right-0 text-[14px]"></i>
                    </div>

                    <div class="content-dropdown pl-6">

                        <a href="{{ route('lms.finance.manage-contract.view', [
                            'role' => Auth::user()->role
                        ]) }}"
                            class="link-href flex py-2 text-[14px]">
                            Manage Contract
                        </a>

                    </div>
                </div>
            </li>
            
            <!-- REVENUE -->
            <li class="list-item pb-4 px-4">
                <div class="dropdown-menu w-full flex flex-col items-start">

                    <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                        <i class="fa-solid fa-money-bill-trend-up text-[12px]"></i>
                        <span class="text-[14px]">Revenue</span>
                        <i class="fas fa-chevron-down absolute right-0 text-[14px]"></i>
                    </div>

                    <div class="content-dropdown pl-6">

                        <a href="{{ route('lms.finance.manage.revenue.view', [
                            'role' => Auth::user()->role
                        ]) }}"
                            class="link-href flex py-2 text-[14px]">
                            Manage Revenue
                        </a>

                    </div>
                </div>
            </li>
        </ul>
    </aside>

    <div class="relative left-72.5 w-[calc(100%-290px)] transition-all duration-500 ease-in-out hidden md:block">
        <div class="content">
            <div class="sticky top-0 z-40 w-full h-16 sm:h-18 bg-[#0071BC] shadow-sm flex items-center justify-between px-6 sm:px-8 snap-top">
                <header class="text-lg sm:text-[19px] font-bold text-white flex items-center gap-3.5">
                    @if (isset($linkBackButton))
                        <a href="{{ $linkBackButton }}">
                            @if (isset($backButton))
                                <div class="flex items-center gap-2">
                                    <button class="font-bold text-lg cursor-pointer text-white">{!! $backButton !!}</button>
                                    <span class="font-bold text-lg cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                                </div>
                            @endif
                        </a>
                    @else
                        @if (isset($backButton))
                            <div class="flex items-center gap-2">
                                <button class="font-bold text-lg cursor-pointer text-white">{!! $backButton !!}</button>
                                <span class="font-bold text-lg cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                            </div>
                        @else
                            <span class="font-bold text-lg cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                        @endif
                    @endif
                </header>

                <div class="list-item-button-profile m-2 z-40">
                    <div class="dropdown-menu hidden lg:block">
                        <div class="toggle-menu-button-profile flex items-center gap-3.5 relative cursor-pointer">
                            <div class="flex items-center justify-between gap-2.5 w-52 h-11 rounded-xl px-3 py-1.5 bg-[#005B94] hover:bg-[#004e80] border border-white/15 transition-colors shadow-xs">
                                <div class="flex items-center gap-2">
                                    <i class="fas fa-circle-user text-xl text-white opacity-90"></i>
                                    <div class="flex flex-col justify-center">
                                        <span class="text-[12px] text-white font-semibold leading-tight">{{ Str::limit(Auth::user()->OfficeProfile->nama_lengkap ?? '', 20) }}</span>
                                        <span class="text-[10px] text-blue-100 font-medium leading-tight mt-0.5">{{ Str::limit(Auth::user()->role ?? '', 20) }}</span>
                                    </div>
                                </div>
                                <i id="rotate-icon" class="fas fa-chevron-down text-white opacity-85 text-xs transition-all duration-400"></i>
                            </div>
                        </div>
                        <div
                            class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-55 rounded-lg mt-2">
                            <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}">
                                <div
                                    class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                    <i class="fa-solid fa-house text-md"></i>
                                    Beranda
                                </div>
                            </a>

                            <a href="{{ route('profile-account-non-school-partner.view', [
                                'role' => Auth::user()->role,
                            ]) }}">
                                <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                    <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                </div>
                            </a>

                            <form action="{{ route('logout') }}" method="POST">
                                @csrf
                                <button
                                    class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                    <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                    Keluar
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="list-item-button-profile relative lg:hidden z-40">
                    <div class="dropdown-menu">
                        <div class="toggle-menu-button-profile cursor-pointer">
                            <i class="fas fa-circle-user text-4xl text-[#0071BC]"></i>
                        </div>
                        <div
                            class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                            <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}">
                                <div
                                    class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                    <i class="fa-solid fa-house"></i>
                                    Beranda
                                </div>
                            </a>

                            <a href="{{ route('profile-account-non-school-partner.view', [
                                'role' => Auth::user()->role,
                            ]) }}">
                                <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                    <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                </div>
                            </a>

                            <form action="{{ route('logout') }}" method="POST">
                                @csrf
                                <button
                                    class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                    <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                    Keluar
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <nav class="navbar-beranda-phone sticky top-0 z-40 w-full h-20 flex justify-between items-center md:hidden bg-white shadow-lg px-6">
        <div class="flex items-center h-full">
            <label for="my-drawer-1">
                <i class="fas fa-bars text-2xl relative top-1 cursor-pointer"></i>
            </label>
            <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}">
                <img src="{{ asset('assets/images/logo-bc/main-logo-bc.svg') }}" alt="" class="w-30 ml-4">
            </a>
        </div>
        <div class="flex items-center gap-8 text-2xl relative top-1 z-40">
            <div class="list-item-button-profile relative md:hidden">
                <div class="dropdown-menu">
                    <div class="toggle-menu-button-profile cursor-pointer">
                        <i class="fas fa-circle-user text-4xl text-[#005B94] font-bold"></i>
                    </div>
                    <div
                        class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                        <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}">
                            <div
                                class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                <i class="fa-solid fa-house"></i>
                                Beranda
                            </div>
                        </a>

                        <a href="{{ route('profile-account-non-school-partner.view', [
                            'role' => Auth::user()->role,
                        ]) }}">
                            <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                            </div>
                        </a>

                        <form action="{{ route('logout') }}" method="POST">
                            @csrf
                            <button
                                class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                Keluar
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </nav>

    <div class="drawer md:hidden z-9999">
        <input id="my-drawer-1" type="checkbox" class="drawer-toggle"/>
        <div class="drawer-side">
            <label for="my-drawer-1" aria-label="close sidebar" class="drawer-overlay"></label>
            <div class="bg-base-200 min-h-full min-w-[60vw] p-0">
                <header class="w-full h-20 px-4 bg-[#005B94] flex items-center justify-between">
                    <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}">
                        <img src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" alt="" class="w-26">
                    </a>

                    <label for="my-drawer-1" aria-label="close sidebar">
                        <i class="fas fa-xmark text-2xl text-white cursor-pointer"></i>
                    </label>
                </header>

                <div class="profile-account flex flex-col items-center px-2 my-6">
                    <i class="fas fa-circle-user text-5xl text-gray-500"></i>
                    <span>{{ Str::limit(Auth::user()->OfficeProfile->nama_lengkap ?? '', 20) }}</span>
                    <span class="text-xs">{{ Auth::user()->role ?? '' }}</span>
                </div>

                <div class="border-b border-gray-300 mb-6"></div>

                <ul class="w-full max-h-screen overflow-y-auto">
                    <li class="list-item m-2 pb-3">
                        <div class="dropdown-menu">
                            <div class="content-menu text-sm flex items-center gap-3">
                                <i class="fas fa-house"></i>
                                <a href="{{ route('lms.office.dashboard.view', Auth::user()->role) }}" class="link-href flex flex-col text-[13px]">Beranda</a>
                            </div>
                        </div>
                    </li>

                    <!-- CONTRACT -->
                    <li class="list-item pb-4 px-4">
                        <div class="dropdown-menu w-full flex flex-col items-start">

                            <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                                <i class="fa-solid fa-file-signature text-[12px]"></i>
                                <span class="text-[14px]">Contract</span>
                                <i class="fas fa-chevron-down absolute right-0 text-[14px]"></i>
                            </div>

                            <div class="content-dropdown pl-6">

                                <a href="{{ route('lms.finance.manage-contract.view', [
                                    'role' => Auth::user()->role
                                ]) }}"
                                    class="link-href flex py-2 text-[14px]">
                                    Manage Contract
                                </a>

                            </div>
                        </div>
                    </li>

                    <!-- REVENUE -->
                    <li class="list-item pb-4 px-4">
                        <div class="dropdown-menu w-full flex flex-col items-start">

                            <div class="toggle-menu-sidebar w-full flex items-center gap-3.5 relative cursor-pointer">
                                <i class="fa-solid fa-money-bill-trend-up text-[12px]"></i>
                                <span class="text-[14px]">Revenue</span>
                                <i class="fas fa-chevron-down absolute right-0 text-[14px]"></i>
                            </div>

                            <div class="content-dropdown pl-6">

                                <a href="{{ route('lms.finance.manage.revenue.view', [
                                    'role' => Auth::user()->role
                                ]) }}"
                                    class="link-href flex py-2 text-[14px]">
                                    Manage Revenue
                                </a>

                            </div>
                        </div>
                    </li>
                </ul>

                <div class="border-b border-gray-300 mb-6"></div>

                <form action="{{ route('logout') }}" method="POST">
                    @csrf
                    <button
                        class="flex items-center justify-center w-full max-w-62.5 px-4 py-2 mt-6 mx-auto font-bold bg-red-300 rounded-full gap-2 cursor-pointer transition-all duration-300 hover:bg-red-400 focus:ring-2 focus:ring-red-400 active:scale-95">
                            <i class="fas fa-right-from-bracket transform"></i>
                            <span>Keluar</span>
                    </button>
                </form>
            </div>
        </div>
    </div>
@elseif (Auth::user()->role === 'Guru')
    <aside class="sidebar-beranda-student sidebar-beranda-guru hidden md:flex flex-col w-72">

        <div class="h-20 bg-white flex flex-col items-center justify-center border-b border-slate-100 text-gray-500 shrink-0">

            <!-- LOGO WRAPPER -->
            <div id="logo-wrapper" class="flex items-center justify-center overflow-hidden">

                @if(!empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                    <img id="school-logo-preview" src="{{ asset(Auth::user()->SchoolStaffProfile->SchoolPartner->logo) }}" class="h-16 object-contain">
                @else
                    <i class="fa-solid fa-school text-2xl mb-1"></i>
                @endif
            </div>

            <!-- TEXT -->
            @if(empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                <span class="text-center text-xs">
                    Logo sekolah tidak tersedia.
                </span>
            @endif
        </div>

        <div class="flex-1 min-h-0 text-white flex flex-col">

            <ul class="flex-1 min-h-0 overflow-y-auto overflow-x-hidden pb-6 custom-sidebar-scroll px-2 pt-3">

                <li class="list-item">
                    <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                        <i class="fa-solid fa-house text-[15px] w-5 text-center"></i>
                        <a href="{{ route('lms.teacher.view', [
                                'role' => Auth::user()->role, 
                                'schoolName' => $schoolName, 
                                'schoolId' => $schoolId
                            ]) }}" class="link-href text-[14px]">
                            Beranda</a>
                </li>

                            @feature('proctor')
                            @include('components.proctor-menu')
                            @endfeature

                {{-- ====================================================== --}}
                {{-- REGISTRASI GURU --}}
                {{-- ====================================================== --}}
                @feature('academic_documents')
                <li class="list-item">

                    <div class="dropdown-menu w-full flex flex-col items-start">

                        {{-- TOGGLE REGISTRASI GURU --}}
                        <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">

                            {{-- ICON --}}
                            <i class="fa-solid fa-user-plus text-[15px] w-5 text-center"></i>

                            {{-- NAMA MENU --}}
                            <span class="text-[14px]">
                                Administrasi Guru
                            </span>

                            {{-- CHEVRON --}}
                            <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>

                        </div>


                        {{-- ================================================== --}}
                        {{-- DROPDOWN CONTENT --}}
                        {{-- ================================================== --}}
                        <div class="content-dropdown pl-6 pr-3.5 w-full">


                            {{-- ================================================== --}}
                            {{-- 1. ANALISIS CP HINGGA ATP --}}
                            {{-- ================================================== --}}
                            <div class="flex flex-col py-2 mt-1">

                                @feature('academic_documents.analisis')
                                <a href="{{ route('lms.schoolAdmin.registrasiGuru.analisis', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}"
                                class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                                    Analisis CP hingga ATP

                                </a>
                                @endfeature

                            </div>


                            {{-- ================================================== --}}
                            {{-- 2. PROTA DAN PROSEM --}}
                            {{-- ================================================== --}}
                            <div class="flex flex-col py-2 mt-1">

                                @feature('academic_documents.prota_prosem')
                                <a href="{{ route('lms.schoolAdmin.registrasiGuru.prota-prosem', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}"
                                class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                                    PROTA & PROSEM

                                </a>
                                @endfeature

                            </div>


                            {{-- ================================================== --}}
                            {{-- 3. ANALISIS RPPM DAN RPPM --}}
                            {{-- ================================================== --}}
                            <div class="flex flex-col py-2 mt-1">

                                @feature('academic_documents.rppm')
                                <a href="{{ route('lms.schoolAdmin.registrasiGuru.rppm', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}"
                                class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                                    RPP & RPPM

                                </a>
                                @endfeature

                            </div>


                            {{-- ================================================== --}}
                            {{-- 4. REFLEKSI GURU --}}
                            {{-- ================================================== --}}
                            <div class="flex flex-col py-2 mt-1">

                                @feature('academic_documents.refleksi')
                                <a href="{{ route('lms.schoolAdmin.registrasiGuru.refleksiGuru', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}"
                                class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                                    Refleksi Guru

                                </a>
                                @endfeature

                            </div>


                        </div>

                    </div>

                </li>
                @endfeature

                <li class="list-item">
                    <div class="dropdown-menu w-full flex flex-col items-start">

                        <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                            <i class="fa-solid fa-person-chalkboard text-[15px] w-5 text-center"></i>
                            <span class="text-[14px]">Aktivitas Guru</span>
                            <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                        </div>

                        <div class="content-dropdown pl-6 pr-3.5 w-full">
                            @feature('assessment')
                            <div class="flex flex-col">
                                <div
                                    class="toggle-sub-menu-sidebar flex items-center justify-between cursor-pointer py-2 text-[14px]">
                                    <span>Assessment</span>
                                    <i class="fas fa-chevron-down text-[12px]" id="rotate-icon-2"></i>
                                </div>

                                <div class="list-content-dropdown pl-4">
                                    @feature('assessment.management')
                                    <a href="{{ route('lms.teacherAssessmentManagement.view', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                        Assessment Mangement
                                    </a>
                                    @endfeature
                                    @feature('assessment.grading')
                                    <a href="{{ route('lms.assessmentGradingManagement.view', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                        Assessment Belum Dinilai
                                    </a>
                                    @endfeature
                                </div>
                            </div>
                            @endfeature

                            @feature('content')
                            <div class="flex flex-col">
                                <div
                                    class="toggle-sub-menu-sidebar flex items-center justify-between cursor-pointer py-2 text-[14px]">
                                    <span>Content</span>
                                    <i class="fas fa-chevron-down text-[12px]" id="rotate-icon-2"></i>
                                </div>

                                <div class="list-content-dropdown pl-4">
                                    <a href="{{ route('lms.teacherContentManagement.view', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                        Content Management
                                    </a>
                                    <a href="{{ route('lms.teacherContentForRelease.view', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                        Content For Release
                                    </a>
                                </div>
                            </div>
                            @endfeature

                            @feature('assessment')
                            <div class="flex flex-col">
                                <div
                                    class="toggle-sub-menu-sidebar flex items-center justify-between cursor-pointer py-2 text-[14px]">
                                    <span>Question</span>
                                    <i class="fas fa-chevron-down text-[12px]" id="rotate-icon-2"></i>
                                </div>

                                <div class="list-content-dropdown pl-4">
                                    @feature('assessment.question_bank')
                                    <a href="{{ route('lms.teacherQuestionBankManagement.view', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                        Question Bank Management
                                    </a>
                                    @endfeature
                                    @feature('assessment.question_bank')
                                    <a href="{{ route('lms.teacherQuestionBankForRelease.view', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                        Question Bank For Release
                                    </a>
                                    @endfeature
                                </div>
                            </div>
                            @endfeature
                        </div>
                    </div>
                </li>

                @feature('proctor')
                @include('components.proctor-menu')
                @endfeature

                <!-- MEJA GURU -->
                <li class="list-item">
                    <div class="dropdown-menu w-full flex flex-col items-start">

                        <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                            <i class="fa-solid fa-folder-open text-[15px] w-5 text-center"></i>
                            <span class="text-[14px]">Meja Guru</span>
                            <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                        </div>

                        <div class="content-dropdown pl-6 pr-3.5 w-full">
                            <div class="flex flex-col">
                                @feature('attendance')
                                @feature('attendance.subject')
                                <a href="{{ route('lms.teacherClassListSubjectAttendance.view', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}" class="link-href block py-2 text-[12px]">
                                    Presensi Mata Pelajaran
                                </a>
                                @endfeature
                                @endfeature

                                <a href="{{ route('lms.teacherDailyAgenda.view', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}" class="link-href block py-2 text-[12px]">
                                    Agenda Harian
                                </a>

                                @feature('gradebook')
                                @feature('gradebook.class_list')
                                <a href="{{ route('lms.teacherClassList.view', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}" class="link-href block py-2 text-[12px]">
                                    Buku Nilai
                                </a>
                                @endfeature

                                @feature('gradebook.ledger')
                                <a href="{{ route('lms.teacherClassListGradeLedger.view', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}" class="link-href block py-2 text-[12px]">
                                    Leger Nilai
                                </a>
                                @endfeature

                                @feature('gradebook.transcript')
                                <a href="{{ route('lms.teacherClassListAcademicTranscript.view', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}" class="link-href block py-2 text-[12px]">
                                    Transkrip Nilai
                                </a>
                                @endfeature
                                @endfeature
                            </div>
                        </div>

                    </div>
                </li>

                <!-- INFORMASI -->
                <li class="list-item mt-1">
                    <div class="dropdown-menu w-full flex flex-col items-start">

                        <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                            <i class="fa-solid fa-circle-info text-[15px] w-5 text-center"></i>
                            <span class="text-[14px]">Informasi</span>
                            <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                        </div>

                        <div class="content-dropdown pl-6 pr-3.5 w-full">
                            <div class="flex flex-col py-2 mt-1">
                                @feature('polling')
                                @feature('polling.teacher')
                                <a href="{{ route('lms.teacherPolling.view', ['role' => Auth::user()->role, 'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah, 'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                    Polling
                                </a>
                                @endfeature
                                @endfeature
                            </div>
                        </div>

                    </div>
                </li>
            </ul>

            <div class="mt-auto shrink-0">
                <hr class="border-white border opacity-60 mb-4 mx-6">

                <div class="pb-5 -ml-2">
                    <span class="text-xs mb-3 flex justify-center font-bold">
                        Partnership By:
                    </span>

                    <div class="flex justify-center w-full">
                        <img
                            src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" alt="Belajar Cerdas" class="h-10 object-contain"
                        >
                    </div>
                </div>
            </div>
        </div>
    </aside>

    <div class="relative left-72.5 w-[calc(100%-290px)] transition-all duration-500 ease-in-out hidden md:block">
        <div class="content">
            <div class="sticky top-0 z-40 w-full h-16 sm:h-18 bg-[#0071BC] shadow-sm flex items-center justify-between px-6 sm:px-8 snap-top">
                <header class="text-[20px] font-bold flex items-center gap-3.5">
                    @if (isset($linkBackButton))
                        <a href="{{ $linkBackButton }}">
                            @if (isset($backButton))
                                <div class="flex items-center gap-2">
                                    <button class="font-bold text-xl cursor-pointer text-white">{!! $backButton !!}</button>
                                    <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                                </div>
                            @endif
                        </a>
                    @else
                        @if (isset($backButton))
                            <div class="flex items-center gap-2">
                                <button class="font-bold text-xl cursor-pointer">{!! $backButton !!}</button>
                                <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                            </div>
                        @else
                            <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                        @endif
                    @endif
                </header>

                <div class="list-item-button-profile m-2 z-40">
                    <div class="dropdown-menu hidden lg:block">
                        <div class="flex items-center gap-3.5 relative">
                            <div class="flex flex-col">
                                <span class="text-[12px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->SchoolStaffProfile->nama_lengkap ?? '', 20) }}
                                </span>
                                <span class="text-[11px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->role ?? '', 20) }}
                                </span>
                            </div>
                            <i class="fas fa-circle-user text-4xl text-white opacity-85 toggle-menu-button-profile cursor-pointer"></i>

                            <div
                                class="content-dropdown-button-profile absolute right-0 top-full mt-2 bg-white border border-gray-200 shadow-lg w-55 rounded-lg">
                                <a href="{{ route('lms.teacher.view', [
                                    'role' => Auth::user()->role, 
                                    'schoolName' => $schoolName, 
                                    'schoolId' => $schoolId
                                ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                        <i class="fa-solid fa-house"></i>
                                        Beranda
                                    </div>
                                </a>

                                <a href="{{ route('profile-account-school-partner.view', [
                                    'role'       => Auth::user()->role,
                                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                    'schoolId'   => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                        <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                    </div>
                                </a>

                                <form action="{{ route('logout') }}" method="POST">
                                    @csrf
                                    <button
                                        class="w-full flex items-center pl-3.5 py-3 gap-2 text-[13px] hover:bg-gray-100 cursor-pointer">
                                        <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                                        Keluar
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="list-item-button-profile relative lg:hidden z-40">
                    <div class="dropdown-menu">
                        <div class="toggle-menu-button-profile cursor-pointer">
                            <i class="fas fa-circle-user text-4xl text-white"></i>
                        </div>
                        <div
                            class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                            <a href="{{ route('lms.teacher.view', [
                                'role' => Auth::user()->role, 
                                'schoolName' => $schoolName, 
                                'schoolId' => $schoolId
                            ]) }}">
                                <div
                                    class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                    <i class="fa-solid fa-house"></i>
                                    Beranda
                                </div>
                            </a>
                            
                            <a href="{{ route('profile-account-school-partner.view', [
                                'role'       => Auth::user()->role,
                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                'schoolId'   => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                            ]) }}">
                                <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                    <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                </div>
                            </a>

                            <form action="{{ route('logout') }}" method="POST">
                                @csrf
                                <button
                                    class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                    <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                    Keluar
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>            
        </div>
    </div>

    <nav class="navbar-beranda-phone sticky top-0 z-40 w-full h-20 flex justify-between items-center md:hidden bg-white shadow-lg px-6">
        <div class="flex items-center h-full">
            <label for="my-drawer-1">
                <i class="fas fa-bars text-2xl relative top-1 cursor-pointer"></i>
            </label>
            <a href="{{ route('lms.teacher.view', [
                'role' => Auth::user()->role, 
                'schoolName' => $schoolName, 
                'schoolId' => $schoolId
            ]) }}">
                <img src="{{ asset('assets/images/logo-bc/main-logo-bc.svg') }}" alt="" class="w-30 ml-4">
            </a>
        </div>
        <div class="flex items-center gap-8 text-2xl relative top-1 z-40">
            <div class="list-item-button-profile relative md:hidden">
                <div class="dropdown-menu">
                    <div class="toggle-menu-button-profile cursor-pointer">
                        <i class="fas fa-circle-user text-4xl text-[#0071BC] font-bold"></i>
                    </div>
                    <div
                        class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                        <a href="{{ route('lms.teacher.view', [
                                'role' => Auth::user()->role, 
                                'schoolName' => $schoolName, 
                                'schoolId' => $schoolId
                            ]) }}">
                            <div
                                class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                <i class="fa-solid fa-house"></i>
                                Beranda
                            </div>
                        </a>
                        
                        <a href="{{ route('profile-account-school-partner.view', [
                            'role'       => Auth::user()->role,
                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                            'schoolId'   => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                        ]) }}">
                            <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                            </div>
                        </a>

                        <form action="{{ route('logout') }}" method="POST">
                            @csrf
                            <button
                                class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                Keluar
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </nav>

    <div class="drawer md:hidden z-9999">
        <input id="my-drawer-1" type="checkbox" class="drawer-toggle"/>

        <div class="drawer-side">
            <label for="my-drawer-1" class="drawer-overlay"></label>

            <div class="bg-gray-50 h-full min-w-[65vw] flex flex-col">

                <header class="h-20 px-4 bg-[#0071BC] flex items-center justify-between shadow-sm">
                    <img src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" class="h-9 object-contain" alt="Belajar Cerdas">

                    <label for="my-drawer-1">
                        <i class="fas fa-xmark text-2xl text-white cursor-pointer"></i>
                    </label>
                </header>

                <div class="relative flex flex-col items-center">

                    <div class="mx-4 mt-4 p-4 flex flex-col items-center">
                        <!-- LOGO -->
                        @if(!empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                            <img src="{{ asset(Auth::user()->SchoolStaffProfile->SchoolPartner->logo) }}"
                                class="w-32 h-20 rounded-full object-contain bg-white" alt="Logo Sekolah">
                        @else
                            <div class="w-20 h-20 rounded-full bg-gray-100 flex items-center justify-center border border-gray-200 mb-2">
                                <i class="fa-solid fa-school text-3xl text-gray-400"></i>
                            </div>

                            <span class="text-center text-sm">
                                Logo sekolah tidak tersedia.
                            </span>
                        @endif
                    </div>

                </div>

                <div class="border border-gray-200"></div>

                <div class="flex items-center gap-3 px-4 py-4 mt-2">
                    <i class="fas fa-circle-user text-3xl text-gray-400"></i>
                    <div>
                        <p class="text-sm font-semibold leading-tight">
                            {{ Str::limit(Auth::user()->SchoolStaffProfile->nama_lengkap ?? '', 20) }}
                        </p>
                        <p class="text-xs text-gray-500">
                            {{ Auth::user()->role }}
                        </p>
                    </div>
                </div>

                <div class="border border-gray-200"></div>

                <ul class="max-h-112.5 overflow-y-auto pb-6 pt-6 space-y-3">
                    
                    <li class="list-item">
                        <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                            <i class="fa-solid fa-house text-[15px] w-5 text-center"></i>
                            <a href="{{ route('lms.teacher.view', [
                                    'role' => Auth::user()->role, 
                                    'schoolName' => $schoolName, 
                                    'schoolId' => $schoolId
                                ]) }}" class="link-href text-[14px]">
                                Beranda</a>
                    </li>

                                @feature('proctor')
                                @include('components.proctor-menu')
                                @endfeature

                    @feature('academic_documents')
                    <li class="list-item">
                        <div class="dropdown-menu w-full flex flex-col items-start">
                            <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                                <i class="fa-solid fa-user-plus text-[15px] w-5 text-center"></i>

                                <span class="text-[14px]">
                                    Informasi Guru
                                </span>

                                <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                            </div>

                            <div class="content-dropdown pl-6 pr-3.5 w-full">
                                <div class="flex flex-col py-2 mt-1">
                                    @feature('academic_documents.analisis')
                                    <a href="{{ route('lms.schoolAdmin.registrasiGuru.analisis', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                                        Analisis CP hingga ATP
                                    </a>
                                    @endfeature
                                </div>

                                <div class="flex flex-col py-2 mt-1">
                                    @feature('academic_documents.prota_prosem')
                                    <a href="{{ route('lms.schoolAdmin.registrasiGuru.prota-prosem', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                                        PROTA & PROSEM
                                    </a>
                                    @endfeature
                                </div>

                                <div class="flex flex-col py-2 mt-1">
                                    @feature('academic_documents.rppm')
                                    <a href="{{ route('lms.schoolAdmin.registrasiGuru.rppm', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                                        RPP & RPPM
                                    </a>
                                    @endfeature
                                </div>

                                <div class="flex flex-col py-2 mt-1">
                                    @feature('academic_documents.refleksi')
                                    <a href="{{ route('lms.schoolAdmin.registrasiGuru.refleksiGuru', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                                        Refleksi Guru
                                    </a>
                                    @endfeature
                                </div>
                            </div>
                        </div>
                    </li>
                    @endfeature

                    <li class="list-item">
                        <div class="dropdown-menu w-full flex flex-col items-start">

                            <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                                <i class="fa-solid fa-person-chalkboard text-[15px] w-5 text-center"></i>
                                <span class="text-[14px]">Aktivitas Guru</span>
                                <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                            </div>

                            <div class="content-dropdown pl-6 pr-3.5 w-full">
                                @feature('assessment')
                                <div class="flex flex-col">
                                    <div
                                        class="toggle-sub-menu-sidebar flex items-center justify-between cursor-pointer py-2 text-[14px]">
                                        <span>Assessment</span>
                                        <i class="fas fa-chevron-down text-[12px]" id="rotate-icon-2"></i>
                                    </div>

                                    <div class="list-content-dropdown pl-4">
                                        @feature('assessment.management')
                                        <a href="{{ route('lms.teacherAssessmentManagement.view', [
                                                'role' => Auth::user()->role,
                                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                                'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                            ]) }}" class="link-href block py-2 text-[12px]">
                                            Assessment Mangement
                                        </a>
                                        @endfeature
                                        @feature('assessment.grading')
                                        <a href="{{ route('lms.assessmentGradingManagement.view', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                        Assessment Belum Dinilai
                                    </a>
                                        @endfeature
                                </div>
                                </div>
                                @endfeature
                                
                                @feature('content')
                                <div class="flex flex-col">
                                    <div
                                        class="toggle-sub-menu-sidebar flex items-center justify-between cursor-pointer py-2 text-[14px]">
                                        <span>Content</span>
                                        <i class="fas fa-chevron-down text-[12px]" id="rotate-icon-2"></i>
                                    </div>

                                    <div class="list-content-dropdown pl-4">
                                        <a href="{{ route('lms.teacherContentManagement.view', [
                                                'role' => Auth::user()->role,
                                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah ?? 'sekolah',
                                                'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id ?? 1
                                            ]) }}" class="link-href block py-2 text-[12px]">
                                            Content Mangement
                                        </a>
                                        <a href="{{ route('lms.teacherContentForRelease.view', [
                                                'role' => Auth::user()->role,
                                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah ?? 'sekolah',
                                                'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id ?? 1
                                            ]) }}" class="link-href block py-2 text-[12px]">
                                            Content For Release
                                        </a>
                                    </div>
                                </div>
                                @endfeature

                                @feature('assessment')
                                <div class="flex flex-col">
                                    <div
                                        class="toggle-sub-menu-sidebar flex items-center justify-between cursor-pointer py-2 text-[14px]">
                                        <span>Question</span>
                                        <i class="fas fa-chevron-down text-[12px]" id="rotate-icon-2"></i>
                                    </div>

                                    <div class="list-content-dropdown pl-4">
                                        @feature('assessment.question_bank')
                                        <a href="{{ route('lms.teacherQuestionBankManagement.view', [
                                                'role' => Auth::user()->role,
                                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah ?? 'sekolah',
                                                'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id ?? 1
                                            ]) }}" class="link-href block py-2 text-[12px]">
                                            Question Bank Management
                                        </a>
                                        @endfeature
                                        @feature('assessment.question_bank')
                                        <a href="{{ route('lms.teacherQuestionBankForRelease.view', [
                                                'role' => Auth::user()->role,
                                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah ?? 'sekolah',
                                                'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id ?? 1
                                            ]) }}" class="link-href block py-2 text-[12px]">
                                            Question Bank For Release
                                        </a>
                                        @endfeature
                                    </div>
                                </div>
                                @endfeature
                            </div>
                        </div>
                    </li>

                    @feature('proctor')
                    @include('components.proctor-menu')
                    @endfeature

                    <!-- MEJA GURU -->
                    <li class="list-item">
                        <div class="dropdown-menu w-full flex flex-col items-start">

                            <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                                <i class="fa-solid fa-folder-open text-[15px] w-5 text-center"></i>
                                <span class="text-[14px]">Meja Guru</span>
                                <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                            </div>

                            <div class="content-dropdown pl-6 pr-3.5 w-full">
                                <div class="flex flex-col">
                                    @feature('attendance')
                                    @feature('attendance.subject')
                                    <a href="{{ route('lms.teacherClassListSubjectAttendance.view', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                        Presensi Mata Pelajaran
                                    </a>
                                    @endfeature
                                    @endfeature

                                    <a href="{{ route('lms.teacherDailyAgenda.view', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                        Agenda Harian
                                    </a>

                                    @feature('gradebook')
                                    @feature('gradebook.class_list')
                                    <a href="{{ route('lms.teacherClassList.view', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                        Buku Nilai
                                    </a>
                                    @endfeature

                                    @feature('gradebook.ledger')
                                    <a href="{{ route('lms.teacherClassListGradeLedger.view', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                        Leger Nilai
                                    </a>
                                    @endfeature
                                    @feature('gradebook.transcript')
                                    <a href="{{ route('lms.teacherClassListAcademicTranscript.view', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[12px]">
                                        Transkrip Nilai
                                    </a>
                                    @endfeature
                                    @endfeature
                                </div>
                            </div>

                        </div>
                    </li>

                    <!-- INFORMASI -->
                    <li class="list-item mt-1">
                        <div class="dropdown-menu w-full flex flex-col items-start">

                            <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                                <i class="fa-solid fa-circle-info text-[15px] w-5 text-center"></i>
                                <span class="text-[14px]">Informasi</span>
                                <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                            </div>

                            <div class="content-dropdown pl-6 pr-3.5 w-full">
                                <div class="flex flex-col py-2 mt-1">
                                    @feature('polling')
                                    @feature('polling.teacher')
                                    <a href="{{ route('lms.teacherPolling.view', ['role' => Auth::user()->role, 'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah ?? 'sekolah', 'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id ?? 1]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Polling
                                    </a>
                                    @endfeature
                                    @endfeature
                                </div>
                            </div>
                            
                        </div>
                    </li>
                </ul>

                <div class="p-4 border-t border-gray-300">
                    <form action="{{ route('logout') }}" method="POST">
                        @csrf
                        <button
                            class="w-full flex items-center justify-center py-3 bg-red-300 rounded-full gap-2 cursor-pointer transition-all duration-300 hover:bg-red-400 focus:ring-2 focus:ring-red-400 active:scale-95">
                            <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                            Keluar
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
@elseif(Auth::user()->role === 'Admin Sekolah')
    <aside class="sidebar-beranda-school-admin hidden md:flex flex-col">

        <!-- HEADER PUTIH (MAIN LOGO) -->
        <div class="h-40 bg-white flex flex-col items-center justify-center border-b text-gray-500 relative group">

            <!-- LOGO WRAPPER -->
            <div id="logo-wrapper" class="flex items-center justify-center overflow-hidden">

                @if(!empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                    <img id="school-logo-preview" src="{{ asset(Auth::user()->SchoolStaffProfile->SchoolPartner->logo) }}" class="h-26 object-cover">
                @else
                    <i class="fa-solid fa-school text-4xl mb-2"></i>
                @endif
            </div>

            <!-- TEXT -->
            @if(empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                <span id="logo-text" class="text-sm font-medium flex flex-col gap-1 text-center">
                    Logo sekolah tidak tersedia </br>
                    <p class="text-xs">Klik untuk menambahkan logo</p>
                </span>
            @endif

            @if(Auth::user()->role === 'Admin Sekolah')
                <!-- OVERLAY -->
                <label id="btn-open-edit-logo-dekstop"
                    class="absolute inset-0 bg-black/40 flex flex-col items-center justify-center opacity-0 group-hover:opacity-100 transition cursor-pointer">

                    <i class="fa-solid fa-pen text-white text-lg mb-1"></i>
                    <span class="text-white text-xs">Ubah Logo</span>
                </label>

                <!-- INPUT -->
                <input type="file" id="upload-logo" class="hidden" accept="image/*">
            @endif
        </div>

        <div class="flex-1 bg-[#0071BC] text-white flex flex-col">

            <!-- MENU -->
            <ul class="mt-14 space-y-4 px-2">
                <li class="list-menu-sidebar-dekstop-student">
                    <a href="{{ route('lms.schoolAdmin.dashboard.view', [
                            'role' => Auth::user()->role,
                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                        ]) }}" class="flex items-center gap-3 px-4 py-3 text-md hover:bg-[#FFFFFF26] rounded-lg transition">

                        <i class="fa-solid fa-house"></i>
                        <span> Beranda </span>
                        @feature('proctor')
                        @include('components.proctor-menu')
                        @endfeature
                </li>
                {{-- ====================================================== --}}
{{-- REGISTRASI GURU --}}
{{-- ====================================================== --}}
@feature('academic_documents')
<li class="list-item">

    <div class="dropdown-menu w-full flex flex-col items-start">

        {{-- TOGGLE REGISTRASI GURU --}}
        <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">

            {{-- ICON --}}
            <i class="fa-solid fa-user-plus text-[15px] w-5 text-center"></i>

            {{-- NAMA MENU --}}
            <span class="text-[14px]">
                Informasi Guru
            </span>

            {{-- CHEVRON --}}
            <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>

        </div>


        {{-- ================================================== --}}
        {{-- DROPDOWN CONTENT --}}
        {{-- ================================================== --}}
        <div class="content-dropdown pl-6 pr-3.5 w-full">


            {{-- ================================================== --}}
            {{-- 1. ANALISIS CP HINGGA ATP --}}
            {{-- ================================================== --}}
            <div class="flex flex-col py-2 mt-1">

                @feature('academic_documents.analisis')
                <a href="{{ route('lms.schoolAdmin.registrasiGuru.analisis', [
                        'role' => Auth::user()->role,
                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                    ]) }}"
                   class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                    Analisis CP hingga ATP

                </a>
                @endfeature

            </div>


            {{-- ================================================== --}}
            {{-- 2. PROTA DAN PROSEM --}}
            {{-- ================================================== --}}
            <div class="flex flex-col py-2 mt-1">

                @feature('academic_documents.prota_prosem')
                <a href="{{ route('lms.schoolAdmin.registrasiGuru.prota-prosem', [
                        'role' => Auth::user()->role,
                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                    ]) }}"
                   class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                    PROTA & PROSEM

                </a>
                @endfeature

            </div>


            {{-- ================================================== --}}
            {{-- 3. ANALISIS RPPM DAN RPPM --}}
            {{-- ================================================== --}}
            <div class="flex flex-col py-2 mt-1">

                @feature('academic_documents.rppm')
                <a href="{{ route('lms.schoolAdmin.registrasiGuru.rppm', [
                        'role' => Auth::user()->role,
                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                    ]) }}"
                   class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                     RPP ^ RPPM

                </a>
                @endfeature

            </div>


            {{-- ================================================== --}}
            {{-- 4. REFLEKSI GURU --}}
            {{-- ================================================== --}}
            <div class="flex flex-col py-2 mt-1">

                @feature('academic_documents.refleksi')
                <a href="{{ route('lms.schoolAdmin.registrasiGuru.refleksiGuru', [
                        'role' => Auth::user()->role,
                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                    ]) }}"
                   class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                    Refleksi Guru

                </a>
                @endfeature

            </div>


        </div>

    </div>

</li>
                @endfeature
                @feature('academic_management')
                <li class="list-menu-sidebar-dekstop-student">
                    <a href="{{ route('lms.academicManagement.view', [
                            'role' => Auth::user()->role,
                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                        ]) }}" class="flex items-center gap-3 px-4 py-3 text-md hover:bg-[#FFFFFF26] rounded-lg transition">

                        <i class="fa-solid fa-school-flag"></i>
                        <span>LMS</span>
                    </a>
                </li>
                @endfeature
            </ul>

            <!-- FOOTER -->
            <div class="mt-auto">
                <hr class="border-white border opacity-60 mb-10 mx-6">

                <div class="pb-16 -ml-2 flex justify-center">
                    <div class="flex flex-col w-max">
                        <span class="text-[13px] mb-3">
                            Powered By:
                        </span>
                        <img src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" alt="Belajar Cerdas" class="h-12 object-contain">
                    </div>
                </div>
            </div>
        </div>
    </aside>

    <div class="relative left-72.5 w-[calc(100%-290px)] transition-all duration-500 ease-in-out hidden md:block">
        <div class="content">
            <!-- Navbar for PC -->
            <div class="sticky top-0 z-40 w-full h-16 sm:h-18 bg-[#0071BC] shadow-sm flex items-center justify-between px-6 sm:px-8 snap-top">
                <header class="text-[20px] font-bold flex items-center gap-3.5">
                    @if (isset($linkBackButton))
                        <a href="{{ $linkBackButton }}">
                            @if (isset($backButton))
                                <div class="flex items-center gap-2">
                                    <button class="font-bold text-xl cursor-pointer text-white">{!! $backButton !!}</button>
                                    <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                                </div>
                            @endif
                        </a>
                    @else
                        @if (isset($backButton))
                            <div class="flex items-center gap-2">
                                <button class="font-bold text-xl cursor-pointer">{!! $backButton !!}</button>
                                <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                            </div>
                        @else
                            <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                        @endif
                    @endif
                </header>

                <div class="list-item-button-profile m-2 z-40">
                    <div class="dropdown-menu hidden lg:block">
                        <div class="flex items-center gap-3.5 relative">
                            <div class="flex flex-col">
                                <span class="text-[12px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->SchoolStaffProfile->nama_lengkap ?? '', 20) }}
                                </span>
                                <span class="text-[11px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->role ?? '', 20) }}
                                </span>
                            </div>
                            <i class="fas fa-circle-user text-4xl text-white opacity-85 toggle-menu-button-profile cursor-pointer"></i>

                            <!-- DROPDOWN -->
                            <div
                                class="content-dropdown-button-profile absolute right-0 top-full mt-2 bg-white border border-gray-200 shadow-lg w-55 rounded-lg">
                                <a href="{{ route('lms.schoolAdmin.dashboard.view', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                        <i class="fa-solid fa-house"></i>
                                        Beranda
                                    </div>
                                </a>

                                <a href="{{ route('profile-account-school-partner.view', [
                                    'role'       => Auth::user()->role,
                                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                    'schoolId'   => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                        <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                    </div>
                                </a>

                                <form action="{{ route('logout') }}" method="POST">
                                    @csrf
                                    <button
                                        class="w-full flex items-center pl-3.5 py-3 gap-2 text-[13px] hover:bg-gray-100 cursor-pointer">
                                        <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                                        Keluar
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- profile button rounded mobile -->
                <div class="list-item-button-profile relative lg:hidden z-40">
                    <div class="dropdown-menu">
                        <div class="toggle-menu-button-profile cursor-pointer">
                            <i class="fas fa-circle-user text-4xl text-white"></i>
                        </div>
                        <div
                            class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                            <a href="{{ route('lms.schoolAdmin.dashboard.view', [
                                    'role' => Auth::user()->role,
                                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                    'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                ]) }}">
                                <div
                                    class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                    <i class="fa-solid fa-house"></i>
                                    Beranda
                                </div>
                            </a>

                            <a href="{{ route('profile-account-school-partner.view', [
                                'role'       => Auth::user()->role,
                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                'schoolId'   => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                            ]) }}">
                                <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                    <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                </div>
                            </a>

                            <form action="{{ route('logout') }}" method="POST">
                                @csrf
                                <button
                                    class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                    <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                    Keluar
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>            
        </div>
    </div>

    <!--- Sidebar Beranda for mobile ---->
    <nav class="navbar-beranda-phone sticky top-0 z-40 w-full h-20 flex justify-between items-center md:hidden bg-white shadow-lg px-6">
        <div class="flex items-center h-full">
            <label for="my-drawer-1">
                <i class="fas fa-bars text-2xl relative top-1 cursor-pointer"></i>
            </label>
            <a href="{{ route('lms.schoolAdmin.dashboard.view', [
                    'role' => Auth::user()->role,
                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                    'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                ]) }}">
                <img src="{{ asset('assets/images/logo-bc/main-logo-bc.svg') }}" alt="" class="w-30 ml-4">
            </a>
        </div>
        <div class="flex items-center gap-8 text-2xl relative top-1 z-40">
            <!-- profile button rounded -->
            <div class="list-item-button-profile relative md:hidden">
                <div class="dropdown-menu">
                    <div class="toggle-menu-button-profile cursor-pointer">
                        <i class="fas fa-circle-user text-4xl text-[#0071BC] font-bold"></i>
                    </div>
                    <div
                        class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                        <a href="{{ route('lms.schoolAdmin.dashboard.view', [
                                'role' => Auth::user()->role,
                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                            ]) }}">
                            <div
                                class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                <i class="fa-solid fa-house"></i>
                                Beranda
                            </div>
                        </a>

                        <a href="{{ route('profile-account-school-partner.view', [
                            'role'       => Auth::user()->role,
                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                            'schoolId'   => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                        ]) }}">
                            <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                            </div>
                        </a>

                        <form action="{{ route('logout') }}" method="POST">
                            @csrf
                            <button
                                class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                Keluar
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </nav>

    <div class="drawer md:hidden z-9999">
        <input id="my-drawer-1" type="checkbox" class="drawer-toggle"/>

        <div class="drawer-side">
            <label for="my-drawer-1" class="drawer-overlay"></label>

            <div class="bg-gray-50 min-h-full min-w-[65vw] flex flex-col">

                <!-- HEADER -->
                <header class="h-20 px-4 bg-[#0071BC] flex items-center justify-between shadow-sm">
                    <img src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" class="h-9 object-contain" alt="Belajar Cerdas">

                    <label for="my-drawer-1">
                        <i class="fas fa-xmark text-2xl text-white cursor-pointer"></i>
                    </label>
                </header>

                <!-- CARD SEKOLAH -->
                <div id="btn-open-edit-logo-mobile" class="relative flex flex-col items-center cursor-pointer">

                    <div class="mx-4 mt-4 p-4 flex flex-col items-center">
                        <!-- LOGO -->
                        @if(!empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                            <img src="{{ asset(Auth::user()->SchoolStaffProfile->SchoolPartner->logo) }}"
                                class="w-32 h-20 rounded-full object-contain bg-white" alt="Logo Sekolah">
                        @else
                            <div class="w-20 h-20 rounded-full bg-gray-100 flex items-center justify-center border border-gray-200 mb-2">
                                <i class="fa-solid fa-school text-3xl text-gray-400"></i>
                            </div>

                            <span class="text-center text-sm">
                                Logo sekolah tidak tersedia <br>
                                <span class="text-xs">Klik untuk menambahkan logo</span>
                            </span>
                        @endif
                    </div>

                    <!-- OVERLAY MOBILE -->
                    <div class="absolute inset-0 bg-black/40 flex flex-col items-center justify-center opacity-0 hover:opacity-100 transition">

                        <i class="fa-solid fa-pen text-white text-lg mb-1"></i>
                        <span class="text-white text-xs">Ubah Logo</span>
                    </div>

                </div>

                <div class="border border-gray-200"></div>

                <!-- PROFILE SISWA -->
                <div class="flex items-center gap-3 px-4 py-4 mt-2">
                    <i class="fas fa-circle-user text-3xl text-gray-400"></i>
                    <div>
                        <p class="text-sm font-semibold leading-tight">
                            {{ Str::limit(Auth::user()->SchoolStaffProfile->nama_lengkap ?? '', 20) }}
                        </p>
                        <p class="text-xs text-gray-500">
                            {{ Auth::user()->role }}
                        </p>
                    </div>
                </div>

                <div class="border border-gray-200"></div>

                <!-- MENU -->
                <ul class="flex-1 px-3 py-2 space-y-1 text-sm mt-6 flex flex-col gap-4">
                    <li class="list-menu-sidebar-mobile-student">
                        <a href="{{ route('lms.schoolAdmin.dashboard.view', [
                            'role' => Auth::user()->role,
                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                        ]) }}" class="flex items-center gap-3 px-4 py-3 text-md hover:bg-gray-200 transition">

                            <i class="fa-solid fa-home"></i>
                            <span>Beranda</span>
                            @feature('proctor')
                            @include('components.proctor-menu')
                            @endfeature
                    </li>

                    @feature('academic_management')
                    <li class="list-menu-sidebar-mobile-student">
                        <a href="{{ route('lms.academicManagement.view', [
                            'role' => Auth::user()->role,
                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                        ]) }}" class="flex items-center gap-3 px-4 py-3 text-md hover:bg-gray-200 transition">

                            <i class="fa-solid fa-school-flag"></i>
                            <span>LMS</span>
                        </a>
                    </li>
                    @endfeature
                </ul>

                <!-- LOGOUT -->
                <div class="p-4 border-t border-gray-300">
                    <form action="{{ route('logout') }}" method="POST">
                        @csrf
                        <button
                            class="w-full flex items-center justify-center py-3 bg-red-300 rounded-full gap-2 cursor-pointer transition-all duration-300 hover:bg-red-400 focus:ring-2 focus:ring-red-400 active:scale-95">
                            <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                            Keluar
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
        
    <div id="alert-success-insert-school-logo"></div>

    <!--- modal ubah logo sekolah --->
    <dialog id="edit-school-logo" class="modal">
        <div class="modal-box bg-white w-105">
            <form id="edit-school-logo-form" data-school-name="{{ $schoolName }}" data-school-id="{{ $schoolId }}">
                <!-- TITLE -->
                <h3 class="font-bold text-lg text-center mb-6">
                    Ubah Logo Sekolah
                </h3>
    
                <!-- PREVIEW -->
                <div class="flex justify-center mb-6">
                    <div id="preview-container" class="w-32 h-32 flex items-center justify-center transition-all duration-200">
    
                        <div id="preview-inner" class="w-full h-full flex items-center justify-center
                            {{ Auth::user()->SchoolStaffProfile->SchoolPartner->logo ? '' : 'rounded-full bg-gray-100 border border-gray-300 overflow-hidden' }}">
    
                            <!-- IMAGE -->
                            <img id="preview-logo-modal" src="{{ !empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo) ? asset(Auth::user()->SchoolStaffProfile->SchoolPartner->logo) : '' }}" 
                            class="max-w-full max-h-full object-cover {{ empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo) ? 'hidden' : '' }}">
    
                            <!-- ICON -->
                            @if(empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                                <i id="icon-logo-modal" class="fa-solid fa-school text-3xl text-gray-400"></i>
                            @endif
                        </div>
                    </div>
                </div>
    
                <!-- UPLOAD AREA -->
                <label for="input-school-logo"
                    class="flex flex-col items-center justify-center w-full h-28 border-2 border-dashed border-gray-300 rounded-xl cursor-pointer hover:border-[#0071BC] transition">
    
                    <i class="fa-solid fa-cloud-arrow-up text-2xl text-gray-400 mb-2"></i>
                    <span class="text-sm text-gray-500">
                        Klik untuk upload logo
                    </span>
                    <span class="text-xs text-gray-400">
                        JPG, JPEG, PNG, (Max 2MB)
                    </span>
                </label>
    
                <!-- INPUT -->
                <input id="input-school-logo" name="school_logo" type="file" class="hidden" onchange="previewSchoolLogoInput(event, 'input-school-logo')" accept=".jpg, .jpeg, .png">
    
                <!-- ERROR -->
                <p id="error-school_logo" class="text-red-500 text-xs mt-2"></p>
    
                <!-- ACTION -->
                <div class="flex justify-end gap-3 mt-6">
                    <button id="btn-save-school-logo" class="bg-[#0071BC] text-white px-6 py-2 rounded-lg font-bold cursor-pointer outline-none disabled:cursor-default">
                        Simpan
                    </button>
                </div>
            </form>
        </div>

        <form method="dialog" class="modal-backdrop">
            <button>close</button>
        </form>
    </dialog>
@elseif (in_array(Auth::user()->role, ['Kepala Sekolah', 'Wakil Kepala Sekolah']))
    <aside class="sidebar-beranda-student hidden md:flex flex-col w-72">

        <!-- HEADER PUTIH (MAIN LOGO) -->
        <div class="h-40 bg-white flex flex-col items-center justify-center border-b text-gray-500 relative group">

            <!-- LOGO WRAPPER -->
            <div id="logo-wrapper" class="flex items-center justify-center overflow-hidden">

                @if(!empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                    <img id="school-logo-preview" src="{{ asset(Auth::user()->SchoolStaffProfile->SchoolPartner->logo) }}" class="h-26 object-cover">
                @else
                    <i class="fa-solid fa-school text-4xl mb-2"></i>
                @endif
            </div>

            <!-- TEXT -->
            @if(empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                <span class="text-center text-sm">
                    Logo sekolah tidak tersedia.
                </span>
            @endif
        </div>

        <div class="flex-1 bg-[#0071BC] text-white flex flex-col">

            <ul class="max-h-112.5 overflow-y-auto pb-6 pt-6 space-y-3">

                <li class="list-item">
                    <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                        <i class="fa-solid fa-house text-[15px] w-5 text-center"></i>
                        @feature('headmaster.dashboard')
                        <a href="{{ route('lms.headmaster.dashboard.view', [
                            'role' => Auth::user()->role,
                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                        ]) }}" class="link-href text-[14px]">
                            Beranda</a>
                        @endfeature
                </li>

                            @feature('proctor')
                            @include('components.proctor-menu')
                            @endfeature

                @feature('headmaster')
                <li class="list-item">
                    <div class="dropdown-menu w-full flex flex-col items-start">
                        <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                            <i class="fa-solid fa-chart-line text-[15px] w-5 text-center"></i>
                            <span class="text-[14px]">Monitoring Sekolah</span>
                            <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                        </div>

                        <div class="content-dropdown pl-6 pr-3.5 w-full">
                            <div class="flex flex-col py-2 mt-1">
                                @feature('headmaster.dashboard')
                                <a href="{{ route('lms.headmaster.academic.report', [
                                    'role' => Auth::user()->role,
                                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                    'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                ]) }}"  class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                    Laporan Akademik
                                </a>
                                @endfeature
                                @feature('headmaster.dashboard')
                                <a href="{{ route('lms.headmaster.teacher.activity', [
                                    'role' => Auth::user()->role,
                                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                    'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                    Aktivitas Guru
                                </a>
                                @endfeature
                                @if (Auth::user()->role == 'Kepala Sekolah')
                                    @feature('headmaster.daily_agenda')
                                    <a href="{{ route('lms.headmaster.teacherDailyAgernda.monitoring', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Agenda Harian Guru
                                    </a>
                                    @endfeature
                                @endif
                            </div>
                        </div>
                    </div>
                </li>
                @endfeature

                 {{-- ====================================================== --}}
{{-- REGISTRASI GURU --}}
{{-- ====================================================== --}}
@feature('academic_documents')
<li class="list-item">

    <div class="dropdown-menu w-full flex flex-col items-start">

        {{-- TOGGLE REGISTRASI GURU --}}
        <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">

            {{-- ICON --}}
            <i class="fa-solid fa-user-plus text-[15px] w-5 text-center"></i>

            {{-- NAMA MENU --}}
            <span class="text-[14px]">
                Informasi Guru
            </span>

            {{-- CHEVRON --}}
            <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>

        </div>


        {{-- ================================================== --}}
        {{-- DROPDOWN CONTENT --}}
        {{-- ================================================== --}}
        <div class="content-dropdown pl-6 pr-3.5 w-full">


            {{-- ================================================== --}}
            {{-- 1. ANALISIS CP HINGGA ATP --}}
            {{-- ================================================== --}}
            <div class="flex flex-col py-2 mt-1">

                @feature('academic_documents.analisis')
                <a href="{{ route('lms.schoolAdmin.registrasiGuru.analisis', [
                        'role' => Auth::user()->role,
                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                    ]) }}"
                   class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                    Analisis CP hingga ATP

                </a>
                @endfeature

            </div>


            {{-- ================================================== --}}
            {{-- 2. PROTA DAN PROSEM --}}
            {{-- ================================================== --}}
            <div class="flex flex-col py-2 mt-1">

                @feature('academic_documents.prota_prosem')
                <a href="{{ route('lms.schoolAdmin.registrasiGuru.prota-prosem', [
                        'role' => Auth::user()->role,
                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                    ]) }}"
                   class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                    PROTA & PROSEM

                </a>
                @endfeature

            </div>


            {{-- ================================================== --}}
            {{-- 3. ANALISIS RPPM DAN RPPM --}}
            {{-- ================================================== --}}
            <div class="flex flex-col py-2 mt-1">

                @feature('academic_documents.rppm')
                <a href="{{ route('lms.schoolAdmin.registrasiGuru.rppm', [
                        'role' => Auth::user()->role,
                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                    ]) }}"
                   class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                    RPP & RPPM

                </a>
                @endfeature

            </div>


            {{-- ================================================== --}}
            {{-- 4. REFLEKSI GURU --}}
            {{-- ================================================== --}}
            <div class="flex flex-col py-2 mt-1">

                @feature('academic_documents.refleksi')
                <a href="{{ route('lms.schoolAdmin.registrasiGuru.refleksiGuru', [
                        'role' => Auth::user()->role,
                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                    ]) }}"
                   class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">

                    Refleksi Guru

                </a>
                @endfeature

            </div>


        </div>

    </div>

</li>
                @endfeature

                @if (Auth::user()->role == 'Wakil Kepala Sekolah')
                    <li class="list-item mt-1">
                        <div class="dropdown-menu w-full flex flex-col items-start">
                            
                            <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                                <i class="fa-solid fa-circle-info text-[15px] w-5 text-center"></i>
                                <span class="text-[14px]">Informasi</span>
                                <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                            </div>

                            <div class="content-dropdown pl-6 pr-3.5 w-full">
                                <div class="flex flex-col py-2 mt-1">
                                    @feature('headmaster.calendar')
                                    <a href="{{ route('lms.headmaster.calendar.view', ['role' => Auth::user()->role, 'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah ?? 'sekolah', 'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id ?? 1]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Kalender Akademik
                                    </a>
                                    @endfeature
                                    
                                    @feature('headmaster.schedule')
                                    <a href="{{ route('lms.headmaster.schedule.view', ['role' => Auth::user()->role, 'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah ?? 'sekolah', 'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id ?? 1]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Jadwal Pelajaran
                                    </a>
                                    @endfeature

                                    {{-- TAMBAHAN MENU POLLING DI DESKTOP --}}
                                    @feature('polling.headmaster')
                                    <a href="{{ route('kepsek.polling.index') }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Manajemen Polling
                                    </a>
                                    @endfeature
                                </div>
                            </div>
                            
                        </div>
                    </li>
                @endif
            </ul>

            <div class="mt-auto shrink-0">
                <hr class="border-white border opacity-60 mb-4 mx-6">

                <div class="pb-5 -ml-2">
                    <span class="text-xs mb-3 flex justify-center font-bold">
                        Partnership By:
                    </span>

                    <div class="flex justify-center w-full">
                        <img
                            src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" alt="Belajar Cerdas" class="h-10 object-contain"
                        >
                    </div>
                </div>
            </div>
        </div>
    </aside>

    <div class="relative left-72.5 w-[calc(100%-290px)] transition-all duration-500 ease-in-out hidden md:block">
        <div class="content">
            <div class="sticky top-0 z-40 w-full h-16 sm:h-18 bg-[#0071BC] shadow-sm flex items-center justify-between px-6 sm:px-8 snap-top">
                <header class="text-[20px] font-bold flex items-center gap-3.5">
                    @if (isset($linkBackButton))
                        <a href="{{ $linkBackButton }}">
                            @if (isset($backButton))
                                <div class="flex items-center gap-2">
                                    <button class="font-bold text-xl cursor-pointer text-white">{!! $backButton !!}</button>
                                    <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                                </div>
                            @endif
                        </a>
                    @else
                        @if (isset($backButton))
                            <div class="flex items-center gap-2">
                                <button class="font-bold text-xl cursor-pointer">{!! $backButton !!}</button>
                                <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                            </div>
                        @else
                            <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                        @endif
                    @endif
                </header>

                <div class="list-item-button-profile m-2 z-40">
                    <div class="dropdown-menu hidden lg:block">
                        <div class="flex items-center gap-3.5 relative">
                            <div class="flex flex-col">
                                <span class="text-[12px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->SchoolStaffProfile->nama_lengkap ?? '', 20) }}
                                </span>
                                <span class="text-[11px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->role ?? '', 20) }}
                                </span>
                            </div>
                            <i class="fas fa-circle-user text-4xl text-white opacity-85 toggle-menu-button-profile cursor-pointer"></i>

                            <div
                                class="content-dropdown-button-profile absolute right-0 top-full mt-2 bg-white border border-gray-200 shadow-lg w-55 rounded-lg">
                                <a href="{{ route('lms.headmaster.dashboard.view', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100 cursor-pointer">
                                        <i class="fa-solid fa-house"></i>
                                        Beranda
                                    </div>
                                </a>

                                <a href="{{ route('profile-account-school-partner.view', [
                                    'role'       => Auth::user()->role,
                                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                    'schoolId'   => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                        <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                    </div>
                                </a>

                                <form action="{{ route('logout') }}" method="POST">
                                    @csrf
                                    <button
                                        class="w-full flex items-center pl-3.5 py-3 gap-2 text-[13px] hover:bg-gray-100 cursor-pointer">
                                        <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                                        Keluar
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="list-item-button-profile relative lg:hidden z-40">
                    <div class="dropdown-menu">
                        <div class="toggle-menu-button-profile cursor-pointer">
                            <i class="fas fa-circle-user text-4xl text-white"></i>
                        </div>
                        <div
                            class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                            <a href="{{ route('lms.headmaster.dashboard.view', [
                                    'role' => Auth::user()->role,
                                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                    'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                ]) }}">
                                <div class="flex items-center pl-2 py-3.75 gap-2 text-[13px] hover:bg-gray-100 cursor-pointer">
                                    <i class="fa-solid fa-house"></i>
                                    Beranda
                                </div>
                            </a>
                            
                            <a href="{{ route('profile-account-school-partner.view', [
                                'role'       => Auth::user()->role,
                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                'schoolId'   => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                            ]) }}">
                                <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                    <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                </div>
                            </a>

                            <form action="{{ route('logout') }}" method="POST">
                                @csrf
                                <button
                                    class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                    <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                    Keluar
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>            
        </div>
    </div>

    <nav class="navbar-beranda-phone sticky top-0 z-40 w-full h-20 flex justify-between items-center md:hidden bg-white shadow-lg px-6">
        <div class="flex items-center h-full">
            <label for="my-drawer-1">
                <i class="fas fa-bars text-2xl relative top-1 cursor-pointer"></i>
            </label>
            <a href="{{ route('lms.headmaster.dashboard.view', [
                    'role' => Auth::user()->role,
                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                    'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                ]) }}" class="link-href text-[14px]">
                <img src="{{ asset('assets/images/logo-bc/main-logo-bc.svg') }}" alt="" class="w-30 ml-4">
            </a>
        </div>
        <div class="flex items-center gap-8 text-2xl relative top-1 z-40">
            <div class="list-item-button-profile relative md:hidden">
                <div class="dropdown-menu">
                    <div class="toggle-menu-button-profile cursor-pointer">
                        <i class="fas fa-circle-user text-4xl text-[#0071BC] font-bold"></i>
                    </div>
                    <div
                        class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                        <a href="{{ route('lms.headmaster.dashboard.view', [
                                'role' => Auth::user()->role,
                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                            ]) }}">
                            <div class="flex items-center pl-2 py-3.75 gap-2 text-[13px] hover:bg-gray-100 cursor-pointer">
                                <i class="fa-solid fa-house"></i>
                                Beranda
                            </div>
                        </a>
                        
                        <a href="{{ route('profile-account-school-partner.view', [
                            'role'       => Auth::user()->role,
                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                            'schoolId'   => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                        ]) }}">
                            <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                            </div>
                        </a>

                        <form action="{{ route('logout') }}" method="POST">
                            @csrf
                            <button
                                class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                Keluar
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </nav>

    <div class="drawer md:hidden z-9999">
        <input id="my-drawer-1" type="checkbox" class="drawer-toggle"/>

        <div class="drawer-side">
            <label for="my-drawer-1" class="drawer-overlay"></label>

            <div class="bg-gray-50 min-h-full min-w-[65vw] flex flex-col">

                <header class="h-20 px-4 bg-[#0071BC] flex items-center justify-between shadow-sm">
                    <img src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" class="h-9 object-contain" alt="Belajar Cerdas">

                    <label for="my-drawer-1">
                        <i class="fas fa-xmark text-2xl text-white cursor-pointer"></i>
                    </label>
                </header>

                <div class="relative flex flex-col items-center">

                    <div class="mx-4 mt-4 p-4 flex flex-col items-center">
                        <!-- LOGO -->
                        @if(!empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                            <img src="{{ asset(Auth::user()->SchoolStaffProfile->SchoolPartner->logo) }}"
                                class="w-32 h-20 rounded-full object-contain bg-white" alt="Logo Sekolah">
                        @else
                            <div class="w-20 h-20 rounded-full bg-gray-100 flex items-center justify-center border border-gray-200 mb-2">
                                <i class="fa-solid fa-school text-3xl text-gray-400"></i>
                            </div>

                            <span class="text-center text-sm">
                                Logo sekolah tidak tersedia.
                            </span>
                        @endif
                    </div>

                </div>

                <div class="border border-gray-200"></div>

                <div class="flex items-center gap-3 px-4 py-4 mt-2">
                    <i class="fas fa-circle-user text-3xl text-gray-400"></i>
                    <div>
                        <p class="text-sm font-semibold leading-tight">
                            {{ Str::limit(Auth::user()->SchoolStaffProfile->nama_lengkap ?? '', 20) }}
                        </p>
                        <p class="text-xs text-gray-500">
                            {{ Auth::user()->role }}
                        </p>
                    </div>
                </div>

                <div class="border border-gray-200"></div>

                <ul class="max-h-112.5 overflow-y-auto pb-6 pt-6 space-y-3">
                    
                    <li class="list-item">
                        <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                            <i class="fa-solid fa-house text-[15px] w-5 text-center"></i>
                            @feature('headmaster.dashboard')
                            <a href="{{ route('lms.headmaster.dashboard.view', [
                                    'role' => Auth::user()->role,
                                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                    'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                ]) }}" class="link-href text-[14px]">
                                Beranda</a>
                            @endfeature
                    </li>

                                @feature('proctor')
                                @include('components.proctor-menu')
                                @endfeature

                    @feature('headmaster')
                    <li class="list-item">
                        <div class="dropdown-menu w-full flex flex-col items-start">
                            <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                                <i class="fa-solid fa-chart-line text-[15px] w-5 text-center"></i>
                                <span class="text-[14px]">Monitoring Sekolah</span>
                                <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                            </div>

                            <div class="content-dropdown pl-6 pr-3.5 w-full">
                                <div class="flex flex-col py-2 mt-1">
                                    @feature('headmaster.dashboard')
                                    <a href="{{ route('lms.headmaster.academic.report', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Laporan Akademik
                                    </a>
                                    @endfeature
                                    @feature('headmaster.dashboard')
                                    <a href="{{ route('lms.headmaster.teacher.activity', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Aktivitas Guru
                                    </a>
                                    @endfeature
                                    @if (Auth::user()->role == 'Kepala Sekolah')
                                        @feature('headmaster.daily_agenda')
                                        <a href="{{ route('lms.headmaster.teacherDailyAgernda.monitoring', [
                                            'role' => Auth::user()->role,
                                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                        ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                            Agenda Harian Guru
                                        </a>
                                        @endfeature
                                    @endif
                                </div>
                            </div>
                        </div>
                    </li>
                    @endfeature

                    @if (Auth::user()->role == 'Wakil Kepala Sekolah')
                        <li class="list-item mt-1">
                            <div class="dropdown-menu w-full flex flex-col items-start">
                                
                                <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                                    <i class="fa-solid fa-circle-info text-[15px] w-5 text-center"></i>
                                    <span class="text-[14px]">Informasi</span>
                                    <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                                </div>

                                <div class="content-dropdown pl-6 pr-3.5 w-full">
                                    <div class="flex flex-col py-2 mt-1">
                                        @feature('headmaster.calendar')
                                        <a href="{{ route('lms.headmaster.calendar.view', ['role' => Auth::user()->role, 'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah ?? 'sekolah', 'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id ?? 1]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                            Kalender Akademik
                                        </a>
                                        @endfeature
                                        
                                        @feature('headmaster.schedule')
                                        <a href="{{ route('lms.headmaster.schedule.view', ['role' => Auth::user()->role, 'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah ?? 'sekolah', 'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id ?? 1]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                            Jadwal Pelajaran
                                        </a>
                                        @endfeature

                                        {{-- TAMBAHAN MENU POLLING DI MOBILE --}}
                                        @feature('polling.headmaster')
                                        <a href="{{ route('kepsek.polling.index') }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                            Manajemen Polling
                                        </a>
                                        @endfeature
                                    </div>
                                </div>
                                
                            </div>
                        </li>
                    @endif
                </ul>

                <div class="p-4 border-t border-gray-300">
                    <form action="{{ route('logout') }}" method="POST">
                        @csrf
                        <button
                            class="w-full flex items-center justify-center py-3 bg-red-300 rounded-full gap-2 cursor-pointer transition-all duration-300 hover:bg-red-400 focus:ring-2 focus:ring-red-400 active:scale-95">
                            <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                            Keluar
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
@elseif (in_array(Auth::user()->role, ['Wakil Kesiswaan']))
    <aside class="sidebar-beranda-student hidden md:flex flex-col w-72">

        <!-- HEADER PUTIH (MAIN LOGO) -->
        <div class="h-40 bg-white flex flex-col items-center justify-center border-b text-gray-500 relative group">

            <!-- LOGO WRAPPER -->
            <div id="logo-wrapper" class="flex items-center justify-center overflow-hidden">

                @if(!empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                    <img id="school-logo-preview" src="{{ asset(Auth::user()->SchoolStaffProfile->SchoolPartner->logo) }}" class="h-26 object-cover">
                @else
                    <i class="fa-solid fa-school text-4xl mb-2"></i>
                @endif
            </div>

            <!-- TEXT -->
            @if(empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                <span class="text-center text-sm">
                    Logo sekolah tidak tersedia.
                </span>
            @endif
        </div>

        <div class="flex-1 bg-[#0071BC] text-white flex flex-col">

            <ul class="max-h-112.5 overflow-y-auto pb-6 pt-6 space-y-3">

                <li class="list-item">
                    <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                        <i class="fa-solid fa-house text-[15px] w-5 text-center"></i>
                        <a href="{{ route('lms.student-vice-principal.dashboard.view', [
                            'role' => Auth::user()->role,
                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                            'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                        ]) }}" class="link-href text-[14px]">
                            Beranda</a>
                </li>

                            @feature('proctor')
                            @include('components.proctor-menu')
                            @endfeature

                @feature('reflection')
                <li class="list-item">
                    <div class="dropdown-menu w-full flex flex-col items-start">
                        <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                            <i class="fa-solid fa-chart-line text-[15px] w-5 text-center"></i>
                            <span class="text-[14px]">Monitoring Siswa</span>
                            <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                        </div>

                        <div class="content-dropdown pl-6 pr-3.5 w-full">
                            <div class="flex flex-col py-2 mt-1">
                                @feature('reflection.management')
                                <a href="{{ route('lms.student-vice-principal.reflection-management.view', [
                                    'role' => Auth::user()->role,
                                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                    'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                    Refleksi Harian
                                </a>
                                @endfeature
                            </div>
                        </div>
                    </div>
                </li>
                @endfeature

            </ul>

            <div class="mt-auto shrink-0">
                <hr class="border-white border opacity-60 mb-4 mx-6">

                <div class="pb-5 -ml-2">
                    <span class="text-xs mb-3 flex justify-center font-bold">
                        Partnership By:
                    </span>

                    <div class="flex justify-center w-full">
                        <img
                            src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" alt="Belajar Cerdas" class="h-10 object-contain"
                        >
                    </div>
                </div>
            </div>
        </div>
    </aside>

    <div class="relative left-72.5 w-[calc(100%-290px)] transition-all duration-500 ease-in-out hidden md:block">
        <div class="content">
            <div class="sticky top-0 z-40 w-full h-16 sm:h-18 bg-[#0071BC] shadow-sm flex items-center justify-between px-6 sm:px-8 snap-top">
                <header class="text-[20px] font-bold flex items-center gap-3.5">
                    @if (isset($linkBackButton))
                        <a href="{{ $linkBackButton }}">
                            @if (isset($backButton))
                                <div class="flex items-center gap-2">
                                    <button class="font-bold text-xl cursor-pointer text-white">{!! $backButton !!}</button>
                                    <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                                </div>
                            @endif
                        </a>
                    @else
                        @if (isset($backButton))
                            <div class="flex items-center gap-2">
                                <button class="font-bold text-xl cursor-pointer">{!! $backButton !!}</button>
                                <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                            </div>
                        @else
                            <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                        @endif
                    @endif
                </header>

                <div class="list-item-button-profile m-2 z-40">
                    <div class="dropdown-menu hidden lg:block">
                        <div class="flex items-center gap-3.5 relative">
                            <div class="flex flex-col">
                                <span class="text-[12px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->SchoolStaffProfile->nama_lengkap ?? '', 20) }}
                                </span>
                                <span class="text-[11px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->role ?? '', 20) }}
                                </span>
                            </div>
                            <i class="fas fa-circle-user text-4xl text-white opacity-85 toggle-menu-button-profile cursor-pointer"></i>

                            <div
                                class="content-dropdown-button-profile absolute right-0 top-full mt-2 bg-white border border-gray-200 shadow-lg w-55 rounded-lg">
                                <a href="{{ route('lms.student-vice-principal.dashboard.view', [
                                    'role' => Auth::user()->role,
                                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                    'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                        <i class="fa-solid fa-house"></i>
                                        Beranda
                                    </div>
                                </a>

                                <a href="{{ route('profile-account-school-partner.view', [
                                    'role'       => Auth::user()->role,
                                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                    'schoolId'   => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                        <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                    </div>
                                </a>

                                <form action="{{ route('logout') }}" method="POST">
                                    @csrf
                                    <button
                                        class="w-full flex items-center pl-3.5 py-3 gap-2 text-[13px] hover:bg-gray-100 cursor-pointer">
                                        <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                                        Keluar
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="list-item-button-profile relative lg:hidden z-40">
                    <div class="dropdown-menu">
                        <div class="toggle-menu-button-profile cursor-pointer">
                            <i class="fas fa-circle-user text-4xl text-white"></i>
                        </div>
                        <div
                            class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                            <a href="{{ route('lms.student-vice-principal.dashboard.view', [
                                    'role' => Auth::user()->role,
                                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                    'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                ]) }}">
                                <div
                                    class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                    <i class="fa-solid fa-house"></i>
                                    Beranda
                                </div>
                            </a>

                            <a href="{{ route('profile-account-school-partner.view', [
                                'role'       => Auth::user()->role,
                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                'schoolId'   => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                            ]) }}">
                                <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                    <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                </div>
                            </a>

                            <form action="{{ route('logout') }}" method="POST">
                                @csrf
                                <button
                                    class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                    <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                    Keluar
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>            
        </div>
    </div>

    <nav class="navbar-beranda-phone sticky top-0 z-40 w-full h-20 flex justify-between items-center md:hidden bg-white shadow-lg px-6">
        <div class="flex items-center h-full">
            <label for="my-drawer-1">
                <i class="fas fa-bars text-2xl relative top-1 cursor-pointer"></i>
            </label>
            <a href="{{ route('lms.student-vice-principal.dashboard.view', [
                    'role' => Auth::user()->role,
                    'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                    'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                ]) }}">
                <img src="{{ asset('assets/images/logo-bc/main-logo-bc.svg') }}" alt="" class="w-30 ml-4">
            </a>
        </div>
        <div class="flex items-center gap-8 text-2xl relative top-1 z-40">
            <div class="list-item-button-profile relative md:hidden">
                <div class="dropdown-menu">
                    <div class="toggle-menu-button-profile cursor-pointer">
                        <i class="fas fa-circle-user text-4xl text-[#0071BC] font-bold"></i>
                    </div>
                    <div
                        class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                        <a href="{{ route('lms.student-vice-principal.dashboard.view', [
                                'role' => Auth::user()->role,
                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                            ]) }}">
                            <div
                                class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                <i class="fa-solid fa-house"></i>
                                Beranda
                            </div>
                        </a>
                        
                        <a href="{{ route('profile-account-school-partner.view', [
                            'role'       => Auth::user()->role,
                            'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                            'schoolId'   => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                        ]) }}">
                            <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                            </div>
                        </a>

                        <form action="{{ route('logout') }}" method="POST">
                            @csrf
                            <button
                                class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                Keluar
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </nav>

    <div class="drawer md:hidden z-9999">
        <input id="my-drawer-1" type="checkbox" class="drawer-toggle"/>

        <div class="drawer-side">
            <label for="my-drawer-1" class="drawer-overlay"></label>

            <div class="bg-gray-50 min-h-full min-w-[65vw] flex flex-col">

                <header class="h-20 px-4 bg-[#0071BC] flex items-center justify-between shadow-sm">
                    <img src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" class="h-9 object-contain" alt="Belajar Cerdas">

                    <label for="my-drawer-1">
                        <i class="fas fa-xmark text-2xl text-white cursor-pointer"></i>
                    </label>
                </header>

                <div class="relative flex flex-col items-center">

                    <div class="mx-4 mt-4 p-4 flex flex-col items-center">
                        <!-- LOGO -->
                        @if(!empty(Auth::user()->SchoolStaffProfile->SchoolPartner->logo))
                            <img src="{{ asset(Auth::user()->SchoolStaffProfile->SchoolPartner->logo) }}"
                                class="w-32 h-20 rounded-full object-contain bg-white" alt="Logo Sekolah">
                        @else
                            <div class="w-20 h-20 rounded-full bg-gray-100 flex items-center justify-center border border-gray-200 mb-2">
                                <i class="fa-solid fa-school text-3xl text-gray-400"></i>
                            </div>

                            <span class="text-center text-sm">
                                Logo sekolah tidak tersedia.
                            </span>
                        @endif
                    </div>

                </div>

                <div class="border border-gray-200"></div>

                <div class="flex items-center gap-3 px-4 py-4 mt-2">
                    <i class="fas fa-circle-user text-3xl text-gray-400"></i>
                    <div>
                        <p class="text-sm font-semibold leading-tight">
                            {{ Str::limit(Auth::user()->SchoolStaffProfile->nama_lengkap ?? '', 20) }}
                        </p>
                        <p class="text-xs text-gray-500">
                            {{ Auth::user()->role }}
                        </p>
                    </div>
                </div>

                <div class="border border-gray-200"></div>

                <ul class="max-h-112.5 overflow-y-auto pb-6 pt-6 space-y-3">
                    
                    <li class="list-item">
                        <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                            <i class="fa-solid fa-house text-[15px] w-5 text-center"></i>
                            <a href="{{ route('lms.student-vice-principal.dashboard.view', [
                                'role' => Auth::user()->role,
                                'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                            ]) }}" class="link-href text-[14px]">
                                Beranda</a>
                    </li>

                                @feature('proctor')
                                @include('components.proctor-menu')
                                @endfeature

                    @feature('reflection')
                    <li class="list-item">
                        <div class="dropdown-menu w-full flex flex-col items-start">
                            <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                                <i class="fa-solid fa-chart-line text-[15px] w-5 text-center"></i>
                                <span class="text-[14px]">Monitoring Siswa</span>
                                <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                            </div>

                            <div class="content-dropdown pl-6 pr-3.5 w-full">
                                <div class="flex flex-col py-2 mt-1">
                                    @feature('reflection.management')
                                    <a href="{{ route('lms.student-vice-principal.reflection-management.view', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->SchoolStaffProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->SchoolStaffProfile->SchoolPartner->id
                                    ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Refleksi Harian
                                    </a>
                                    @endfeature
                                </div>
                            </div>
                        </div>
                    </li>
                    @endfeature
                </ul>

                <div class="p-4 border-t border-gray-300">
                    <form action="{{ route('logout') }}" method="POST">
                        @csrf
                        <button
                            class="w-full flex items-center jus3.5ify-center py-3 bg-red-300 rounded-full gap-2 cursor-pointer transition-all duration-300 hover:bg-red-400 focus:ring-2 focus:ring-red-400 active:scale-95">
                            <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                            Keluar
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
@elseif (in_array(Auth::user()->role, ['Orang Tua']))
    @php
        $studentId = request()->route('studentId');

        if (!$studentId) {
            $studentId = Auth::user()->ParentChildren()->value('user_id');
        }
    @endphp

    <aside class="sidebar-beranda-student hidden md:flex flex-col w-72">

        <!-- HEADER PUTIH (MAIN LOGO) -->
        <div class="h-40 bg-white flex flex-col items-center justify-center border-b text-gray-500 relative group">

            <!-- LOGO WRAPPER -->
            <div id="logo-wrapper" class="flex items-center justify-center overflow-hidden">

                @if(!empty(Auth::user()->ParentProfile->SchoolPartner->logo))
                    <img id="school-logo-preview" src="{{ asset(Auth::user()->ParentProfile->SchoolPartner->logo) }}" class="h-26 object-cover">
                @else
                    <i class="fa-solid fa-school text-4xl mb-2"></i>
                @endif
            </div>

            <!-- TEXT -->
            @if(empty(Auth::user()->ParentProfile->SchoolPartner->logo))
                <span class="text-center text-sm">
                    Logo sekolah tidak tersedia.
                </span>
            @endif
        </div>

        <div class="flex-1 bg-[#0071BC] text-white flex flex-col">

            <ul class="max-h-112.5 overflow-y-auto pb-6 pt-6 space-y-3">

                <li class="list-item">
                    <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                        <i class="fa-solid fa-house text-[15px] w-5 text-center"></i>
                        @feature('parent.dashboard')
                        <a href="{{ route('lms.parent.dashboard.view', [
                                'role' => Auth::user()->role,
                                'schoolName' => Auth::user()->ParentProfile->SchoolPartner->nama_sekolah,
                                'schoolId' => Auth::user()->ParentProfile->SchoolPartner->id,
                                'studentId' => $studentId
                            ]) }}" class="link-href text-[14px]">
                            Beranda
                        </a>
                        @endfeature
                    </div>
                </li>

                <li class="list-item">
                    <div class="dropdown-menu w-full flex flex-col items-start">
                        <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                            <i class="fa-solid fa-child text-[15px] w-5 text-center"></i>
                            <span class="text-[14px]">Perkembangan Anak</span>
                            <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                        </div>

                        <div class="content-dropdown pl-6 pr-3.5 w-full">
                            <div class="flex flex-col py-2 mt-1">
                                @feature('parent')
                                @feature('parent.grades')
                                <a href="{{ route('ortu.laporan-nilai', [
                                    'studentId' => $studentId
                                ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                    Laporan Nilai
                                </a>
                                @endfeature
                                @feature('parent.attendance')
                                <a href="{{ route('ortu.kehadiran', [
                                    'studentId' => $studentId
                                ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                    Kehadiran & Presensi
                                </a>
                                @endfeature
                                @endfeature
                                @feature('tka_tryout')
                                @feature('tka_tryout.parent_monitoring')
                                <a href="{{ route('lms.parent.tka-tryout-monitoring.view', [
                                    'role' => Auth::user()->role,
                                    'schoolName' => Auth::user()->ParentProfile->SchoolPartner->nama_sekolah,
                                    'schoolId' => Auth::user()->ParentProfile->SchoolPartner->id,
                                    'studentId' => $studentId
                                ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                    Hasil Tryout TKA
                                </a>
                                @endfeature
                                @endfeature
                            </div>
                        </div>
                    </div>
                </li>

                <li class="list-item mt-1">
                    <div class="dropdown-menu w-full flex flex-col items-start">
                        <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                            <i class="fa-solid fa-calendar-check text-[15px] w-5 text-center"></i>
                            <span class="text-[14px]">Informasi Sekolah</span>
                            <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                        </div>

                        <div class="content-dropdown pl-6 pr-3.5 w-full">
                            <div class="flex flex-col py-2 mt-1">
                                @feature('parent.academic')
                                @feature('parent')
                                <a href="{{ route('ortu.jadwal-pelajaran', [
                                    'studentId' => $studentId
                                ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                    Jadwal Pelajaran
                                </a>
                                <a href="{{ route('ortu.kalender-akademik', [
                                    'studentId' => $studentId
                                ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                    Kalender Akademik
                                </a>
                                @endfeature
                                @endfeature
                            </div>
                        </div>
                    </div>
                </li>
            </ul>

            <div class="mt-auto shrink-0">
                <hr class="border-white border opacity-60 mb-4 mx-6">

                <div class="pb-5 -ml-2">
                    <span class="text-xs mb-3 flex justify-center font-bold">
                        Partnership By:
                    </span>

                    <div class="flex justify-center w-full">
                        <img
                            src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" alt="Belajar Cerdas" class="h-10 object-contain"
                        >
                    </div>
                </div>
            </div>
        </div>
    </aside>

    <div class="relative left-72.5 w-[calc(100%-290px)] transition-all duration-500 ease-in-out hidden md:block">
        <div class="content">
            <div class="sticky top-0 z-40 w-full h-16 sm:h-18 bg-[#0071BC] shadow-sm flex items-center justify-between px-6 sm:px-8 snap-top">
                <header class="text-[20px] font-bold flex items-center gap-3.5">
                    @if (isset($linkBackButton))
                        <a href="{{ $linkBackButton }}">
                            @if (isset($backButton))
                                <div class="flex items-center gap-2">
                                    <button class="font-bold text-xl cursor-pointer text-white">{!! $backButton !!}</button>
                                    <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                                </div>
                            @endif
                        </a>
                    @else
                        @if (isset($backButton))
                            <div class="flex items-center gap-2">
                                <button class="font-bold text-xl cursor-pointer">{!! $backButton !!}</button>
                                <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                            </div>
                        @else
                            <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                        @endif
                    @endif
                </header>

                <div class="list-item-button-profile m-2 z-40">
                    <div class="dropdown-menu hidden lg:block">
                        <div class="flex items-center gap-3.5 relative">
                            <div class="flex flex-col">
                                <span class="text-[12px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->ParentProfile->nama_lengkap ?? '', 20) }}
                                </span>
                                <span class="text-[11px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->role ?? '', 20) }}
                                </span>
                            </div>
                            <i class="fas fa-circle-user text-4xl text-white opacity-85 toggle-menu-button-profile cursor-pointer"></i>

                            <div
                                class="content-dropdown-button-profile absolute right-0 top-full mt-2 bg-white border border-gray-200 shadow-lg w-55 rounded-lg">
                                <a href="{{ route('lms.parent.dashboard.view', [
                                    'role' => Auth::user()->role,
                                    'schoolName' => Auth::user()->ParentProfile->SchoolPartner->nama_sekolah,
                                    'schoolId' => Auth::user()->ParentProfile->SchoolPartner->id,
                                    'studentId' => $studentId
                                ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100 cursor-pointer">
                                        <i class="fa-solid fa-house"></i>
                                        Beranda
                                    </div>
                                </a>

                                <a href="{{ route('profile-account-school-partner.view', [
                                    'role'       => Auth::user()->role,
                                    'schoolName' => Auth::user()->ParentProfile->SchoolPartner->nama_sekolah,
                                    'schoolId'   => Auth::user()->ParentProfile->SchoolPartner->id
                                ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                        <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                    </div>
                                </a>

                                <form action="{{ route('logout') }}" method="POST">
                                    @csrf
                                    <button
                                        class="w-full flex items-center pl-3.5 py-3 gap-2 text-[13px] hover:bg-gray-100 cursor-pointer">
                                        <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                                        Keluar
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="list-item-button-profile relative lg:hidden z-40">
                    <div class="dropdown-menu">
                        <div class="toggle-menu-button-profile cursor-pointer">
                            <i class="fas fa-circle-user text-4xl text-white"></i>
                        </div>
                        <div
                            class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                            <a href="{{ route('lms.parent.dashboard.view', [
                                    'role' => Auth::user()->role,
                                    'schoolName' => Auth::user()->ParentProfile->SchoolPartner->nama_sekolah,
                                    'schoolId' => Auth::user()->ParentProfile->SchoolPartner->id,
                                    'studentId' => $studentId
                                ]) }}">
                                <div
                                    class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                    <i class="fa-solid fa-house"></i>
                                    Beranda
                                </div>
                            </a>

                                <a href="{{ route('profile-account-school-partner.view', [
                                    'role'       => Auth::user()->role,
                                    'schoolName' => Auth::user()->ParentProfile->SchoolPartner->nama_sekolah,
                                    'schoolId'   => Auth::user()->ParentProfile->SchoolPartner->id
                                ]) }}">
                                    <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                        <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                    </div>
                                </a>

                            <form action="{{ route('logout') }}" method="POST">
                                @csrf
                                <button
                                    class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                    <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                    Keluar
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>            
        </div>
    </div>

    <nav class="navbar-beranda-phone sticky top-0 z-40 w-full h-20 flex justify-between items-center md:hidden bg-white shadow-lg px-6">
        <div class="flex items-center h-full">
            <label for="my-drawer-1">
                <i class="fas fa-bars text-2xl relative top-1 cursor-pointer"></i>
            </label>
            <a href="{{ route('lms.parent.dashboard.view', [
                    'role' => Auth::user()->role,
                    'schoolName' => Auth::user()->ParentProfile->SchoolPartner->nama_sekolah,
                    'schoolId' => Auth::user()->ParentProfile->SchoolPartner->id,
                    'studentId' => $studentId
                ]) }}">
                <img src="{{ asset('assets/images/logo-bc/main-logo-bc.svg') }}" alt="" class="w-30 ml-4">
            </a>
        </div>
        <div class="flex items-center gap-8 text-2xl relative top-1 z-40">
            <div class="list-item-button-profile relative md:hidden">
                <div class="dropdown-menu">
                    <div class="toggle-menu-button-profile cursor-pointer">
                        <i class="fas fa-circle-user text-4xl text-[#0071BC] font-bold"></i>
                    </div>
                    <div
                        class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                        <a href="{{ route('lms.parent.dashboard.view', [
                                'role' => Auth::user()->role,
                                'schoolName' => Auth::user()->ParentProfile->SchoolPartner->nama_sekolah,
                                'schoolId' => Auth::user()->ParentProfile->SchoolPartner->id,
                                'studentId' => $studentId
                            ]) }}">
                            <div
                                class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                <i class="fa-solid fa-house"></i>
                                Beranda
                            </div>
                        </a>
                        
                        <a href="{{ route('profile-account-school-partner.view', [
                            'role'       => Auth::user()->role,
                            'schoolName' => Auth::user()->ParentProfile->SchoolPartner->nama_sekolah,
                            'schoolId'   => Auth::user()->ParentProfile->SchoolPartner->id
                        ]) }}">
                            <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                            </div>
                        </a>

                        <form action="{{ route('logout') }}" method="POST">
                            @csrf
                            <button
                                class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                Keluar
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </nav>

    <div class="drawer md:hidden z-9999">
        <input id="my-drawer-1" type="checkbox" class="drawer-toggle"/>

        <div class="drawer-side">
            <label for="my-drawer-1" class="drawer-overlay"></label>

            <div class="bg-gray-50 min-h-full min-w-[65vw] flex flex-col">

                <header class="h-20 px-4 bg-[#0071BC] flex items-center justify-between shadow-sm">
                    <img src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" class="h-9 object-contain" alt="Belajar Cerdas">

                    <label for="my-drawer-1">
                        <i class="fas fa-xmark text-2xl text-white cursor-pointer"></i>
                    </label>
                </header>

                <div class="relative flex flex-col items-center">

                    <div class="mx-4 mt-4 p-4 flex flex-col items-center">
                        <!-- LOGO -->
                        @if(!empty(Auth::user()->ParentProfile->SchoolPartner->logo))
                            <img src="{{ asset(Auth::user()->ParentProfile->SchoolPartner->logo) }}"
                                class="w-32 h-20 rounded-full object-contain bg-white" alt="Logo Sekolah">
                        @else
                            <div class="w-20 h-20 rounded-full bg-gray-100 flex items-center justify-center border border-gray-200 mb-2">
                                <i class="fa-solid fa-school text-3xl text-gray-400"></i>
                            </div>

                            <span class="text-center text-sm">
                                Logo sekolah tidak tersedia.
                            </span>
                        @endif
                    </div>

                </div>

                <div class="border border-gray-200"></div>

                <div class="flex items-center gap-3 px-4 py-4 mt-2">
                    <i class="fas fa-circle-user text-3xl text-gray-400"></i>
                    <div>
                        <p class="text-sm font-semibold leading-tight">
                            {{ Str::limit(Auth::user()->ParentProfile->nama_lengkap ?? '', 20) }}
                        </p>
                        <p class="text-xs text-gray-500">
                            {{ Auth::user()->role }}
                        </p>
                    </div>
                </div>

                <div class="border border-gray-200"></div>

                <ul class="max-h-112.5 overflow-y-auto pb-6 pt-6 space-y-3">
                    
                    <li class="list-item">
                        <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                            <i class="fa-solid fa-house text-[15px] w-5 text-center"></i>
                            @feature('parent.dashboard')
                            <a href="{{ route('lms.parent.dashboard.view', [
                                'role' => Auth::user()->role,
                                'schoolName' => Auth::user()->ParentProfile->SchoolPartner->nama_sekolah,
                                'schoolId' => Auth::user()->ParentProfile->SchoolPartner->id,
                                'studentId' => $studentId
                            ]) }}" class="link-href text-[14px]">
                                Beranda
                            </a>
                            @endfeature
                        </div>
                    </li>

                    <li class="list-item">
                        <div class="dropdown-menu w-full flex flex-col items-start">
                            <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                                <i class="fa-solid fa-child text-[15px] w-5 text-center"></i>
                                <span class="text-[14px]">Perkembangan Anak</span>
                                <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                            </div>

                            <div class="content-dropdown pl-6 pr-3.5 w-full">
                                <div class="flex flex-col py-2 mt-1">
                                    @feature('parent')
                                    @feature('parent.grades')
                                    <a href="{{ route('ortu.laporan-nilai', [
                                        'studentId' => $studentId
                                    ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Laporan Nilai
                                    </a>
                                    @endfeature
                                    @feature('parent.attendance')
                                    <a href="{{ route('ortu.kehadiran', [
                                        'studentId' => $studentId
                                    ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Kehadiran & Presensi
                                    </a>
                                    @endfeature
                                    @endfeature
                                    @feature('tka_tryout')
                                    @feature('tka_tryout.parent_monitoring')
                                    <a href="{{ route('lms.parent.tka-tryout-monitoring.view', [
                                        'role' => Auth::user()->role,
                                        'schoolName' => Auth::user()->ParentProfile->SchoolPartner->nama_sekolah,
                                        'schoolId' => Auth::user()->ParentProfile->SchoolPartner->id,
                                        'studentId' => $studentId
                                    ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Hasil Tryout TKA
                                    </a>
                                    @endfeature
                                    @endfeature
                                </div>
                            </div>
                        </div>
                    </li>

                    <li class="list-item mt-1">
                        <div class="dropdown-menu w-full flex flex-col items-start">
                            <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                                <i class="fa-solid fa-calendar-check text-[15px] w-5 text-center"></i>
                                <span class="text-[14px]">Informasi Sekolah</span>
                                <i class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                            </div>

                            <div class="content-dropdown pl-6 pr-3.5 w-full">
                                <div class="flex flex-col py-2 mt-1">
                                    @feature('parent.academic')
                                    @feature('parent')
                                    <a href="{{ route('ortu.jadwal-pelajaran', [
                                        'studentId' => $studentId
                                    ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Jadwal Pelajaran
                                    </a>
                                    <a href="{{ route('ortu.kalender-akademik', [
                                        'studentId' => $studentId
                                    ]) }}" class="link-href block py-2 text-[13px] hover:text-gray-300 cursor-pointer">
                                        Kalender Akademik
                                    </a>
                                    @endfeature
                                    @endfeature
                                </div>
                            </div>
                        </div>
                    </li>
                </ul>

                <div class="p-4 border-t border-gray-300">
                    <form action="{{ route('logout') }}" method="POST">
                        @csrf
                        <button
                            class="w-full flex items-center justify-center py-3 bg-red-300 rounded-full gap-2 cursor-pointer transition-all duration-300 hover:bg-red-400 focus:ring-2 focus:ring-red-400 active:scale-95">
                            <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                            Keluar
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
@elseif (in_array(Auth::user()->role, ['Yayasan']))
    @php
        $foundationId = Auth::user()->SchoolFoundationProfile->school_foundation_id;

        $financeAccessLinks = collect();

        if ($foundationId) {
            $financeAccessLinks = \App\Models\SchoolFoundationFinanceAccess::with([
                'SchoolPartner:id,nama_sekolah'
            ])->where('status_access', true)->whereNotNull('link')->whereHas('SchoolPartner', function ($query) use ($foundationId) {
                $query->where('school_foundation_id', $foundationId);
            })->orderBy('id')->get();
        }
    @endphp
    
    <aside class="sidebar-beranda-student hidden md:flex flex-col w-72">

        <!-- HEADER PUTIH (MAIN LOGO) -->
        <div class="h-40 bg-white flex flex-col items-center justify-center border-b text-gray-500 relative group">

            <!-- LOGO WRAPPER -->
            <div id="logo-wrapper" class="flex items-center justify-center overflow-hidden">

                @if(!empty(Auth::user()->SchoolFoundationProfile->SchoolFoundation->logo))
                    <img id="school-logo-preview" src="{{ asset(Auth::user()->SchoolFoundationProfile->SchoolFoundation->logo) }}" class="h-26 object-cover">
                @else
                    <i class="fa-solid fa-school text-4xl mb-2"></i>
                @endif
            </div>

            <!-- TEXT -->
            @if(empty(Auth::user()->SchoolFoundationProfile->SchoolFoundation->logo))
                <span class="text-center text-sm">
                    Logo yayasan tidak tersedia.
                </span>
            @endif
        </div>

        <div class="flex-1 bg-[#0071BC] text-white flex flex-col">

            <ul class="max-h-112.5 overflow-y-auto pb-6 pt-6 space-y-3">

                <li class="list-item">
                    <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                        <i class="fa-solid fa-house text-[15px] w-5 text-center"></i>
                        <a href="{{ route('lms.foundation.dashboard.view', [
                                'role' => Auth::user()->role,
                                'foundationId' => Auth::user()->SchoolFoundationProfile->school_foundation_id ?? null,
                            ]) }}" class="link-href text-[14px]">
                            Beranda</a>
                </li>

                            @feature('proctor')
                            @include('components.proctor-menu')
                            @endfeature

                <li class="list-item">
                    <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">

                        <i class="fa-solid fa-chalkboard-user w-5 text-center text-[15px]"></i>

                        <a href="{{ route('lms.foundation.teacher-performance.view', [
                            'role' => Auth::user()->role,
                            'foundationId' => Auth::user()->SchoolFoundationProfile->school_foundation_id ?? null,
                        ]) }}" class="link-href text-[14px]">
                            Kinerja Guru
                        </a>

                    </div>
                </li>

                <li class="list-item">
                    <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">

                        <i class="fa-solid fa-face-smile w-5 text-center text-[15px]"></i>

                        <a href="{{ route('lms.foundation.student-reflection.view', [
                            'role' => Auth::user()->role,
                            'foundationId' => Auth::user()->SchoolFoundationProfile->school_foundation_id ?? null,
                        ]) }}" class="link-href text-[14px]">
                            Refleksi
                        </a>

                    </div>
                </li>

                <li class="list-item">
                    <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">

                        <i class="fa-solid fa-users w-5 text-center text-[15px]"></i>

                        <a href="{{ route('lms.foundation.school-users.view', [
                            'role' => Auth::user()->role,
                            'foundationId' => Auth::user()->SchoolFoundationProfile->school_foundation_id ?? null,
                        ]) }}" class="link-href text-[14px]">
                            Warga Sekolah
                        </a>
                    </div>
                </li>
                
                @if ($financeAccessLinks->isNotEmpty())
                    <li class="list-item mt-1">
                        <div class="dropdown-menu w-full flex flex-col items-start">
                            <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                                <i class="fa-brands fa-google-drive text-[15px] w-5 text-center"></i>
                                <span class="text-[14px]">Link Keuangan</span>
                                <i id="rotate-icon" class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                            </div>

                            <div class="content-dropdown pl-6 pr-3.5 w-full">
                                <div class="flex flex-col py-2 mt-1">
                                    @foreach ($financeAccessLinks as $financeAccess)
                                        <a href="{{ $financeAccess->link }}" target="_blank" rel="noopener noreferrer"
                                            class="link-href block py-2 text-[12px] hover:text-gray-300 cursor-pointer">

                                            <span class="truncate">
                                                {{ $financeAccess->SchoolPartner->nama_sekolah }}
                                            </span>
                                        </a>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </li>
                @endif
            </ul>

            <div class="mt-auto shrink-0">
                <hr class="border-white border opacity-60 mb-4 mx-6">

                <div class="pb-5 -ml-2">
                    <span class="text-xs mb-3 flex justify-center font-bold">
                        Partnership By:
                    </span>

                    <div class="flex justify-center w-full">
                        <img
                            src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" alt="Belajar Cerdas" class="h-10 object-contain"
                        >
                    </div>
                </div>
            </div>
        </div>
    </aside>

    <div class="relative left-72.5 w-[calc(100%-290px)] transition-all duration-500 ease-in-out hidden md:block">
        <div class="content">
            <div class="sticky top-0 z-40 w-full h-16 sm:h-18 bg-[#0071BC] shadow-sm flex items-center justify-between px-6 sm:px-8 snap-top">
                <header class="text-[20px] font-bold flex items-center gap-3.5">
                    @if (isset($linkBackButton))
                        <a href="{{ $linkBackButton }}">
                            @if (isset($backButton))
                                <div class="flex items-center gap-2">
                                    <button class="font-bold text-xl cursor-pointer text-white">{!! $backButton !!}</button>
                                    <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                                </div>
                            @endif
                        </a>
                    @else
                        @if (isset($backButton))
                            <div class="flex items-center gap-2">
                                <button class="font-bold text-xl cursor-pointer">{!! $backButton !!}</button>
                                <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                            </div>
                        @else
                            <span class="font-bold text-xl cursor-pointer text-white">{{ $headerSideNav ?? '' }}</span>
                        @endif
                    @endif
                </header>

                <div class="list-item-button-profile m-2 z-40">
                    <div class="dropdown-menu hidden lg:block">
                        <div class="flex items-center gap-3.5 relative">
                            <div class="flex flex-col">
                                <span class="text-[12px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->SchoolFoundationProfile->nama_lengkap ?? '', 20) }}
                                </span>
                                <span class="text-[11px] text-white font-semibold leading-6">
                                    {{ Str::limit(Auth::user()->role ?? '', 20) }}
                                </span>
                            </div>
                            <i class="fas fa-circle-user text-4xl text-white opacity-85 toggle-menu-button-profile cursor-pointer"></i>

                            <div
                                class="content-dropdown-button-profile absolute right-0 top-full mt-2 bg-white border border-gray-200 shadow-lg w-55 rounded-lg">
                                <a href="{{ route('lms.foundation.dashboard.view', [
                                    'role' => Auth::user()->role,
                                    'foundationId' => Auth::user()->SchoolFoundationProfile->school_foundation_id,
                                ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100 cursor-pointer">
                                        <i class="fa-solid fa-house"></i>
                                        Beranda
                                    </div>
                                </a>

                                <a href="{{ route('profile-account-non-school-partner.view', [
                                    'role' => Auth::user()->role,
                                ]) }}">
                                    <div class="flex items-center pl-3 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                        <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                    </div>
                                </a>

                                <form action="{{ route('logout') }}" method="POST">
                                    @csrf
                                    <button
                                        class="w-full flex items-center pl-3.5 py-3 gap-2 text-[13px] hover:bg-gray-100 cursor-pointer">
                                        <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                                        Keluar
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="list-item-button-profile relative lg:hidden z-40">
                    <div class="dropdown-menu">
                        <div class="toggle-menu-button-profile cursor-pointer">
                            <i class="fas fa-circle-user text-4xl text-white"></i>
                        </div>
                        <div
                            class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                            <a href="{{ route('lms.foundation.dashboard.view', [
                                    'role' => Auth::user()->role,
                                    'foundationId' => Auth::user()->SchoolFoundationProfile->school_foundation_id,
                                ]) }}">
                                <div
                                    class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black">
                                    <i class="fa-solid fa-house"></i>
                                    Beranda
                                </div>
                            </a>
                            
                            <a href="{{ route('profile-account-non-school-partner.view', [
                                'role' => Auth::user()->role,
                            ]) }}">
                                <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                    <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                                </div>
                            </a>

                            <form action="{{ route('logout') }}" method="POST">
                                @csrf
                                <button
                                    class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                    <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                    Keluar
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>            
        </div>
    </div>

    <nav class="navbar-beranda-phone sticky top-0 z-40 w-full h-20 flex justify-between items-center md:hidden bg-white shadow-lg px-6">
        <div class="flex items-center h-full">
            <label for="my-drawer-1">
                <i class="fas fa-bars text-2xl relative top-1 cursor-pointer"></i>
            </label>
            <a href="{{ route('lms.foundation.dashboard.view', [
                    'role' => Auth::user()->role,
                    'foundationId' => Auth::user()->SchoolFoundationProfile->school_foundation_id,
                ]) }}">
                <img src="{{ asset('assets/images/logo-bc/main-logo-bc.svg') }}" alt="" class="w-30 ml-4">
            </a>
        </div>
        <div class="flex items-center gap-8 text-2xl relative top-1 z-40">
            <div class="list-item-button-profile relative md:hidden">
                <div class="dropdown-menu">
                    <div class="toggle-menu-button-profile cursor-pointer">
                        <i class="fas fa-circle-user text-4xl text-[#0071BC] font-bold"></i>
                    </div>
                    <div
                        class="content-dropdown-button-profile absolute bg-white border border-gray-200 shadow-lg w-35 rounded-lg mt-2 right-0">
                        <a href="{{ route('lms.foundation.dashboard.view', [
                                'role' => Auth::user()->role,
                                'foundationId' => Auth::user()->SchoolFoundationProfile->school_foundation_id,
                            ]) }}">
                            <div
                                class="flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                <i class="fa-solid fa-house"></i>
                                Beranda
                            </div>
                        </a>
                        
                        <a href="{{ route('profile-account-non-school-partner.view', [
                            'role' => Auth::user()->role,
                        ]) }}">
                            <div class="flex items-center pl-2 py-3 gap-2 text-[13px] hover:bg-gray-100">
                                <i class="fa-regular fa-circle-user text-base"></i> Profil Akun
                            </div>
                        </a>

                        <form action="{{ route('logout') }}" method="POST">
                            @csrf
                            <button
                                class="w-full flex items-center pl-2 py-3.75 gap-1.5 text-[13px] hover:bg-gray-100 hover:text-black cursor-pointer">
                                <i class="fa-solid fa-arrow-right-from-bracket text-base ml-0.75"></i>
                                Keluar
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </nav>

    <div class="drawer md:hidden z-9999">
        <input id="my-drawer-1" type="checkbox" class="drawer-toggle"/>

        <div class="drawer-side">
            <label for="my-drawer-1" class="drawer-overlay"></label>

            <div class="bg-gray-50 min-h-full min-w-[65vw] flex flex-col">

                <header class="h-20 px-4 bg-[#0071BC] flex items-center justify-between shadow-sm">
                    <img src="{{ asset('assets/images/logo-bc/white-logo-bc.svg') }}" class="h-9 object-contain" alt="Belajar Cerdas">

                    <label for="my-drawer-1">
                        <i class="fas fa-xmark text-2xl text-white cursor-pointer"></i>
                    </label>
                </header>

                <div class="relative flex flex-col items-center">

                    <div class="mx-4 mt-4 p-4 flex flex-col items-center">
                        <!-- LOGO -->
                        @if(!empty(Auth::user()->SchoolFoundationProfile->SchoolFoundation->logo))
                            <img src="{{ asset(Auth::user()->SchoolFoundationProfile->SchoolFoundation->logo) }}"
                                class="w-32 h-20 rounded-full object-contain bg-white" alt="Logo Sekolah">
                        @else
                            <div class="w-20 h-20 rounded-full bg-gray-100 flex items-center justify-center border border-gray-200 mb-2">
                                <i class="fa-solid fa-school text-3xl text-gray-400"></i>
                            </div>

                            <span class="text-center text-sm">
                                Logo yayasan tidak tersedia.
                            </span>
                        @endif
                    </div>
                </div>

                <div class="border border-gray-200"></div>

                <div class="flex items-center gap-3 px-4 py-4 mt-2">
                    <i class="fas fa-circle-user text-3xl text-gray-400"></i>
                    <div>
                        <p class="text-sm font-semibold leading-tight">
                            {{ Str::limit(Auth::user()->SchoolFoundationProfile->nama_lengkap ?? '', 20) }}
                        </p>
                        <p class="text-xs text-gray-500">
                            {{ Auth::user()->role }}
                        </p>
                    </div>
                </div>

                <div class="border border-gray-200"></div>

                <ul class="max-h-112.5 overflow-y-auto pb-6 pt-6 space-y-3">
                    
                    <li class="list-item">
                        <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                            <i class="fa-solid fa-house text-[15px] w-5 text-center"></i>
                            <a href="{{ route('lms.foundation.dashboard.view', [
                                'role' => Auth::user()->role,
                                'foundationId' => Auth::user()->SchoolFoundationProfile->school_foundation_id ?? null,
                            ]) }}" class="link-href text-[14px]">
                                Beranda</a>
                    </li>

                                @feature('proctor')
                                @include('components.proctor-menu')
                                @endfeature

                    <li class="list-item">
                        <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">

                            <i class="fa-solid fa-chalkboard-user w-5 text-center text-[15px]"></i>

                            <a href="{{ route('lms.foundation.teacher-performance.view', [
                                'role' => Auth::user()->role,
                                'foundationId' => Auth::user()->SchoolFoundationProfile->school_foundation_id ?? null,
                            ]) }}" class="link-href text-[14px]">
                                Kinerja Guru
                            </a>

                        </div>
                    </li>

                    <li class="list-item">
                        <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">

                            <i class="fa-solid fa-face-smile w-5 text-center text-[15px]"></i>

                            <a href="{{ route('lms.foundation.student-reflection.view', [
                                'role' => Auth::user()->role,
                                'foundationId' => Auth::user()->SchoolFoundationProfile->school_foundation_id ?? null,
                            ]) }}" class="link-href text-[14px]">
                                Refleksi
                            </a>

                        </div>
                    </li>

                    <li class="list-item">
                        <div class="content-menu flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">

                            <i class="fa-solid fa-users w-5 text-center text-[15px]"></i>

                            <a href="{{ route('lms.foundation.school-users.view', [
                                'role' => Auth::user()->role,
                                'foundationId' => Auth::user()->SchoolFoundationProfile->school_foundation_id ?? null,
                            ]) }}" class="link-href text-[14px]">
                                Warga Sekolah
                            </a>
                        </div>
                    </li>

                    @if ($financeAccessLinks->isNotEmpty())
                        <li class="list-item mt-1">
                            <div class="dropdown-menu w-full flex flex-col items-start">
                                <div class="toggle-menu-sidebar w-full flex items-center gap-3 relative cursor-pointer px-3 py-2 rounded-lg hover:bg-[#FFFFFF26] transition">
                                    <i class="fa-brands fa-google-drive text-[15px] w-5 text-center"></i>
                                    <span class="text-[14px]">Link Keuangan</span>
                                    <i id="rotate-icon" class="fas fa-chevron-down absolute right-3 text-[13px]"></i>
                                </div>

                                <div class="content-dropdown pl-6 pr-3.5 w-full">
                                    <div class="flex flex-col py-2 mt-1">
                                        @foreach ($financeAccessLinks as $financeAccess)
                                            <a href="{{ $financeAccess->link }}" target="_blank" rel="noopener noreferrer"
                                                class="link-href block py-2 text-[12px] hover:text-gray-300 cursor-pointer">

                                                <span class="truncate">
                                                    {{ $financeAccess->SchoolPartner->nama_sekolah }}
                                                </span>
                                            </a>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        </li>
                    @endif
                </ul>

                <div class="p-4 border-t border-gray-300">
                    <form action="{{ route('logout') }}" method="POST">
                        @csrf
                        <button
                            class="w-full flex items-center justify-center py-3 bg-red-300 rounded-full gap-2 cursor-pointer transition-all duration-300 hover:bg-red-400 focus:ring-2 focus:ring-red-400 active:scale-95">
                            <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                            Keluar
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
@else
    <div class="flex flex-col items-center justify-center min-h-screen bg-slate-50 px-4">
        <div class="bg-white p-8 rounded-2xl shadow-sm border border-slate-200 flex flex-col items-center text-center max-w-sm">
            <i class="fas fa-triangle-exclamation text-6xl text-amber-400 mb-4"></i>
            <h1 class="text-2xl font-bold text-slate-800 mb-2">Akses Ditolak</h1>
            <p class="text-slate-500 mb-8">Maaf, Anda tidak memiliki akses ke dashboard ini.</p>
            
            <form action="{{ route('logout') }}" method="POST" class="w-full">
                @csrf
                <button type="submit" class="w-full fle3.5 items-center justify-center py-3 bg-red-50 text-red-600 font-bold rounded-xl gap-2 cursor-pointer transition-all duration-300 hover:bg-red-500 hover:text-white border border-red-100">
                    <i class="fa-solid fa-arrow-right-from-bracket text-base"></i>
                    Kembali & Keluar
                </button>
            </form>
        </div>
    </div>
@endif

<script src="{{ asset('assets/js/components/sidebar-administrator.js') }}"></script> 
<script src="{{ asset('assets/js/components/sidebar-student.js') }}"></script> 
<script src="{{ asset('assets/js/components/navbar-button-profile.js') }}"></script>
<script src="{{ asset('assets/js/components/form-submit-school-logo.js') }}"></script>
<script src="{{ asset('assets/js/components/sidebar-resize.js') }}?v={{ file_exists(public_path('assets/js/components/sidebar-resize.js')) ? filemtime(public_path('assets/js/components/sidebar-resize.js')) : time() }}"></script>
<script>
document.addEventListener("DOMContentLoaded", function () {

    const dropdown = document.querySelector(".library-dropdown");
    const submenu = document.getElementById("librarySubmenu");

    if (dropdown && submenu) {
        dropdown.addEventListener("click", function () {
            submenu.classList.toggle("hidden");
        });
    }

});
</script>
<script>
function openLibraryMenu() {
    localStorage.setItem("openLibrary", "true");
}

document.addEventListener("DOMContentLoaded", function () {
    const openLibrary = localStorage.getItem("openLibrary");

    if (openLibrary === "true") {
        const el = document.getElementById("libraryDropdown");
        if (el) el.classList.remove("hidden");
    }
});
</script>
<script>
function openLibraryMenu() {
    localStorage.setItem("openLibrary", "true");
}

document.addEventListener("DOMContentLoaded", function () {
    const openLibrary = localStorage.getItem("openLibrary");

    if (openLibrary === "true") {
        const el = document.getElementById("libraryDropdown");
        if (el) el.classList.remove("hidden");
    }
});
</script>