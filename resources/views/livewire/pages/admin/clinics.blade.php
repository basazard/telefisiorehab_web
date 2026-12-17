<?php

use App\Enums\Role;
use App\Models\Clinic;
use App\Models\User;
use App\Support\Accounts;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Volt\Component;

// Platform admin: all clinics, create a clinic with its admin, add an admin, deactivate / reactivate (PRD 12 U1).
new class extends Component {
    public string $clinicName = '';
    public string $adminName = '';
    public string $adminEmail = '';

    /** Clinic that gets an extra admin (inline form), or null when creating a new clinic. */
    public ?int $addingTo = null;

    public function mount(): void
    {
        Gate::authorize('create', Clinic::class);
    }

    #[Computed]
    public function clinics()
    {
        return Clinic::query()
            ->withCount([
                'users as staff_count' => fn ($q) => $q->whereIn('role', [Role::Therapist, Role::ClinicAdmin])->whereNull('deactivated_at'),
                'users as patients_count' => fn ($q) => $q->where('role', Role::Patient)->whereNull('deactivated_at'),
            ])
            ->with(['users' => fn ($q) => $q->where('role', Role::ClinicAdmin)->orderBy('name')])
            ->orderBy('name')
            ->get();
    }

    public function createClinic(): void
    {
        $this->validateAdmin(['clinicName' => ['required', 'string', 'max:255']]);

        $result = Accounts::createClinic(auth()->user(), $this->clinicName, $this->adminName, $this->adminEmail);

        $this->reset('clinicName', 'adminName', 'adminEmail');
        unset($this->clinics);
        $this->toastMail('Klinik '.$result['clinic']->name.' dibuat.', $result['mailed']);
    }

    public function startAdding(int $clinicId): void
    {
        $this->reset('adminName', 'adminEmail');
        $this->resetValidation();
        $this->addingTo = $clinicId;
    }

    public function addAdmin(): void
    {
        $this->validateAdmin();

        $result = Accounts::addClinicAdmin(auth()->user(), Clinic::query()->findOrFail((int) $this->addingTo), $this->adminName, $this->adminEmail);

        $this->reset('adminName', 'adminEmail', 'addingTo');
        unset($this->clinics);
        $this->toastMail('Admin klinik ditambahkan.', $result['mailed']);
    }

    public function setActive(int $clinicId, bool $active): void
    {
        $clinic = Clinic::query()->findOrFail($clinicId);
        Accounts::setClinicActive(auth()->user(), $clinic, $active);

        unset($this->clinics);
        $this->dispatch('toast', message: $active ? $clinic->name.' aktif kembali.' : $clinic->name.' dinonaktifkan. Semua akunnya tidak bisa masuk.', type: 'success');
    }

    public function sendLink(int $userId): void
    {
        $mailed = Accounts::sendSetPasswordLink(auth()->user(), User::query()->findOrFail($userId));

        $this->toastMail('Tautan atur kata sandi dibuat.', $mailed);
    }

    private function validateAdmin(array $extra = []): void
    {
        $this->validate($extra + [
            'adminName' => ['required', 'string', 'max:255'],
            'adminEmail' => ['required', 'email', 'max:255'],
        ], [
            'clinicName.required' => 'Isi nama klinik.',
            'adminName.required' => 'Isi nama admin klinik.',
            'adminEmail.required' => 'Isi email admin klinik.',
            'adminEmail.email' => 'Format email tidak valid.',
        ]);
    }

    private function toastMail(string $done, bool $mailed): void
    {
        $this->dispatch('toast',
            message: $done.($mailed ? ' Email untuk mengatur kata sandi sudah dikirim.' : ' Email gagal dikirim: periksa pengaturan email, lalu kirim ulang tautannya.'),
            type: $mailed ? 'success' : 'error');
    }
}; ?>

