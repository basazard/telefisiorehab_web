{{--
    Converted from DashboardShell.tsx
    Props: role (label), userName, nav = [['label','route','icon'], ...]
    The legacy "Switch role" demo box is intentionally dropped: roles are real accounts now.
--}}
@props(['role', 'userName', 'nav' => []])

<div x-data="{ menu: false }" class="min-h-screen flex w-full bg-background">
    <aside class="hidden md:flex w-64 shrink-0 flex-col border-r border-sidebar-border bg-sidebar">
        <div class="px-6 py-6 flex items-center gap-2">
            <div class="size-9 rounded-xl bg-[image:var(--gradient-hero)] grid place-items-center text-primary-foreground">
                <x-lucide-activity class="size-5" />
            </div>
            <div>
                <p class="font-display font-bold text-sidebar-foreground leading-tight">TeleFisioRehab</p>
                <p class="text-[11px] text-muted-foreground">Home Rehab Platform</p>
            </div>
        </div>

        <div class="px-3 mt-2">
            <p class="px-3 text-[11px] uppercase tracking-wider text-muted-foreground mb-2">{{ $role }} Menu</p>
            <nav class="flex flex-col gap-1">
                @foreach ($nav as $item)
                    @php $active = request()->routeIs($item['route']); @endphp
                    <a href="{{ route($item['route']) }}" wire:navigate
                       @class([
                           'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors',
                           'bg-sidebar-primary text-sidebar-primary-foreground shadow-[var(--shadow-soft)]' => $active,
                           'text-sidebar-foreground hover:bg-sidebar-accent' => ! $active,
                       ])>
                        <x-dynamic-component :component="'lucide-'.$item['icon']" class="size-4" />
                        {{ $item['label'] }}
                    </a>
                @endforeach
            </nav>
        </div>

        <div class="mt-auto space-y-1 border-t border-sidebar-border p-3">
            <a href="{{ route('profile') }}" wire:navigate
               @class([
                   'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors',
                   'bg-sidebar-primary text-sidebar-primary-foreground' => request()->routeIs('profile'),
                   'text-muted-foreground hover:bg-sidebar-accent hover:text-foreground' => ! request()->routeIs('profile'),
               ])>
                <x-lucide-user-round class="size-4" /> Profil akun
            </a>
            <livewire:layout.logout-button />
        </div>
    </aside>

    <div class="flex-1 flex flex-col min-w-0">
        <header class="h-16 px-4 md:px-8 border-b border-border bg-card/60 backdrop-blur flex items-center justify-between sticky top-0 z-10">
            <button type="button" x-on:click="menu = ! menu" aria-label="Menu"
                    class="mr-3 grid size-10 place-items-center rounded-lg bg-muted hover:bg-secondary md:hidden">
                <x-lucide-menu x-show="! menu" class="size-5" />
                <x-lucide-x x-show="menu" x-cloak class="size-5" />
            </button>
            <div class="flex items-center gap-3 flex-1 max-w-md">
                <div class="relative flex-1">
                    <x-lucide-search class="size-4 absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                    <input placeholder="Search exercises, patients…"
                           class="w-full h-10 pl-9 pr-3 rounded-lg bg-muted text-sm outline-none focus:ring-2 focus:ring-ring" />
                </div>
            </div>
            <div class="flex items-center gap-3">
                <button type="button" class="size-10 rounded-lg grid place-items-center bg-muted hover:bg-secondary transition-colors relative">
                    <x-lucide-bell class="size-4" />
                    <span class="absolute top-2 right-2 size-2 rounded-full bg-accent"></span>
                </button>
                <div class="flex items-center gap-2 pl-2 border-l">
                    <div class="size-9 rounded-full bg-[image:var(--gradient-hero)] grid place-items-center text-primary-foreground text-sm font-semibold">
                        {{ mb_substr($userName, 0, 1) }}
                    </div>
                    <div class="hidden sm:block">
                        <p class="text-sm font-semibold leading-tight">{{ $userName }}</p>
                        <p class="text-[11px] text-muted-foreground">{{ $role }}</p>
                    </div>
                </div>
            </div>
        </header>

        <nav x-show="menu" x-cloak x-transition class="space-y-1 border-b border-border bg-card p-3 md:hidden" aria-label="Menu">
            @foreach ($nav as $item)
                <a href="{{ route($item['route']) }}" wire:navigate
                   @class([
                       'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium',
                       'bg-primary text-primary-foreground' => request()->routeIs($item['route']),
                       'hover:bg-secondary' => ! request()->routeIs($item['route']),
                   ])>
                    <x-dynamic-component :component="'lucide-'.$item['icon']" class="size-4" />
                    {{ $item['label'] }}
                </a>
            @endforeach
            <a href="{{ route('profile') }}" wire:navigate class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium hover:bg-secondary">
                <x-lucide-user-round class="size-4" /> Profil akun
            </a>
            <livewire:layout.logout-button />
        </nav>

        <main class="flex-1 p-4 md:p-8">{{ $slot }}</main>

        {{-- the clinical rule set in use (PRD 10 W5) and the deployed revision (PRD 11 E6), for staff only --}}
        @if (auth()->user() && auth()->user()->role !== \App\Enums\Role::Patient)
            <footer class="border-t border-border px-4 py-3 text-[11px] text-muted-foreground md:px-8">
                Aturan klinis {{ config('clinical.version') }} · v{{ \App\Support\Revision::current() }}
            </footer>
        @endif
    </div>
</div>
