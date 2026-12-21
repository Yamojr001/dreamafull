<!doctype html>
<html lang="{{ $language === 'ha' ? 'ha' : 'en' }}">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>{{ $language === 'ha' ? 'Lambar tabbatarwa ta Dreama' : 'Dreama verification code' }}</title>
</head>
<body style="margin:0;padding:24px;background:#F6F7F9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#12233A;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:520px;margin:0 auto;background:#FFFFFF;border:1px solid #D9DDE5;border-radius:8px;overflow:hidden;">
    <tr>
      <td style="background:#12233A;color:#FFFFFF;padding:20px 24px;">
        <div style="font-size:20px;font-weight:700;letter-spacing:-0.01em;">Dreama</div>
        <div style="font-size:13px;color:#CBD5E1;margin-top:4px;">
          {{ $language === 'ha' ? 'Tantance haɗarin cutar siga · SIFI mHealth Limited' : 'Diabetes risk screening · SIFI mHealth Limited' }}
        </div>
      </td>
    </tr>
    <tr>
      <td style="padding:28px 24px;">
        @if ($language === 'ha')
          <h1 style="margin:0 0 10px;font-size:20px;color:#12233A;">Lambar tabbatarwar ku</h1>
          <p style="margin:0 0 20px;font-size:15px;line-height:1.5;color:#5B6677;">
            Yi amfani da wannan lambar sau ɗaya mai lambobi 6 domin kammala shiga asusun ku na Dreama:
          </p>
        @else
          <h1 style="margin:0 0 10px;font-size:20px;color:#12233A;">Your verification code</h1>
          <p style="margin:0 0 20px;font-size:15px;line-height:1.5;color:#5B6677;">
            Use this one-time 6-digit code to finish signing in to your Dreama account:
          </p>
        @endif

        <div style="background:#F1EFFF;border:1px solid #3B3FBF;border-radius:6px;padding:18px;text-align:center;margin:0 0 20px;">
          <span style="font-size:32px;font-weight:700;letter-spacing:0.25em;color:#12233A;font-family:monospace;">{{ $code }}</span>
        </div>

        @if ($language === 'ha')
          <p style="margin:0 0 8px;font-size:14px;line-height:1.5;color:#5B6677;">
            Wannan lamba za ta kare bayan mintuna <strong>{{ $expiresMinutes }}</strong>. Kada ku raba wannan lamba da kowa.
          </p>
          <p style="margin:0;font-size:13px;color:#7B8597;">
            Idan ba ku nemi wannan lamba ba, za ku iya watsi da wannan saƙon lafiya.
          </p>
        @else
          <p style="margin:0 0 8px;font-size:14px;line-height:1.5;color:#5B6677;">
            This code expires in <strong>{{ $expiresMinutes }} minutes</strong>. Never share it with anyone.
          </p>
          <p style="margin:0;font-size:13px;color:#7B8597;">
            If you did not request this code, you can safely ignore this email.
          </p>
        @endif
      </td>
    </tr>
  </table>
</body>
</html>
