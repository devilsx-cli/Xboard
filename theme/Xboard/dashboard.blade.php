<!doctype html>
<html lang="zh-CN">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,minimum-scale=1,user-scalable=no" />
  <title>{{$title}}</title>
  @php
    $entry = "/theme/$theme/assets/umi.js";
    $advance = (bool) admin_setting('advance_cycle_enable', false);
    $choice = (int) admin_setting('renew_order_event_id', 0) === 2;
    $manifest = public_path('assets/admin/operations.json');
    if (($advance || $choice) && is_file($manifest)) {
        $cycleEntry = json_decode(file_get_contents($manifest), true)['cycles'] ?? '';
        if (preg_match('~^assets/xboard-cycles-[a-f0-9]{16}\.js$~', $cycleEntry) && is_file(public_path('assets/admin/' . $cycleEntry))) {
            $entry = '/assets/admin/' . $cycleEntry;
        }
    }
  @endphp
  <script type="module" crossorigin src="{{ $entry }}"></script>
</head>

<body>

  <script>
    window.routerBase = "/";
    window.settings = {
      title: '{{$title}}',
      assets_path: '/theme/{{$theme}}/assets',
      cycleOptions: { advance: @json($advance), choice: @json($choice), percent: {{ (int) admin_setting('advance_cycle_percent', 100) }} },
      theme: {
        color: '{{ $theme_config['theme_color'] ?? "default" }}',
      },
      version: '{{$version}}',
      background_url: '{{$theme_config['background_url']}}',
      description: '{{$description}}',
      i18n: [
        'zh-CN',
        'en-US',
        'ja-JP',
        'vi-VN',
        'ko-KR',
        'zh-TW',
        'fa-IR'
      ],
      logo: '{{$logo}}'
    }
  </script>
  <div id="app"></div>
  {!! $theme_config['custom_html'] !!}
</body>

</html>
