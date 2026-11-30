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
    <h1 style="margin: 0 0 20px; font-family: 'Bricolage Grotesque', Inter, sans-serif; font-size: 26px; line-height: 1.25; font-weight: 600">{{ $data->inviterName }} invited you to {{ $data->listTitle }}</h1>
    <div style="margin: 0 0 20px; padding: 16px 18px; border-radius: 12px; background: #F6F5F2">
        <p style="margin: 0 0 4px; font-size: 17px; font-weight: 600">{{ $data->listTitle }}</p>
        <p style="margin: 0; font-size: 14px; color: #5E5C66">{{ $meta }}</p>
    </div>
    @if ($data->note !== null && trim($data->note) !== '')
    <p style="margin: 0 0 4px; font-size: 16px; line-height: 1.55; font-style: italic; white-space: pre-line">“{{ $data->note }}”</p>
    <p style="margin: 0 0 20px; font-size: 14px; color: #5E5C66">— {{ $data->inviterName }}</p>
    @endif
    <a href="{{ $data->listUrl }}" style="display: inline-block; margin: 0 0 20px; padding: 14px 22px; border-radius: 10px; background: #2F45C5; color: #FFFFFF; font-weight: 600; font-size: 16px; text-decoration: none">Open the list</a>
    @if ($data->inviteeIsOwner)
    <p style="margin: 0 0 12px; font-size: 15px; line-height: 1.55; color: #3E3C45">You're an owner of this list, with {{ $data->inviterName }}: add items and answer questions. What everyone else gets stays a surprise.</p>
    @else
    <p style="margin: 0 0 12px; font-size: 15px; line-height: 1.55; color: #3E3C45">Claim what you'll get so nobody doubles up, and talk it over with everyone else on the list. {{ $data->inviterName }} won't see any of it.</p>
    @endif
    <p style="margin: 0; font-size: 15px; line-height: 1.55; color: #3E3C45">You'll sign in with your family account.</p>
</td></tr>
<tr><td style="padding: 16px 8px 0; font-size: 13px; line-height: 1.6; color: #5E5C66">
    This email was sent because {{ $data->inviterName }} invited {{ $data->inviteeEmail }} to a list on {{ $appHost }}. Not expecting it? You can ignore this email, and nothing will happen.
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
