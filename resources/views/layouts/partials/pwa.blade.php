{{-- Installable PWA + Web Push head tags (public/manifest.webmanifest, public/sw.js). --}}
<link rel="manifest" href="/manifest.webmanifest">
<link rel="icon" type="image/svg+xml" href="/icons/icon.svg">
<link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
<meta name="theme-color" media="(prefers-color-scheme: light)" content="#2F45C5">
<meta name="theme-color" media="(prefers-color-scheme: dark)" content="#14151F">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Wishlist">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="vapid-public-key" content="{{ config('webpush.vapid.public_key') }}">
@vite(['resources/js/pwa.ts'])
