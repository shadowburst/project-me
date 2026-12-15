<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>Sign in · Project Me</title>
    @fonts
    @vite('resources/css/app.css')
</head>
<body class="grid min-h-dvh place-items-center font-sans">
    <form method="post" action="{{ $action }}" class="p-8 text-center">
        @csrf
        <img src="/favicon.svg" alt="" width="58" height="58" class="mx-auto mb-6">
        <h1 class="font-display text-4xl font-medium">Project Me</h1>
        <p class="my-5">Your sign-in link is ready to use.</p>
        <button class="cursor-pointer rounded-full bg-primary px-8 py-3 font-semibold text-primary-foreground hover:bg-primary/90">Sign in to Project Me</button>
    </form>
</body>
</html>
