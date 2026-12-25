<!DOCTYPE html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <link rel="icon" type="image/svg+xml" href="/build/vite.svg" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate" />
    <meta http-equiv="Pragma" content="no-cache" />
    <meta http-equiv="Expires" content="0" />
    <title>Packrs Accounting</title>
    @include('partials.iphone-app')
    @php
      $manifestPath = public_path('build/.vite/manifest.json');
      $manifest = file_exists($manifestPath)
        ? json_decode(file_get_contents($manifestPath), true)
        : [];
      $entry = $manifest['index.html'] ?? null;
    @endphp
    @if($entry)
      @if(isset($entry['css']))
        @foreach($entry['css'] as $css)
          <link rel="stylesheet" href="/build/{{ $css }}" />
        @endforeach
      @endif
    @endif
  </head>
  <body>
    <div id="root"></div>
    @if($entry)
      <script type="module" src="/build/{{ $entry['file'] }}"></script>
    @endif
  </body>
</html>
