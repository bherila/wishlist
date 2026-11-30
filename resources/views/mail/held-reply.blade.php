<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title>Confirm your reply</title>
</head>
<body style="margin: 0; padding: 0; background: #ECEBE7; font-family: Inter, system-ui, -apple-system, 'Segoe UI', sans-serif; color: #1D1C21">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background: #ECEBE7">
<tr><td align="center" style="padding: 24px 16px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width: 600px">
<tr><td style="background: #FFFFFF; border-radius: 14px; padding: 32px">
    <p style="margin: 0 0 20px; font-family: 'Bricolage Grotesque', Inter, sans-serif; font-size: 18px; font-weight: 700; color: #2F45C5">{{ $appName }}</p>
    <h1 style="margin: 0 0 16px; font-family: 'Bricolage Grotesque', Inter, sans-serif; font-size: 24px; line-height: 1.25; font-weight: 600">Did you send this reply?</h1>
    <p style="margin: 0 0 16px; font-size: 16px; line-height: 1.55">A reply about <strong>{{ $data->itemName }}</strong> on {{ $data->listTitle }} was sent with your personal reply address, but from {{ $data->fromAddress }}. We haven't posted it.</p>
    <p style="margin: 0 0 20px; font-size: 16px; line-height: 1.55">If it was you, open it to read it and post it. If it wasn't, ignore this email and it will never be posted.</p>
    <a href="{{ $data->confirmUrl }}" style="display: inline-block; margin: 0 0 20px; padding: 14px 22px; border-radius: 10px; background: #2F45C5; color: #FFFFFF; font-weight: 600; font-size: 16px; text-decoration: none">Review the reply</a>
    <p style="margin: 0; font-size: 14px; color: #5E5C66">The link works until {{ $data->expiresLabel }}.</p>
</td></tr>
<tr><td style="padding: 16px 8px 0; font-size: 13px; line-height: 1.6; color: #5E5C66">
    Sent to {{ $data->recipientEmail }}, the address on your account, because only you can post with your reply address.
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
