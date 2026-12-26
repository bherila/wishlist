<!doctype html>
<html lang="en">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta http-equiv="refresh" content="0;url={{ $destination }}">
    <title>{{ $impersonating ? 'Stop viewing as' : 'Signing out' }}</title>
  </head>
  <body>
    <main>
      <p>{{ $impersonating ? 'Ending the view-as session' : 'Signing out' }}…</p>
      <a href="{{ $destination }}" rel="nofollow noreferrer">{{ $impersonating ? 'Stop viewing as' : 'Continue signing out' }}</a>
    </main>
  </body>
</html>
