<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title>{{ $data->itemName }}</title>
</head>
<body style="margin: 0; padding: 0; background: #ECEBE7; font-family: Inter, system-ui, -apple-system, 'Segoe UI', sans-serif; color: #1D1C21">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background: #ECEBE7">
<tr><td align="center" style="padding: 24px 16px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width: 600px">
<tr><td style="background: #FFFFFF; border-radius: 14px; padding: 32px 32px 28px">
    @if ($replyHint)
    <p style="margin: 0 0 20px; padding: 10px 14px; border-radius: 10px; background: #F6F5F2; font-size: 14px; line-height: 1.5; color: #3E3C45"><strong>Reply to this email</strong> to post in the conversation. {{ $replyHint }}</p>
    @endif
    <p style="margin: 0 0 6px; font-size: 14px; color: #5E5C66">{{ $data->listTitle }}</p>
    <h1 style="margin: 0 0 6px; font-family: 'Bricolage Grotesque', Inter, sans-serif; font-size: 24px; line-height: 1.25; font-weight: 600">{{ $data->itemName }}</h1>
    @php($detail = implode(' · ', array_filter([$data->itemDetail, $guestOnlyDetail])))
    @if ($detail !== '')
    <p style="margin: 0 0 20px; font-size: 14px; color: #5E5C66">{{ $detail }}</p>
    @endif
    <table role="presentation" cellpadding="0" cellspacing="0" style="margin: 0 0 20px">
    <tr>
        <td valign="top" style="padding-right: 12px">
            <div aria-hidden="true" style="width: 36px; height: 36px; line-height: 36px; border-radius: 50%; background: #E6E2F5; color: #46337F; text-align: center; font-size: 13px; font-weight: 600">{{ $initials }}</div>
        </td>
        <td valign="top">
            <p style="margin: 0 0 4px; font-size: 15px"><strong>{{ $data->authorName }}</strong> <span style="color: #5E5C66">· {{ $data->postedAt->format('M j, g:i A') }}</span></p>
            <p style="margin: 0; font-size: 16px; line-height: 1.55; white-space: pre-line">{{ $data->body }}</p>
        </td>
    </tr>
    </table>
    @if ($earlier !== [])
    <div style="padding-top: 14px; border-top: 1px solid #E3E1DB; margin: 0 0 20px">
        <p style="margin: 0 0 10px; font-size: 13px; font-weight: 600; color: #5E5C66; text-transform: uppercase; letter-spacing: 0.04em">Earlier</p>
        @foreach ($earlier as $message)
        <p style="margin: 0 0 8px; font-size: 14px; line-height: 1.55; color: #3E3C45; white-space: pre-line"><strong>{{ $message->authorName }}:</strong> {{ \Illuminate\Support\Str::limit($message->body, 400) }}</p>
        @endforeach
    </div>
    @endif
    <a href="{{ $data->conversationUrl }}" style="display: inline-block; padding: 14px 22px; border-radius: 10px; background: #2F45C5; color: #FFFFFF; font-weight: 600; font-size: 16px; text-decoration: none">Open the conversation</a>
</td></tr>
<tr><td style="padding: 16px 8px 0; font-size: 13px; line-height: 1.6; color: #5E5C66">
    You get emails about this item on {{ $data->ownerName }}'s list. <a href="{{ $recipient->unsubscribeUrl }}" style="color: #2F45C5">Stop emails for this item</a> · <a href="{{ $data->settingsUrl }}" style="color: #2F45C5">Email settings</a>
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
