<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-bg text-fg antialiased">
        <header class="border-b border-line">
            <div class="mx-auto flex max-w-xl items-center justify-between px-4 py-4">
                <a href="{{ route('home') }}" class="flex items-center gap-2 font-semibold tracking-tight">
                    <span class="flex size-8 items-center justify-center rounded-md bg-lime text-lime-ink">
                        <x-app-logo-icon class="size-5 fill-current" />
                    </span>
                    {{ config('app.name') }}
                </a>
                <div class="flex items-center gap-4">
                    <button type="button" data-install-app hidden class="rounded-lg border border-line px-3 py-1.5 text-xs text-fg hover:border-lime">Instalar app</button>
                    <a href="{{ route('login') }}" class="text-xs text-muted hover:text-fg">Personal</a>
                </div>
            </div>
        </header>
        <main class="mx-auto w-full max-w-xl px-4 py-6">
            {{ $slot }}
        </main>
        @fluxScripts
    </body>
</html>
