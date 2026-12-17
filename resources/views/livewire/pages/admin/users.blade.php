<?php

use App\Enums\Role;
use App\Models\Clinic;
use App\Models\User;
use App\Support\Accounts;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

// Platform admin: every account, search and filters, lock / unlock, resend emails (PRD 12 U1).
new class extends Component {
    use WithPagination;

    public const PER_PAGE = 25;

    public const ROLE_LABELS = [
        'patient' => 'Pasien',
        'therapist' => 'Fisioterapis',
        'clinic_admin' => 'Admin klinik',
        'platform_admin' => 'Admin platform',
    ];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $role = '';

    #[Url(except: '')]
    public string $clinic = '';

    /** '' (all), active, deactivated, unfinished (email not confirmed or patient profile not finished) */
    #[Url(except: '')]
    public string $status = '';

    public function mount(): void
    {
        Gate::authorize('create', Clinic::class);      // platform admin only
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'role', 'clinic', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function deactivate(int $userId): void
    {
        $user = $this->target($userId);
        $released = Accounts::deactivate(auth()->user(), $user);

        $this->dispatch('toast', message: $user->name.' dinonaktifkan.'.($released ? ' '.$released.' pasien dilepas (belum ditugaskan).' : ''), type: 'success');
    }

    public function reactivate(int $userId): void
    {
        Accounts::reactivate(auth()->user(), $this->target($userId));

        $this->dispatch('toast', message: 'Akun diaktifkan kembali.', type: 'success');
    }

    public function sendLink(int $userId): void
    {
        $mailed = Accounts::sendSetPasswordLink(auth()->user(), $this->target($userId));

        $this->dispatch('toast', message: $mailed ? 'Email untuk mengatur kata sandi sudah dikirim.' : 'Email gagal dikirim. Periksa pengaturan email, lalu coba lagi.', type: $mailed ? 'success' : 'error');
    }

    public function resendVerification(int $userId): void
    {
        $error = Accounts::resendVerification(auth()->user(), $this->target($userId));

        $this->dispatch('toast', message: $error ?? 'Email verifikasi dikirim ulang.', type: $error ? 'error' : 'success');
    }

    private function target(int $id): User
    {
        return User::query()->findOrFail($id);
    }

    public function with(): array
    {
        $term = trim($this->search);

        $users = User::query()
            ->with(['clinic:id,name,status', 'patient' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'user_id', 'profile_completed_at')])
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%$term%")->orWhere('email', 'like', "%$term%")))
            ->when($this->role !== '', fn ($q) => $q->where('role', $this->role))
            ->when($this->clinic === 'none', fn ($q) => $q->whereNull('clinic_id'))
            ->when(ctype_digit($this->clinic), fn ($q) => $q->where('clinic_id', (int) $this->clinic))
            ->when($this->status === 'active', fn ($q) => $q->whereNull('deactivated_at'))
            ->when($this->status === 'deactivated', fn ($q) => $q->whereNotNull('deactivated_at'))
            ->when($this->status === 'unfinished', fn ($q) => $q->where(fn ($q) => $q->whereNull('email_verified_at')
                ->orWhere(fn ($q) => $q->where('role', Role::Patient)
                    ->whereDoesntHave('patient', fn ($p) => $p->withoutGlobalScopes()->whereNotNull('profile_completed_at')))))
            ->orderBy('name')
            ->paginate(self::PER_PAGE);

        return [
            'users' => $users,
            'roleLabels' => self::ROLE_LABELS,
            'clinics' => Clinic::query()->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<div class="space-y-6">
    <x-page-header title="Pengguna" subtitle="Semua akun: pasien, fisioterapis, admin klinik dan admin platform." />

    <x-panel>
        <div class="grid gap-3 md:grid-cols-4">
            <x-ui.input label="Cari" wire:model.live.debounce.400ms="search" placeholder="Nama atau email" />
            <x-ui.select label="Peran" wire:model.live="role">
                <option value="">Semua peran</option>
                @foreach ($roleLabels as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </x-ui.select>
            <x-ui.select label="Klinik" wire:model.live="clinic">
                <option value="">Semua klinik</option>
                <option value="none">Tanpa klinik</option>
                @foreach ($clinics as $c)
                    <option value="{{ $c->id }}">{{ $c->name }}</option>
                @endforeach
            </x-ui.select>
            <x-ui.select label="Status" wire:model.live="status">
                <option value="">Semua</option>
                <option value="active">Aktif</option>
                <option value="deactivated">Nonaktif</option>
                <option value="unfinished">Belum selesai daftar</option>
            </x-ui.select>
        </div>
    </x-panel>

    <x-panel>
        <x-ui.table>
            <x-ui.table.header>
                <x-ui.table.row>
                    <x-ui.table.head>Nama</x-ui.table.head>
                    <x-ui.table.head>Peran</x-ui.table.head>
                    <x-ui.table.head>Klinik</x-ui.table.head>
                    <x-ui.table.head>Pendaftaran</x-ui.table.head>
                    <x-ui.table.head>Status</x-ui.table.head>
                    <x-ui.table.head></x-ui.table.head>
                </x-ui.table.row>
            </x-ui.table.header>
            <x-ui.table.body>
                @forelse ($users as $user)
                    <x-ui.table.row wire:key="u-{{ $user->id }}">
                        <x-ui.table.cell>
                            <p class="font-medium">{{ $user->name }}@if ($user->id === auth()->id()) <span class="text-xs text-muted-foreground">(Anda)</span>@endif</p>
                            <p class="text-xs text-muted-foreground">{{ $user->email }}</p>
                        </x-ui.table.cell>
                        <x-ui.table.cell>{{ $roleLabels[$user->role->value] ?? $user->role->value }}</x-ui.table.cell>
                        <x-ui.table.cell>
                            {{ $user->clinic?->name ?? '-' }}
                            @if ($user->clinic && ! $user->clinic->isActive()) <span class="text-xs text-destructive">(klinik nonaktif)</span> @endif
                        </x-ui.table.cell>
                        <x-ui.table.cell class="text-xs">
                            <p>{{ $user->hasVerifiedEmail() ? 'Email terkonfirmasi' : 'Email belum dikonfirmasi' }}</p>
                            @if ($user->role === Role::Patient)
                                <p class="text-muted-foreground">{{ $user->patient?->isProfileComplete() ? 'Profil lengkap' : 'Profil belum diisi' }}</p>
                            @endif
                        </x-ui.table.cell>
                        <x-ui.table.cell>
                            <x-ui.badge :variant="$user->isDeactivated() ? 'destructive' : 'secondary'">{{ $user->isDeactivated() ? 'Nonaktif' : 'Aktif' }}</x-ui.badge>
                        </x-ui.table.cell>
                        <x-ui.table.cell>
                            <div class="flex flex-wrap justify-end gap-1">
                                @can('resendVerification', $user)
                                    <x-ui.button size="sm" variant="ghost" wire:click="resendVerification({{ $user->id }})">Kirim ulang verifikasi</x-ui.button>
                                @endcan
                                @can('sendSetPasswordLink', $user)
                                    <x-ui.button size="sm" variant="ghost" wire:click="sendLink({{ $user->id }})"
                                                 wire:confirm="Kirim email baru untuk mengatur kata sandi ke {{ $user->email }}?">Tautan kata sandi</x-ui.button>
                                @endcan
                                @can('deactivate', $user)
                                    <x-ui.button size="sm" variant="outline" wire:click="deactivate({{ $user->id }})"
                                                 wire:confirm="Nonaktifkan {{ $user->name }}? Akun tidak bisa masuk lagi.{{ $user->role === Role::Therapist ? ' Pasiennya dilepas (belum ditugaskan); tugaskan ulang lewat halaman tim klinik.' : '' }}">Nonaktifkan</x-ui.button>
                                @endcan
                                @can('reactivate', $user)
                                    <x-ui.button size="sm" variant="outline" wire:click="reactivate({{ $user->id }})">Aktifkan kembali</x-ui.button>
                                @endcan
                            </div>
                        </x-ui.table.cell>
                    </x-ui.table.row>
                @empty
                    <x-ui.table.row>
                        <x-ui.table.cell colspan="6" class="text-center text-sm text-muted-foreground">Tidak ada akun yang cocok.</x-ui.table.cell>
                    </x-ui.table.row>
                @endforelse
            </x-ui.table.body>
        </x-ui.table>

        <div class="mt-4">{{ $users->links() }}</div>
    </x-panel>
</div>
