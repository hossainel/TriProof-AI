@extends('layouts.public')

@php
    $bn = app()->getLocale() === 'bn';
    $t = $bn
        ? [
            'eyebrow' => 'অ্যাপ ডাউনলোড',
            'title' => 'TriProof অ্যাপ ও ডেস্কটপ টুলস',
            'intro' =>
                'গ্রাহক যাচাইকরণ, কারখানার অপারেশনাল স্ক্যান এবং ডেস্কটপ NFC রিডার/রাইটার — একই Ed25519 ট্রাস্ট কোর দিয়ে সুরক্ষিত।',
            'version' => 'সংস্করণ',
            'download' => 'ডাউনলোড',
            'customer_title' => 'TriProof Customer App',
            'customer_body' =>
                'অতিথি হিসেবে সঙ্গে সঙ্গে স্ক্যান করুন; চাইলে অ্যাকাউন্ট খুলে মালিকানা সুরক্ষা ও পণ্যের ইতিহাস রাখুন।',
            'customer_points' => [
                'অ্যাকাউন্ট ছাড়াই তাৎক্ষণিক স্ক্যান',
                'ঐচ্ছিক নিবন্ধন ও মালিকানা সুরক্ষা',
                'অফলাইন Ed25519 যাচাই',
                'ক্লোন ও রিকল সতর্কতা',
            ],
            'universal' => 'ইউনিভার্সাল APK',
            'split' => 'স্প্লিট ABI APK',
            'factory_title' => 'TriProof Factory App',
            'factory_body' => 'কারখানার কর্মীদের জন্য বাধ্যতামূলক লগইনসহ Scope 1 QC, লেবেলিং, প্যাকিং ও পেয়ারিং ওয়ার্কফ্লো।',
            'factory_points' => [
                'বাধ্যতামূলক ফ্যাক্টরি লগইন',
                'QC / লেবেলিং / কার্টন প্যাকিং / ডিসপ্যাচ',
                'আউটার + ইনার পেয়ার যাচাই',
                'গ্রাহকের মালিকানা কখনও দাবি করে না',
            ],
            'desktop_title' => 'TriProof Desktop NFC Studio',
            'desktop_body' =>
                'NodeMCU + PN532 স্টেশনের জন্য USB সিরিয়াল বা Wi-Fi/IP ভিত্তিক রিডার ও রাইটার। লেখার পরে স্বয়ংক্রিয় রিড-ব্যাক ও Ed25519 যাচাই করে।',
            'desktop_points' => [
                'USB সিরিয়াল ও Wi-Fi/IP ট্রান্সপোর্ট',
                'TP1 পেলোড রিড/রাইট',
                'লোকাল Ed25519 যাচাই',
                'NTAG215/216 ধারণক্ষমতা পরীক্ষা',
            ],
            'steps' => 'সেটআপ ধাপ',
            'customer_steps' => [
                'APK ডাউনলোড করুন',
                'অনুমতি দিয়ে ইনস্টল করুন',
                'স্ক্যান শুরু করুন — অ্যাকাউন্ট ছাড়াই',
                'চাইলে লগইন করে পণ্য সংরক্ষণ করুন',
            ],
            'factory_steps' => [
                'APK ডাউনলোড করুন',
                'সাইট URL ও কর্মী অ্যাকাউন্ট দিন',
                'স্টেশন বেছে নিন',
                'স্ক্যান ও পেয়ারিং শুরু করুন',
            ],
            'desktop_steps' => [
                'জিপ ডাউনলোড ও আনজিপ করুন',
                'Python ৩.১১+ ও requirements ইনস্টল করুন',
                'run.py চালান',
                'USB বা IP দিয়ে সংযোগ করুন',
            ],
            'compat' => 'Android 6.0+ (API 23+) · ARM64 ও ARMv7',
            'no_file' => 'ফাইলটি এখনও সার্ভারে রাখা হয়নি—অ্যাডমিন চাইলে বাহ্যিক রিলিজ URL কনফিগার করতে পারেন।',
            'security' =>
                'সব অ্যাপ একই সর্বজনীন Ed25519 কী রিং ব্যবহার করে। ফ্যাক্টরি স্ক্যান কখনও গ্রাহকের মালিকানা বা ক্লোন ফ্ল্যাগ পরিবর্তন করে না।',
        ]
        : [
            'eyebrow' => 'APP DOWNLOADS',
            'title' => 'TriProof Apps & Desktop Tools',
            'intro' =>
                'Customer verification, factory operations, and a desktop NFC reader/writer — all built on the same Ed25519 trust core.',
            'version' => 'Version',
            'download' => 'Download',
            'customer_title' => 'TriProof Customer App',
            'customer_body' =>
                'Scan instantly as a guest, then optionally create an account to protect ownership and keep a verified product history.',
            'customer_points' => [
                'Instant guest scanning',
                'Optional registration & ownership protection',
                'Offline Ed25519 verification',
                'Clone and recall alerts',
            ],
            'universal' => 'Universal APK',
            'split' => 'Split-ABI APKs',
            'factory_title' => 'TriProof Factory App',
            'factory_body' =>
                'Scope 1 QC, labeling, packing and pairing workflows with mandatory factory worker login.',
            'factory_points' => [
                'Mandatory factory login',
                'QC / Labeling / Carton Packing / Dispatch',
                'Outer + inner pairing check',
                'Never claims customer ownership',
            ],
            'desktop_title' => 'TriProof Desktop NFC Studio',
            'desktop_body' =>
                'Read and write NFC cards on NodeMCU + PN532 stations over USB serial or Wi-Fi/IP, with automatic read-back verification after every write.',
            'desktop_points' => [
                'USB serial and Wi-Fi/IP transports',
                'TP1 payload read/write',
                'Local Ed25519 verification',
                'NTAG215/216 capacity checks',
            ],
            'steps' => 'Setup steps',
            'customer_steps' => [
                'Download the APK',
                'Allow install and open the app',
                'Start scanning — no account needed',
                'Sign in optionally to keep products',
            ],
            'factory_steps' => [
                'Download the APK',
                'Set site URL and worker account',
                'Choose your station',
                'Start scanning and pairing',
            ],
            'desktop_steps' => [
                'Download and unzip',
                'Install Python 3.11+ and requirements',
                'Run run.py',
                'Connect over USB or IP',
            ],
            'compat' => 'Android 6.0+ (API 23+) · ARM64 and ARMv7',
            'no_file' =>
                'The file is not on this server yet — an admin can point this card at an external release URL.',
            'security' =>
                'Every app uses the same universal Ed25519 key ring. Factory scans never change customer ownership or clone flags.',
        ];
