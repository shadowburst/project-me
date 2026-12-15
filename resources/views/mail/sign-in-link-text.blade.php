@if ($projectName !== null)
{{ $inviterName ?? 'A project owner' }} invited you to edit {{ $projectName }}.
@else
Use this link to sign in to Project Me.
@endif

{!! $url !!}

You can use this link one time only. It expires soon. If you did not request it, ignore this email.
