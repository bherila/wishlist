<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title>{{ $data->listTitle }}</title>
</head>
<body style="margin: 0; padding: 0; background: #ECEBE7; font-family: Inter, system-ui, -apple-system, 'Segoe UI', sans-serif; color: #1D1C21">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background: #ECEBE7">
<tr><td align="center" style="padding: 24px 16px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width: 600px">
<tr><td style="background: #FFFFFF; border-radius: 14px; padding: 32px">
    <p style="margin: 0 0 20px; font-family: 'Bricolage Grotesque', Inter, sans-serif; font-size: 18px; font-weight: 700; color: #2F45C5">{{ $appName }}</p>
    <h1 style="margin: 0 0 16px; font-family: 'Bricolage Grotesque', Inter, sans-serif; font-size: 24px; line-height: 1.25; font-weight: 600">{{ $data->ownerName }} added to {{ $data->listTitle }}</h1>
    <ul style="margin: 0 0 20px; padding: 0 0 0 20px; font-size: 16px; line-height: 1.7">
        @foreach ($data->itemNames as $name)
        <li>{{ $name }}</li>
        @endforeach
        @if ($data->moreCount > 0)
        <li style="color: #5E5C66">and {{ $data->moreCount }} more</li>
        @endif
    </ul>
    <a href="{{ $data->listUrl }}" style="display: inline-block; padding: 14px 22px; border-radius: 10px; background: #2F45C5; color: #FFFFFF; font-weight: 600; font-size: 16px; text-decoration: none">Open the list</a>
</td></tr>
<tr><td style="padding: 16px 8px 0; font-size: 13px; line-height: 1.6; color: #5E5C66">
    You get these because you turned on emails about new items. <a href="{{ $data->settingsUrl }}" style="color: #2F45C5">Email settings</a>
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
