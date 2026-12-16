{{-- Public help page /bantuan (PRD 11 E9). Support contact from .env; no login, no database. --}}
@php($email = \App\Support\Help::email())
@php($whatsapp = \App\Support\Help::whatsapp())
@php($feedback = \App\Support\Help::feedbackUrl())
<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Bantuan · TeleFisioRehab</title>

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|plus-jakarta-sans:500,600,700,800&display=swap" rel="stylesheet" />

        @vite(['resources/css/app.css'])
    </head>
    <body class="min-h-screen bg-background font-sans text-foreground antialiased">
    <x-pilot-ribbon />
        <header class="border-b border-border px-4 py-4 md:px-8">
            <a href="{{ url('/') }}" class="font-display font-bold text-primary">TeleFisioRehab</a>
        </header>

        <main class="mx-auto max-w-2xl space-y-6 px-4 py-8 md:py-12">
            <h1 class="font-display text-2xl font-bold md:text-3xl">Bantuan</h1>

            <div role="alert" class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-900">
                <p class="font-semibold">Bukan untuk keadaan darurat: hubungi 112 atau 119.</p>
                <p class="mt-1">TeleFisioRehab dan tim dukungan tidak memantau pesan setiap saat dan tidak memberikan diagnosis.</p>
            </div>

            <section class="space-y-3 rounded-xl border border-border bg-card p-5">
                <h2 class="font-display text-lg font-semibold">Hubungi tim dukungan</h2>

                @if ($email || $whatsapp)
                    <ul class="space-y-2 text-sm">
                        @if ($email)
                            <li>Email: <a href="mailto:{{ $email }}" class="font-medium text-primary underline underline-offset-2">{{ $email }}</a></li>
                        @endif
                        @if ($whatsapp)
                            <li>WhatsApp: <a href="{{ \App\Support\Help::whatsappUrl() }}" class="font-medium text-primary underline underline-offset-2" rel="noopener" target="_blank">+{{ $whatsapp }}</a></li>
                        @endif
                        <li>Jam layanan: {{ \App\Support\Help::hours() }}</li>
                    </ul>
                @else
                    <p class="text-sm text-muted-foreground">Kontak dukungan belum diatur. Silakan hubungi klinik Anda.</p>
                @endif
            </section>

            <section class="space-y-2 rounded-xl border border-border bg-card p-5 text-sm">
                <h2 class="font-display text-lg font-semibold">Agar kami cepat membantu</h2>
                <ul class="list-disc space-y-1 pl-5">
                    <li>Sebutkan halaman yang Anda buka dan apa yang terjadi.</li>
                    <li>Tangkapan layar sangat membantu.</li>
                    <li><strong>Jangan kirim keluhan atau data kesehatan</strong> lewat email atau WhatsApp. Data itu cukup diisi di aplikasi.</li>
                    <li>Untuk pertanyaan tentang latihan atau kondisi Anda, hubungi fisioterapis atau klinik Anda.</li>
                </ul>
            </section>

            <nav class="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                @if ($feedback)
                    <a href="{{ $feedback }}" class="text-primary underline underline-offset-2">Kirim masukan</a>
                @endif
                <a href="{{ route('legal.privacy') }}" class="text-primary underline underline-offset-2">Kebijakan Privasi</a>
                <a href="{{ route('legal.terms') }}" class="text-primary underline underline-offset-2">Syarat Penggunaan</a>
                <a href="{{ url('/') }}" class="text-primary underline underline-offset-2">Beranda</a>
            </nav>
        </main>
    </body>
</html>
