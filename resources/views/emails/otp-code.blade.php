@if ($language === 'ha')
Dreama — Lambar tabbatarwa

Lambar tabbatarwar ku ita ce: {{ $code }}

Wannan lamba za ta kare bayan mintuna {{ $expiresMinutes }}. Kada ku raba wannan lamba da kowa.
Idan ba ku nemi wannan lamba ba, za ku iya watsi da wannan saƙon.
@else
Dreama — Verification code

Your one-time verification code is: {{ $code }}

This code expires in {{ $expiresMinutes }} minutes. Do not share it with anyone.
If you did not request this code, you can safely ignore this email.
@endif