@endphp

@section('title', $t['title'] . ' · ' . config('app.name'))
@section('description', $t['intro'])

@section('content')
    <section class="mx-auto max-w-5xl pb-14">
        <div class="relative overflow-hidden rounded-3xl bg-ink-950 px-6 py-10 text-white shadow-xl sm:px-10">
            <div class="pointer-events-none absolute -top-24 -right-24 h-64 w-64 rounded-full bg-sky-500/20 blur-3xl"
                aria-hidden="true"></div>
            <span
                class="inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/5 px-3 py-1 text-[11px] font-semibold tracking-[0.14em] text-sky-200 uppercase">
                <span class="h-1.5 w-1.5 rounded-full bg-brand-400"></span>
                {{ $t['eyebrow'] }}
            </span>
            <h1 class="mt-4 text-3xl font-semibold tracking-tight sm:text-4xl">{{ $t['title'] }}</h1>
            <p class="mt-3 max-w-3xl text-sm leading-7 text-white/70">{{ $t['intro'] }}</p>
        </div>

        <div class="mt-8 grid gap-5 lg:grid-cols-2">
            <article id="customer-app" class="flex flex-col rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <div class="flex items-start justify-between gap-3">
                    <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-sky-50 text-sky-700">
                        <x-icon name="shield" class="h-6 w-6" />
                    </span>
                    <span class="badge badge-success">{{ $t['version'] }} {{ $version }}</span>
                </div>
                <h2 class="mt-4 text-xl font-semibold text-ink-950">{{ $t['customer_title'] }}</h2>
                <code class="mt-1 text-[11px] text-slate-500">com.triproof.customer</code>
                <p class="mt-3 text-sm leading-6 text-slate-600">{{ $t['customer_body'] }}</p>
                <ul class="mt-4 space-y-2 text-sm text-slate-700">
                    @foreach ($t['customer_points'] as $point)
                        <li class="flex items-start gap-2">
                            <x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-brand-600" />
                            <span>{{ $point }}</span>
                        </li>
                    @endforeach
                </ul>
                <div class="mt-5 flex flex-wrap gap-2">
                    <a href="{{ $links['customer_universal'] }}" class="btn btn-primary btn-sm" download>
                        <x-icon name="download" class="h-4 w-4" /> {{ $t['universal'] }}
                    </a>
                    <a href="{{ $links['customer_arm64'] }}" class="btn btn-secondary btn-sm" download>ARM64</a>
                    <a href="{{ $links['customer_armeabi'] }}" class="btn btn-secondary btn-sm" download>ARMv7</a>
                </div>
                <p class="mt-3 text-[11px] text-slate-500">{{ $t['compat'] }}</p>
                <details class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3">
                    <summary class="cursor-pointer text-xs font-semibold text-slate-700">{{ $t['steps'] }}</summary>
                    <ol class="mt-2 list-decimal space-y-1 pl-5 text-xs text-slate-600">
                        @foreach ($t['customer_steps'] as $step)
                            <li>{{ $step }}</li>
                        @endforeach
                    </ol>
                </details>
            </article>

            <article id="factory-app" class="flex flex-col rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <div class="flex items-start justify-between gap-3">
                    <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-brand-50 text-brand-700">
                        <x-icon name="factory" class="h-6 w-6" />
                    </span>
                    <span class="badge badge-success">{{ $t['version'] }} {{ $version }}</span>
                </div>
                <h2 class="mt-4 text-xl font-semibold text-ink-950">{{ $t['factory_title'] }}</h2>
                <code class="mt-1 text-[11px] text-slate-500">com.triproof.factory</code>
                <p class="mt-3 text-sm leading-6 text-slate-600">{{ $t['factory_body'] }}</p>
                <ul class="mt-4 space-y-2 text-sm text-slate-700">
                    @foreach ($t['factory_points'] as $point)
                        <li class="flex items-start gap-2">
                            <x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-brand-600" />
                            <span>{{ $point }}</span>
                        </li>
                    @endforeach
                </ul>
                <div class="mt-5 flex flex-wrap gap-2">
                    <a href="{{ $links['factory_universal'] }}" class="btn btn-primary btn-sm" download>
                        <x-icon name="download" class="h-4 w-4" /> {{ $t['universal'] }}
                    </a>
                </div>
                <p class="mt-3 text-[11px] text-slate-500">{{ $t['compat'] }}</p>
                <details class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3">
                    <summary class="cursor-pointer text-xs font-semibold text-slate-700">{{ $t['steps'] }}</summary>
                    <ol class="mt-2 list-decimal space-y-1 pl-5 text-xs text-slate-600">
                        @foreach ($t['factory_steps'] as $step)
                            <li>{{ $step }}</li>
                        @endforeach
                    </ol>
                </details>
            </article>
        </div>

        <article id="desktop-nfc-studio" class="mt-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <div class="grid gap-6 lg:grid-cols-[1.2fr_0.8fr] lg:items-center">
                <div>
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-amber-50 text-amber-700">
                            <x-icon name="key" class="h-6 w-6" />
                        </span>
                        <span class="badge badge-warning">{{ $t['version'] }} {{ $desktopVersion }}</span>
                    </div>
                    <h2 class="mt-4 text-xl font-semibold text-ink-950">{{ $t['desktop_title'] }}</h2>
                    <p class="mt-3 text-sm leading-6 text-slate-600">{{ $t['desktop_body'] }}</p>
                    <ul class="mt-4 grid gap-2 text-sm text-slate-700 sm:grid-cols-2">
                        @foreach ($t['desktop_points'] as $point)
                            <li class="flex items-start gap-2">
                                <x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-brand-600" />
                                <span>{{ $point }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
                <div>
                    <a href="{{ $links['desktop'] }}" class="btn btn-primary w-full" download>
                        <x-icon name="download" class="h-4 w-4" /> {{ $t['download'] }}
                    </a>
                    <details class="mt-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
                        <summary class="cursor-pointer text-xs font-semibold text-slate-700">{{ $t['steps'] }}</summary>
                        <ol class="mt-2 list-decimal space-y-1 pl-5 text-xs text-slate-600">
                            @foreach ($t['desktop_steps'] as $step)
                                <li>{{ $step }}</li>
                            @endforeach
                        </ol>
                    </details>
                    @if ($releaseNotesUrl !== '')
                        <a href="{{ $releaseNotesUrl }}"
                            class="mt-3 inline-block text-xs font-semibold text-sky-700 hover:underline">
                            {{ $t['version'] }} notes
                        </a>
                    @endif
                </div>
            </div>
        </article>

        <p class="mt-6 rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs leading-6 text-slate-600">
            {{ $t['security'] }}
        </p>
    </section>
@endsection
