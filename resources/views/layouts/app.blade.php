<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
  <head>
    @viteReactRefresh
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name') }}</title>
    <meta name="color-scheme" content="dark light">
    @include('layouts.partials.pwa')
    <script @cspNonce>
      (function() {
        try {
          var theme = localStorage.getItem('theme') || 'system';
          var d = document.documentElement;
          var isDark = theme === 'dark' || (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
          if (isDark) d.classList.add('dark'); else d.classList.remove('dark');
        } catch (e) { /* no-op */ }
      })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/navbar.tsx'])
    @stack('head')
    <script @cspNonce>(_=>{let a})()</script>
  </head>
  <body class="min-h-screen flex flex-col">
    <header class="site-header sticky top-0 z-30 border-b border-border">
      <div class="h-16" id="navbar"
        data-authenticated="{{ auth()->check() ? 'true' : 'false' }}"
        data-sign-in-url="{{ \App\Support\SignIn::available() ? route('login') : '' }}"
        data-sign-out-url="{{ route('logout') }}"
        data-user-name="{{ auth()->user()?->name }}"
        data-apps="{{ json_encode($switcherApps ?? []) }}"
        data-admin-settings-url="{{ $adminSettingsUrl ?? '' }}"
      ></div>
    </header>

    <main class="flex-1 px-safe pt-6 pb-16 sm:px-6 sm:pt-8 lg:px-8">
      <div class="mx-auto w-full max-w-[70rem]">
        @yield('content')
      </div>
    </main>

    <footer class="border-t border-border pt-6 pb-safe text-sm text-center text-muted-foreground">
      © {{ date('Y') }}
    </footer>

    @stack('scripts')
  </body>
</html>
