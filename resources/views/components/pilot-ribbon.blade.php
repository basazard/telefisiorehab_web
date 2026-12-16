{{--
    PRD 11 E9: a slim ribbon at the top of every page. Staging: red "STAGING" (always first). PILOT_MODE=true: "Uji coba
    (pilot)" with links to help and feedback. Otherwise nothing. Reads no database (App\Support\Help).
--}}
@php($ribbon = \App\Support\Help::ribbon())

@if ($ribbon === 'staging')
    <div role="note" data-ribbon="staging" class="bg-red-600 px-4 py-1.5 text-center text-xs font-semibold text-white">
        STAGING: data uji coba, bukan pasien sungguhan
        <a href="{{ route('help') }}" class="ml-2 underline underline-offset-2">Bantuan</a>
    </div>
@elseif ($ribbon === 'pilot')
    @php($feedback = \App\Support\Help::feedbackUrl())
    <div role="note" data-ribbon="pilot" class="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 bg-primary px-4 py-1.5 text-center text-xs text-primary-foreground">
        <span class="font-semibold">Uji coba (pilot)</span>
        <a href="{{ route('help') }}" class="underline underline-offset-2">Bantuan</a>
        @if ($feedback)
            <a href="{{ $feedback }}" class="underline underline-offset-2">Kirim masukan</a>
        @endif
    </div>
@endif
