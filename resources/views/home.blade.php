@extends('layouts.app')

@section('title', 'PC Builder – Dein PC, passend zusammengestellt')

@section('content')
    <div class="animate-fade-in-up">
        <section class="grid gap-10 border-b border-black/10 pb-10 pt-6 dark:border-white/10 sm:gap-12 sm:pb-14 sm:pt-12 lg:grid-cols-12 lg:items-center lg:gap-10 lg:pb-16">
            <div class="animate-fade-in-up lg:col-span-6">
                <p class="mb-6 text-xs font-semibold uppercase tracking-[0.18em] text-[#547a59] dark:text-[#9fc3a2]">PC Builder <span class="px-1 text-[#a4a99f]">/</span> Schweiz</p>
                <h1 class="max-w-xl text-5xl font-semibold leading-[1.02] tracking-[-0.055em] text-[#20231f] dark:text-[#f2f3ee] sm:text-6xl lg:text-[68px]">
                    Dein PC.<br>
                    <span class="text-[#547a59] dark:text-[#9fc3a2]">Dein eigener Build.</span>
                </h1>
                <p class="mt-6 max-w-md text-base leading-7 text-[#62665f] dark:text-[#b2b7ad]">
                    Wähle deine Komponenten. Wir helfen dir, sie passend zusammenzustellen.
                </p>
                <div class="mt-7 flex flex-wrap items-center gap-x-6 gap-y-3">
                    <a href="{{ route('configurator.index') }}" class="group inline-flex items-center gap-2 border-b border-[#547a59] pb-1.5 text-sm font-semibold text-[#3d6643] transition-colors hover:text-[#20231f] dark:text-[#a8d0ad] dark:hover:text-white">
                        Konfigurator öffnen
                        <svg class="h-4 w-4 transition-transform duration-200 group-hover:translate-x-1" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6"/></svg>
                    </a>
                    <a href="{{ route('catalog.index') }}" class="text-sm font-medium text-[#62665f] transition-colors hover:text-[#20231f] dark:text-[#b2b7ad] dark:hover:text-white">Zum Katalog</a>
                </div>
            </div>

            @if ($featuredBuilds->isNotEmpty())
                <section class="lg:col-span-6" aria-label="Fertige Builds aus der Community" data-build-carousel>
                    <div class="relative overflow-hidden rounded-lg bg-[#171916]">
                        @foreach ($featuredBuilds as $index => $build)
                            <figure data-carousel-slide @if ($index > 0) hidden @endif aria-hidden="{{ $index > 0 ? 'true' : 'false' }}" class="build-carousel-slide relative {{ $index === 0 ? 'is-active' : '' }}">
                                <a href="{{ route('builds.shared', $build->share_token) }}" class="group block">
                                    <img src="{{ asset('storage/'.$build->photo_path) }}" alt="Foto des Builds {{ $build->title }}" class="block aspect-[4/3] w-full object-cover transition duration-700 group-hover:scale-[1.02] sm:aspect-[5/4] lg:aspect-[4/5]">
                                    <span class="pointer-events-none absolute inset-0 bg-gradient-to-t from-black/80 via-black/5 to-transparent"></span>
                                    <figcaption class="absolute inset-x-0 bottom-0 p-5 text-white sm:p-7">
                                        <span class="text-[10px] font-medium uppercase tracking-[0.2em] text-white/70">Fertiger Build · {{ $build->user->name }}</span>
                                        <span class="mt-2 block text-xl font-semibold tracking-tight sm:text-2xl">{{ $build->title }}</span>
                                        <span class="mt-1 block text-sm text-white/75">{{ number_format($build->total_price, 2, ',', '') }} CHF · {{ $build->products_count }} Komponenten</span>
                                    </figcaption>
                                </a>
                            </figure>
                        @endforeach

                        @if ($featuredBuilds->count() > 1)
                            <div class="absolute right-4 top-4 flex items-center gap-2 sm:right-5 sm:top-5">
                                <button type="button" data-carousel-previous aria-label="Vorheriger Build" class="flex h-9 w-9 items-center justify-center rounded-full bg-black/35 text-white backdrop-blur transition hover:bg-black/60">
                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6"/></svg>
                                </button>
                                <button type="button" data-carousel-next aria-label="Nächster Build" class="flex h-9 w-9 items-center justify-center rounded-full bg-black/35 text-white backdrop-blur transition hover:bg-black/60">
                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m9 18 6-6-6-6"/></svg>
                                </button>
                            </div>
                        @endif
                    </div>

                    @if ($featuredBuilds->count() > 1)
                        <div class="mt-3 flex items-center justify-between gap-4 text-[10px] uppercase tracking-[0.15em] text-[#777c73] dark:text-[#aab0a5]">
                            <div class="flex items-center gap-2" aria-label="Build-Foto auswählen">
                                @foreach ($featuredBuilds as $index => $build)
                                    <button type="button" data-carousel-indicator aria-label="Build {{ $index + 1 }} anzeigen" aria-current="{{ $index === 0 ? 'true' : 'false' }}" class="h-1.5 w-5 rounded-full bg-[#547a59]/25 transition aria-[current=true]:bg-[#547a59] dark:bg-white/20 dark:aria-[current=true]:bg-[#9fc3a2]"></button>
                                @endforeach
                            </div>
                            <div class="flex items-center gap-3">
                                <span>Neue Ansicht alle 20 Sek.</span>
                                <button type="button" data-carousel-toggle aria-pressed="false" class="underline decoration-current/40 underline-offset-4 transition hover:text-[#547a59] dark:hover:text-[#9fc3a2]">Pausieren</button>
                            </div>
                        </div>
                    @else
                        <p class="mt-3 text-[10px] uppercase tracking-[0.15em] text-[#777c73] dark:text-[#aab0a5]">Ein Build aus der Community</p>
                    @endif
                </section>
            @else
                <div class="flex min-h-64 flex-col justify-end border-y border-black/10 py-6 dark:border-white/10 lg:col-span-6 lg:min-h-80 lg:py-8">
                    <span class="text-xs font-semibold uppercase tracking-[0.16em] text-[#547a59] dark:text-[#9fc3a2]">Community-Galerie</span>
                    <p class="mt-3 max-w-sm text-2xl font-medium leading-snug tracking-tight text-[#20231f] dark:text-[#f2f3ee]">Hier erscheinen fertige Builds mit Fotos, sobald sie öffentlich geteilt werden.</p>
                    <a href="{{ auth()->check() ? route('dashboard') : route('builds.public') }}" class="mt-5 inline-flex w-fit items-center gap-2 border-b border-[#547a59] pb-1 text-sm font-semibold text-[#3d6643] dark:text-[#a8d0ad]">{{ auth()->check() ? 'Meine Builds öffnen' : 'Builds entdecken' }} <span aria-hidden="true">↗</span></a>
                </div>
            @endif
        </section>

        <section class="grid gap-10 py-10 sm:py-14 lg:grid-cols-12 lg:gap-8">
            <div class="lg:col-span-4">
                <p class="text-xs font-semibold uppercase tracking-[0.16em] text-[#777c73] dark:text-[#92988e]">So funktioniert’s</p>
                <h2 class="mt-3 max-w-sm text-2xl font-semibold tracking-tight text-[#20231f] dark:text-[#f2f3ee] sm:text-3xl">Von der Idee zum passenden Build.</h2>
            </div>
            <ol class="lg:col-span-8">
                <li class="grid grid-cols-[2.5rem_1fr] gap-4 border-t border-black/10 py-5 dark:border-white/10 sm:grid-cols-[3rem_1fr] sm:gap-6">
                    <span class="font-mono text-sm text-[#547a59] dark:text-[#9fc3a2]">01</span>
                    <div><h3 class="font-semibold text-[#20231f] dark:text-[#f2f3ee]">Komponenten auswählen</h3><p class="mt-1 text-sm leading-6 text-[#72766e] dark:text-[#aab0a5]">Finde CPU, Grafikkarte, Speicher und die restlichen Teile im Katalog.</p></div>
                </li>
                <li class="grid grid-cols-[2.5rem_1fr] gap-4 border-t border-black/10 py-5 dark:border-white/10 sm:grid-cols-[3rem_1fr] sm:gap-6">
                    <span class="font-mono text-sm text-[#547a59] dark:text-[#9fc3a2]">02</span>
                    <div><h3 class="font-semibold text-[#20231f] dark:text-[#f2f3ee]">Kompatibilität prüfen</h3><p class="mt-1 text-sm leading-6 text-[#72766e] dark:text-[#aab0a5]">Der Konfigurator weist auf wichtige Passform- und Leistungsfragen hin.</p></div>
                </li>
                <li class="grid grid-cols-[2.5rem_1fr] gap-4 border-y border-black/10 py-5 dark:border-white/10 sm:grid-cols-[3rem_1fr] sm:gap-6">
                    <span class="font-mono text-sm text-[#547a59] dark:text-[#9fc3a2]">03</span>
                    <div><h3 class="font-semibold text-[#20231f] dark:text-[#f2f3ee]">Build speichern oder teilen</h3><p class="mt-1 text-sm leading-6 text-[#72766e] dark:text-[#aab0a5]">Melde dich an, um deine Konfiguration aufzubewahren und weiterzugeben.</p></div>
                </li>
            </ol>
        </section>
    </div>
@endsection
