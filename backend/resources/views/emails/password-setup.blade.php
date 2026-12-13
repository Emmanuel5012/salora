Hello {{ $name }},

@if ($purpose === 'invite')
You have been invited to Salora{{ $organization ? ' ('.$organization.')' : '' }}. To set your password, open the Salora staff app, choose "Forgot password?" and then "I have a code", and enter this email address and the code below.
@else
Someone asked to reset the password for this Salora account. To choose a new password, open the Salora staff app, choose "Forgot password?" and then "I have a code", and enter this email address and the code below.
@endif

Your code: {{ $code }}

The code works once and expires in {{ $validMinutes >= 120 ? intdiv($validMinutes, 60).' hours' : $validMinutes.' minutes' }}. Anyone who has it can set the password, so do not share it.

@if ($purpose !== 'invite')
If you did not ask for this, you can ignore this message: your password has not changed.
@endif