<div class="space-y-6">
    <x-page-header title="Klinik" subtitle="Semua klinik mitra, kode klinik dan admin kliniknya." />

    <x-panel title="Tambah klinik" sub="Admin klinik menerima email untuk mengatur kata sandinya sendiri. Kata sandi dan tautannya tidak pernah ditampilkan.">
        <form wire:submit="createClinic" class="grid gap-3 md:grid-cols-4 md:items-end">
            <x-ui.input label="Nama klinik" wire:model="clinicName" placeholder="Klinik Sehat Jakarta" />
            <x-ui.input label="Nama admin klinik" wire:model="adminName" />
            <x-ui.input type="email" label="Email admin klinik" wire:model="adminEmail" placeholder="admin@klinik.id" />
            <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="createClinic"><x-lucide-plus class="size-4" /> Buat klinik</x-ui.button>
        </form>
    </x-panel>

    <x-panel title="Daftar klinik">
        @if ($this->clinics->isEmpty())
            <p class="text-sm text-muted-foreground">Belum ada klinik.</p>
        @endif

        <div class="divide-y divide-border">
            @foreach ($this->clinics as $clinic)
                <div wire:key="c-{{ $clinic->id }}" class="space-y-3 py-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <p class="font-medium">{{ $clinic->name }}
                                <x-ui.badge :variant="$clinic->isActive() ? 'secondary' : 'destructive'" class="ml-1">{{ $clinic->isActive() ? 'Aktif' : 'Nonaktif' }}</x-ui.badge>
                            </p>
                            <p class="text-xs text-muted-foreground">
                                Kode <code class="font-mono">{{ $clinic->join_code }}</code>
                                · {{ $clinic->staff_count }} staf aktif · {{ $clinic->patients_count }} pasien aktif
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <x-ui.button size="sm" variant="outline" wire:click="startAdding({{ $clinic->id }})">Tambah admin</x-ui.button>
                            @if ($clinic->isActive())
                                <x-ui.button size="sm" variant="outline" wire:click="setActive({{ $clinic->id }}, false)"
                                             wire:confirm="Nonaktifkan {{ $clinic->name }}? Kode klinik berhenti berlaku dan semua staf serta pasiennya tidak bisa masuk sampai klinik diaktifkan kembali. Tidak ada data yang dihapus.">
                                    Nonaktifkan
                                </x-ui.button>
                            @else
                                <x-ui.button size="sm" variant="outline" wire:click="setActive({{ $clinic->id }}, true)">Aktifkan kembali</x-ui.button>
                            @endif
                        </div>
                    </div>

                    <div class="space-y-1 text-sm">
                        @forelse ($clinic->users as $admin)
                            <div wire:key="a-{{ $admin->id }}" class="flex flex-wrap items-center justify-between gap-2">
                                <span>{{ $admin->name }} <span class="text-xs text-muted-foreground">· {{ $admin->email }}{{ $admin->isDeactivated() ? ' · nonaktif' : '' }}</span></span>
                                @can('sendSetPasswordLink', $admin)
                                    <x-ui.button size="sm" variant="ghost" wire:click="sendLink({{ $admin->id }})"
                                                 wire:confirm="Kirim email baru untuk mengatur kata sandi ke {{ $admin->email }}?">Kirim tautan kata sandi</x-ui.button>
                                @endcan
                            </div>
                        @empty
                            <p class="text-xs text-muted-foreground">Belum ada admin klinik.</p>
                        @endforelse
                    </div>

                    @if ($addingTo === $clinic->id)
                        <form wire:submit="addAdmin" class="grid gap-3 rounded-xl border border-border p-3 md:grid-cols-4 md:items-end">
                            <x-ui.input label="Nama admin baru" wire:model="adminName" />
                            <x-ui.input type="email" label="Email" wire:model="adminEmail" />
                            <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="addAdmin">Tambah</x-ui.button>
                            <x-ui.button type="button" variant="outline" wire:click="$set('addingTo', null)">Batal</x-ui.button>
                        </form>
                    @endif
                </div>
            @endforeach
        </div>
    </x-panel>
</div>
