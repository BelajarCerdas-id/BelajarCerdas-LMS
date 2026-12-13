<!DOCTYPE html>
@php($brand = \App\Support\Branding::current())
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" translate="no" class="notranslate light" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="google" content="notranslate">
    <meta name="color-scheme" content="light">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="app-cache-version" content="{{ Cache::get('global_client_cache_version', 1) }}">

    <script>
        document.documentElement.setAttribute('data-theme', 'light');
        document.documentElement.classList.remove('dark');
        document.documentElement.classList.add('light');
        try {
            var savedSidebarWidth = localStorage.getItem('bc_sidebar_width');
            if (savedSidebarWidth) {
                document.documentElement.style.setProperty('--sidebar-width', savedSidebarWidth + 'px');
            }

            // Client-Side Cache Synchronizer (Auto-purge on Admin Force Clear)
            var serverCacheVersion = "{{ (string) Cache::get('global_client_cache_version', 1) }}";
            var localCacheVersion = localStorage.getItem('app_client_cache_version');
            if (localCacheVersion && localCacheVersion !== serverCacheVersion) {
                console.warn('[CacheManager] New cache epoch detected (' + localCacheVersion + ' -> ' + serverCacheVersion + '). Flushing client caches...');
                
                // Clear Service Worker & CacheStorage (HTTP CDN assets)
                if ('caches' in window) {
                    caches.keys().then(function (names) {
                        names.forEach(function (name) { caches.delete(name); });
                    });
                }

                // Preserve the CURRENT user's active exam state across the flush.
                // Exam keys are user-scoped (examStateKey in anticheat-core:
                // timer_assessment_test_*_u<id>, assessment_*_all_answered_u<id>,
                // duration_*_u<id>). Keep only this user's suffixed keys; foreign
                // and legacy (unsuffixed) exam keys fall through to the clear()
                // below, so a shared lab machine never carries one student's exam
                // state into the next login.
                // --- bcExamKeysToPreserve:start (unit-tested in tests/js/exam-state.test.mjs) ---
                function bcExamKeysToPreserve(storage, userId) {
                    var suffix = userId ? '_u' + userId : null;
                    var preserved = {};
                    for (var i = 0; i < storage.length; i++) {
                        var k = storage.key(i);
                        if (!k) continue;
                        var keep = (k === 'bc_sidebar_width');
                        if (!keep && suffix && k.indexOf(suffix) === k.length - suffix.length) {
                            keep = k.indexOf('timer_assessment_test_') === 0
                                || k.indexOf('duration_') === 0
                                || /^assessment_\d+_all_answered/.test(k);
                        }
                        if (keep) preserved[k] = storage.getItem(k);
                    }
                    return preserved;
                }
                // --- bcExamKeysToPreserve:end ---
                var preservedKeys = bcExamKeysToPreserve(localStorage, '{{ Auth::check() ? Auth::id() : '' }}');

                localStorage.clear();
                sessionStorage.clear();

                for (var pk in preservedKeys) {
                    localStorage.setItem(pk, preservedKeys[pk]);
                }
                localStorage.setItem('app_client_cache_version', serverCacheVersion);
            } else if (!localCacheVersion) {
                localStorage.setItem('app_client_cache_version', serverCacheVersion);
            }
        } catch (e) {}
    </script>

    <title id="title-icon-web" data-school-name="{{ Auth::check() ? (Auth::user()->StudentProfile?->SchoolPartner?->nama_sekolah ?? Auth::user()->SchoolStaffProfile?->SchoolPartner?->nama_sekolah) 
        : null }}" data-brand-title="{{ $brand['page_title'] }}"></title>
    <link rel="shortcut icon" type="{{ $brand['favicon_type'] }}" href="{{ asset($brand['favicon']) }}">

    <!-- Your compiled app.css (includes Tailwind, DaisyUI if configured) -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <!-- Your custom BelajarCerdas.css (consider merging into app.css if possible) -->
    <link rel="stylesheet" href="{{ asset('assets/css/BelajarCerdas.css') }}?v={{ file_exists(public_path('assets/css/BelajarCerdas.css')) ? filemtime(public_path('assets/css/BelajarCerdas.css')) : time() }}">

    <!-- jQuery CDN -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js" integrity="sha384-vtXRMe3mGCbOeY7l30aIg8H9p3GdeSe4IFlP6G8JMa7o7lXvnz3GFKzPxzJdPfGK" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    <!-- Chart.js CDN -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <!-- MathJax for rendering math formulas (MathML, LaTeX) -->
    <script>
        window.MathJax = {
            tex: {
                inlineMath: [['$', '$'], ['\\(', '\\)']],
                displayMath: [['$$', '$$'], ['\\[', '\\]']]
            },
            options: {
                skipHtmlTags: ['script', 'noscript', 'style', 'textarea', 'pre', 'code']
            },
            startup: {
                ready() {
                    MathJax.startup.defaultReady();
                    MathJax.startup.promise.then(() => {
                        window._mathJaxReady = true;
                    });
                }
            }
        };
    </script>
    <script id="MathJax-script" async src="https://cdn.jsdelivr.net/npm/mathjax@3/es5/tex-mml-chtml.js"></script>

    <!-- Asynchronously load Font Awesome (or self-host) -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"
        integrity="sha384-h/hnnw1Bi4nbpD6kE7nYfCXzovi622sY5WBxww8ARKwpdLj5kUWjRuyiXaD1U2JT"
        crossorigin="anonymous" referrerpolicy="no-referrer"
        media="print" onload="this.media='all'">
    <noscript>
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"
            integrity="sha384-h/hnnw1Bi4nbpD6kE7nYfCXzovi622sY5WBxww8ARKwpdLj5kUWjRuyiXaD1U2JT"
            crossorigin="anonymous" referrerpolicy="no-referrer">
    </noscript>

    <style>
        /* Light mode is enforced globally (see resources/css/app.css:
           color-scheme: light !important, background/color !important), so no
           prefers-color-scheme dark override is needed here. */
        :root, html, body {
            color-scheme: light !important;
            background-color: #ffffff !important;
            min-height: 100vh;
        }

        /* Global Select Dropdown Chevron Styling */
        select:not([multiple]):not([size]):not(.appearance-none):not(.no-custom-chevron),
        select:not([multiple])[size="1"]:not(.appearance-none):not(.no-custom-chevron),
        #dropdown-tahun-ajaran,
        #dropdown-semester,
        #dropdown-filter-class,
        #dropdown-school-class,
        #dropdown-filter-tahun-ajaran,
        #dropdown-filter-mapel,
        #semester {
            -webkit-appearance: none !important;
            -moz-appearance: none !important;
            appearance: none !important;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%2364748b' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.75' d='m6 8 4 4 4-4'/%3E%3C/svg%3E") !important;
            background-position: right 1rem center !important;
            background-repeat: no-repeat !important;
            background-size: 1.15rem 1.15rem !important;
            padding-right: 2.75rem !important;
        }
        select:not([multiple]):not([size]):not(.appearance-none):not(.no-custom-chevron):focus,
        select:not([multiple])[size="1"]:not(.appearance-none):not(.no-custom-chevron):focus,
        #dropdown-tahun-ajaran:focus,
        #dropdown-semester:focus,
        #dropdown-filter-class:focus,
        #dropdown-school-class:focus,
        #dropdown-filter-tahun-ajaran:focus,
        #dropdown-filter-mapel:focus,
        #semester:focus {
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%230071BC' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m6 8 4 4 4-4'/%3E%3C/svg%3E") !important;
        }
        select:not([multiple]):not([size]):not(.appearance-none):not(.no-custom-chevron):disabled,
        select:not([multiple])[size="1"]:not(.appearance-none):not(.no-custom-chevron):disabled {
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%239ca3af' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='m6 8 4 4 4-4'/%3E%3C/svg%3E") !important;
            cursor: not-allowed;
        }
        select.no-custom-chevron,
        .has-custom-chevron select,
        .no-custom-chevron select {
            background-image: none !important;
        }

        /* Login Page Styling (All Screens & Responsive Constraints) */
        .login-box {
            width: 100% !important;
            max-width: 420px !important;
            margin-left: auto !important;
            margin-right: auto !important;
            box-sizing: border-box !important;
        }

        .login-logo {
            display: block !important;
            margin-left: auto !important;
            margin-right: auto !important;
            object-fit: contain !important;
            height: 3.75rem !important;
            max-height: 64px !important;
        }

        .toggle-password-btn {
            position: absolute !important;
            right: 12px !important;
            top: 0 !important;
            bottom: 0 !important;
            margin-top: auto !important;
            margin-bottom: auto !important;
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
            width: 24px !important;
            height: 24px !important;
            padding: 0 !important;
            margin-left: 0 !important;
            margin-right: 0 !important;
            border: none !important;
            background: transparent !important;
            color: #94a3b8 !important;
            cursor: pointer !important;
            z-index: 10 !important;
            outline: none !important;
            transform: none !important;
            translate: none !important;
            transition: color 0.15s ease-in-out !important;
        }

        .toggle-password-btn:hover {
            color: #475569 !important;
        }

        /* 1366x768 & Compact Laptop Screen Optimizations for Login */
        @media screen and (max-width: 1400px) and (max-height: 850px),
               screen and (max-width: 1366px) and (min-width: 1024px),
               screen and (max-height: 768px) {
            .login-box {
                max-width: 380px !important;
                padding: 1.5rem !important;
            }

            .login-logo {
                height: 3.25rem !important;
                max-height: 52px !important;
                margin-bottom: 0.875rem !important;
            }
        }

        @media screen and (max-height: 700px) {
            .login-box {
                max-width: 350px !important;
                padding: 1.25rem !important;
            }

            .login-logo {
                height: 2.75rem !important;
                max-height: 44px !important;
                margin-bottom: 0.625rem !important;
            }
        }
    </style>
</head>
<body>
    
</body>
</html>

<script>
    const titleIconWeb = document.getElementById('title-icon-web');
    const schoolPartnerName = titleIconWeb.getAttribute('data-school-name');
    const brandTitle = titleIconWeb.getAttribute('data-brand-title');

    if (schoolPartnerName) {
        document.title = `LMS - ${schoolPartnerName}`
    } else {
        document.title = brandTitle
    }
</script>