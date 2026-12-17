<?php

use App\Enums\Role;
use App\Models\Clinic;
use App\Models\User;
use App\Support\Accounts;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

// Clinic admin: the clinic's patient accounts, unfinished registrations, lock / unlock, resend verification (PRD 12 U2).
new class extends Component {
    use WithPagination;

    public const PER_PAGE = 25;

    #[Url(except: '')]
    public string $search = '';

    /** '' (all), unfinished (email not confirmed or profile not finished), deactivated */
    #[Url(except: '')]
    public string $status = '';

    public function mount(): void
    {
        Gate::authorize('manage', $this->clinic);
    }

    #[Computed]
    public function clinic(): Clinic
    {
        return auth()->user()->clinic ?? abort(403);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function deactivate(int $userId): void
    {
        Accounts::deactivate(auth()->user(), $this->target($userId));

        $this->dispatch('toast', message: 'Akun pasien dinonaktifkan.', type: 'success');
    }

    public function reactivate(int $userId): void
    {
        Accounts::reactivate(auth()->user(), $this->target($userId));

        $this->dispatch('toast', message: 'Akun pasien diaktifkan kembali.', type: 'success');
    }

    public function resendVerification(int $userId): void
    {
        $error = Accounts::resendVerification(auth()->user(), $this->target($userId));

        $this->dispatch('toast', message: $error ?? 'Email verifikasi dikirim ulang.', type: $error ? 'error' : 'success');
    }

    /** Any user id from the browser; UserPolicy decides (403 for another clinic). */
    private function target(int $id): User
    {
        return User::query()->findOrFail($id);
    }

    public function with(): array
    {
        $term = trim($this->search);
        $finished = fn ($p) => $p->withoutGlobalScopes()->whereNotNull('profile_completed_at');

        $patients = User::query()
            ->where('role', Role::Patient)
            ->where('clinic_id', $this->clinic->id)
            ->with(['patient' => fn ($q) => $q->withoutGlobalScopes()->with('therapist:id,name')])
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%$term%")->orWhere('email', 'like', "%$term%")))
            ->when($this->status === 'unfinished', fn ($q) => $q->where(fn ($q) => $q->whereNull('email_verified_at')->orWhereDoesntHave('patient', $finished)))
            ->when($this->status === 'deactivated', fn ($q) => $q->whereNotNull('deactivated_at'))
            ->latest()
            ->paginate(self::PER_PAGE);

        $all = User::query()->where('role', Role::Patient)->where('clinic_id', $this->clinic->id);

        return [
            'patients' => $patients,
            'unfinishedCount' => (clone $all)->whereNull('deactivated_at')
                ->where(fn ($q) => $q->whereNull('email_verified_at')->orWhereDoesntHave('patient', $finished))->count(),
        ];
    }
}; ?>

<div class="space-y-6">
    <x-page-header title="Akun pasien" :subtitle="'Akun pasien '.$this->clinic->name.': pendaftaran, verifikasi email dan status akun.'" />

    @if ($unfinishedCount > 0)
        <x-ui.alert>
            {{ $unfinishedCount }} pasien belum selesai mendaftar (email belum dikonfirmasi atau profil belum diisi).
            <button type="button" class="underline" wire:click="$set('status', 'unfinished')">Tampilkan</button>
        </x-ui.alert>
    @endif

    <x-panel>
        <div class="grid gap-3 md:grid-cols-3">
            <x-ui.input label="Cari" wire:model.live.debounce.400ms="search" placeholder="Nama atau email" />
            <x-ui.select label="Status" wire:model.live="status">
                <option value="">Semua</option>
                <option value="unfinished">Belum selesai daftar</option>
                <option value="deactivated">Nonaktif</option>
            </x-ui.select>
        </div>
    </x-panel>

    <x-panel>
        <x-ui.table>
            <x-ui.table.header>
                <x-ui.table.row>
                    <x-ui.table.head>Nama</x-ui.table.head>
                    <x-ui.table.head>Terdaftar</x-ui.table.head>
                    <x-ui.table.head>Pendaftaran</x-ui.table.head>
                    <x-ui.table.head>Fisioterapis</x-ui.table.head>
                    <x-ui.table.head>Status</x-ui.table.head>
                    <x-ui.table.head></x-ui.table.head>
                </x-ui.table.row>
            </x-ui.table.header>
            <x-ui.table.body>
                @forelse ($patients as $user)
                    <x-ui.table.row wire:key="p-{{ $user->id }}">
                        <x-ui.table.cell>
                            <p class="font-medium">{{ $user->name }}</p>
                            <p class="text-xs text-muted-foreground">{{ $user->email }}</p>
                        </x-ui.table.cell>
                        <x-ui.table.cell class="text-xs">{{ $user->created_at?->translatedFormat('d M Y') }}</x-ui.table.cell>
                        <x-ui.table.cell class="text-xs">
                            <p>{{ $user->hasVerifiedEmail() ? 'Email terkonfirmasi' : 'Email belum dikonfirmasi' }}</p>
                            <p class="text-muted-foreground">{{ $user->patient?->isProfileComplete() ? 'Profil lengkap' : 'Profil belum diisi' }}</p>
                        </x-ui.table.cell>
                        <x-ui.table.cell>{{ $user->patient?->therapist?->name ?? 'Belum ditugaskan' }}</x-ui.table.cell>
                        <x-ui.table.cell>
                            <x-ui.badge :variant="$user->isDeactivated() ? 'destructive' : 'secondary'">{{ $user->isDeactivated() ? 'Nonaktif' : 'Aktif' }}</x-ui.badge>
                        </x-ui.table.cell>
                        <x-ui.table.cell>
                            <div class="flex flex-wrap justify-end gap-1">
                                @can('resendVerification', $user)
                                    <x-ui.button size="sm" variant="ghost" wire:click="resendVerification({{ $user->id }})">Kirim ulang verifikasi</x-ui.button>
                                @endcan
                                @can('deactivate', $user)
                                    <x-ui.button size="sm" variant="outline" wire:click="deactivate({{ $user->id }})"
                                                 wire:confirm="Nonaktifkan akun {{ $user->name }}? Pasien tidak bisa masuk sampai akun diaktifkan kembali. Data tidak dihapus.">Nonaktifkan</x-ui.button>
                                @endcan
                                @can('reactivate', $user)
                                    <x-ui.button size="sm" variant="outline" wire:click="reactivate({{ $user->id }})">Aktifkan kembali</x-ui.button>
                                @endcan
                            </div>
                        </x-ui.table.cell>
                    </x-ui.table.row>
                @empty
                    <x-ui.table.row>
                        <x-ui.table.cell colspan="6" class="text-center text-sm text-muted-foreground">Tidak ada akun pasien yang cocok.</x-ui.table.cell>
                    </x-ui.table.row>
                @endforelse
            </x-ui.table.body>
        </x-ui.table>

        <div class="mt-4">{{ $patients->links() }}</div>
    </x-panel>
</div>
