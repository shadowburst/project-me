<!DOCTYPE html>
<html lang="en">
<body style="font-family: sans-serif;">
    @if ($projectName !== null)
        <p>{{ $inviterName ?? 'A project owner' }} invited you to edit <strong>{{ $projectName }}</strong>.</p>
    @else
        <p>Use this link to sign in to Project Me.</p>
    @endif

    <p><a href="{{ $url }}">Sign in</a></p>

    <p>You can use this link one time only. It expires soon. If you did not request it, ignore this email.</p>
</body>
</html>
