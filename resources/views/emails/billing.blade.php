{{-- An e-mail from billing: $heading, $lines, and a button ($actionUrl, $actionText) when there is something to open. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f5f7;font-family:Arial,Helvetica,sans-serif;color:#222222;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7;padding:24px 0;">
        <tr>
            <td align="center">
                <table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:8px;">
                    <tr>
                        <td style="padding:24px 28px 8px 28px;font-size:13px;color:#777777;">{{ config('billing.from_name') }}</td>
                    </tr>
                    <tr>
                        <td style="padding:0 28px 8px 28px;font-size:20px;font-weight:bold;line-height:1.3;">{{ $heading }}</td>
                    </tr>
                    @foreach($lines as $line)
                    <tr>
                        <td style="padding:6px 28px;font-size:15px;line-height:1.5;">{{ $line }}</td>
                    </tr>
                    @endforeach
                    @if(!empty($actionUrl))
                    <tr>
                        <td style="padding:18px 28px 8px 28px;">
                            <a href="{{ $actionUrl }}" style="display:inline-block;background:#c90016;color:#ffffff;text-decoration:none;font-size:15px;font-weight:bold;padding:11px 20px;border-radius:6px;">{{ $actionText ?? 'Open billing' }}</a>
                        </td>
                    </tr>
                    @endif
                    <tr>
                        <td style="padding:18px 28px 24px 28px;font-size:12px;line-height:1.5;color:#777777;">Times are New York time. Questions about this e-mail: reply to it, or contact {{ \App\Support\Branding::supportContact() }}.</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
