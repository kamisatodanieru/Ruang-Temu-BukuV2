<x-app-layout title="Pengguna" header="Kelola Pengguna">
    @if (session('invitation_handoff'))
        @php $handoff = session('invitation_handoff'); @endphp
        <div role="region" aria-label="Detail Undangan Sekali Tampil" class="mb-6 rtb-card rounded-2xl border-2 border-indigo-300 bg-indigo-50/70 p-6 shadow-sm">
            <div class="flex flex-col md:flex-row md:items-start justify-between gap-6">
                <div class="space-y-3 flex-1">
                    <div>
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold uppercase tracking-wider bg-indigo-100 text-indigo-800 border border-indigo-200">
                            Tampil Sekali Saja
                        </span>
                        <h2 class="mt-2 font-serif text-lg font-semibold text-slate-900">
                            Penyerahan Undangan: {{ $handoff['name'] }} ({{ $handoff['role'] }})
                        </h2>
                        <p class="text-xs text-slate-600">
                            Email: <span class="font-medium text-slate-800">{{ $handoff['email'] }}</span> &bull; Berlaku hingga <span class="font-mono font-semibold">{{ $handoff['expires_at'] }}</span>. Serahkan tautan dan kode aktivasi melalui jalur terpisah.
                        </p>
                    </div>

                    <div class="space-y-2">
                        <div>
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-600">Tautan Undangan Sekali Pakai</p>
                            <div class="mt-1 flex flex-wrap items-center gap-2">
                                <code class="px-3 py-1.5 rounded-xl bg-white border border-slate-200 text-xs font-mono text-slate-800 break-all">{{ $handoff['url'] }}</code>
                                <button type="button" data-copy-text="{{ $handoff['url'] }}"
                                        class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-indigo-600 text-white hover:bg-indigo-700 transition">
                                    <span data-copy-label>Salin Tautan</span>
                                </button>
                            </div>
                        </div>

                        <div>
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-600">Kode Aktivasi Out-of-Band</p>
                            <div class="mt-1 flex flex-wrap items-center gap-2">
                                <code class="px-3.5 py-1.5 rounded-xl bg-white border border-indigo-200 text-base font-mono font-bold tracking-widest text-indigo-700">{{ $handoff['activation_code'] }}</code>
                                <button type="button" data-copy-text="{{ $handoff['activation_code'] }}"
                                        class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-slate-800 text-white hover:bg-slate-900 transition">
                                    <span data-copy-label>Salin Kode</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="shrink-0 flex flex-col items-center">
                    <canvas data-qr-text="{{ $handoff['url'] }}" class="rounded-xl border border-slate-200 bg-white p-1.5" aria-label="QR Code Tautan Undangan"></canvas>
                    <p class="mt-1.5 text-[11px] text-slate-600">Pindai QR untuk membuka tautan</p>
                </div>
            </div>
        </div>
    @endif

    @if (session('recovery_handoff'))
        @php $recovery = session('recovery_handoff'); @endphp
        <div role="region" aria-label="Detail Pemulihan Sandi Sekali Tampil" class="mb-6 rtb-card rounded-2xl border-2 border-amber-300 bg-amber-50/70 p-6 shadow-sm">
            <div class="flex flex-col md:flex-row md:items-start justify-between gap-6">
                <div class="space-y-3 flex-1">
                    <div>
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold uppercase tracking-wider bg-amber-100 text-amber-900 border border-amber-200">
                            Tampil Sekali Saja
                        </span>
                        <h2 class="mt-2 font-serif text-lg font-semibold text-slate-900">
                            Tautan Reset Sandi: {{ $recovery['name'] }} ({{ $recovery['role'] }})
                        </h2>
                        <p class="text-xs text-slate-600">
                            Email: <span class="font-medium text-slate-800">{{ $recovery['email'] }}</span> &bull; Berlaku hingga <span class="font-mono font-semibold">{{ $recovery['expires_at'] }}</span>.
                        </p>
                    </div>

                    <div class="space-y-2">
                        <div>
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-600">Tautan Pemulihan Sekali Pakai</p>
                            <div class="mt-1 flex flex-wrap items-center gap-2">
                                <code class="px-3 py-1.5 rounded-xl bg-white border border-slate-200 text-xs font-mono text-slate-800 break-all">{{ $recovery['url'] }}</code>
                                <button type="button" data-copy-text="{{ $recovery['url'] }}"
                                        class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-indigo-600 text-white hover:bg-indigo-700 transition">
                                    <span data-copy-label>Salin Tautan</span>
                                </button>
                            </div>
                        </div>

                        <div>
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-600">Kode Konfirmasi Out-of-Band</p>
                            <div class="mt-1 flex flex-wrap items-center gap-2">
                                <code class="px-3.5 py-1.5 rounded-xl bg-white border border-amber-200 text-base font-mono font-bold tracking-widest text-amber-800">{{ $recovery['confirmation_code'] }}</code>
                                <button type="button" data-copy-text="{{ $recovery['confirmation_code'] }}"
                                        class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-slate-800 text-white hover:bg-slate-900 transition">
                                    <span data-copy-label>Salin Kode</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="shrink-0 flex flex-col items-center">
                    <canvas data-qr-text="{{ $recovery['url'] }}" class="rounded-xl border border-slate-200 bg-white p-1.5" aria-label="QR Code Tautan Pemulihan"></canvas>
                    <p class="mt-1.5 text-[11px] text-slate-600">Pindai QR untuk membuka tautan</p>
                </div>
            </div>
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {{-- Form Undang Akun --}}
        <div class="lg:col-span-1">
            <div class="rtb-card rounded-2xl p-6">
                <h2 class="font-serif text-base font-semibold text-slate-900 mb-1">Undang Pengguna</h2>
                <p class="text-xs text-slate-500 mb-5">Terbitkan tautan undangan sekali pakai &amp; kode aktivasi tanpa menetapkan kata sandi awal.</p>

                <form method="POST" action="{{ route('admin.users.store') }}" class="space-y-4" novalidate>
                    @csrf

                    <div>
                        <label for="name" class="block text-sm font-medium text-slate-700">Nama Lengkap</label>
                        <input id="name" name="name" type="text" value="{{ old('name') }}" required
                               class="mt-1.5 block w-full rounded-xl border bg-slate-50/50 px-3.5 py-2.5 text-sm {{ $errors->has('name') ? 'border-rose-500' : 'border-slate-300' }}">
                        @error('name')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="email" class="block text-sm font-medium text-slate-700">Alamat Email</label>
                        <input id="email" name="email" type="email" value="{{ old('email') }}" required
                               class="mt-1.5 block w-full rounded-xl border bg-slate-50/50 px-3.5 py-2.5 text-sm {{ $errors->has('email') ? 'border-rose-500' : 'border-slate-300' }}">
                        @error('email')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="email_confirmation" class="block text-sm font-medium text-slate-700">Konfirmasi Alamat Email</label>
                        <input id="email_confirmation" name="email_confirmation" type="email" value="{{ old('email_confirmation') }}" required
                               class="mt-1.5 block w-full rounded-xl border border-slate-300 bg-slate-50/50 px-3.5 py-2.5 text-sm">
                    </div>

                    <div>
                        <label for="role" class="block text-sm font-medium text-slate-700">Peran</label>
                        <select id="role" name="role" required
                                data-role-admin-password-toggle="admin-current-password-group"
                                class="mt-1.5 block w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm bg-white">
                            @foreach ($roles as $roleOption)
                                <option value="{{ $roleOption->value }}" @selected(old('role', 'petugas') === $roleOption->value)>
                                    {{ $roleOption->label() }}
                                </option>
                            @endforeach
                        </select>
                        @error('role')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    @php
                        $showAdminCurrentPassword = old('role', 'petugas') === 'admin' || $errors->has('current_password');
                    @endphp
                    <div id="admin-current-password-group" @class(['hidden' => ! $showAdminCurrentPassword])>
                        <label for="admin_current_password" class="block text-sm font-medium text-slate-700">Kata Sandi Anda Saat Ini</label>
                        <div class="relative mt-1.5">
                            <input id="admin_current_password" name="current_password" type="password" autocomplete="current-password"
                                   @required($showAdminCurrentPassword)
                                   class="block w-full rounded-xl border bg-slate-50/50 pl-3.5 pr-10 py-2.5 text-sm {{ $errors->has('current_password') ? 'border-rose-500' : 'border-slate-300' }}">
                            <x-password-toggle target="admin_current_password" />
                        </div>
                        <p class="mt-1 text-xs text-slate-500">Wajib diisi apabila mengundang peran Admin.</p>
                        @error('current_password')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <button type="submit" class="w-full py-2.5 px-4 rounded-xl text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm transition">
                        Buat Undangan Akun
                    </button>
                </form>
            </div>
        </div>

        {{-- Daftar Pengguna --}}
        <div class="lg:col-span-2 space-y-4">
            @error('user')
                <div role="alert" class="rounded-2xl bg-rose-50 border border-rose-200 p-4 text-sm text-rose-800">
                    {{ $message }}
                </div>
            @enderror

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <a href="{{ route('admin.users.index', ['audit' => 'dormant']) }}"
                   class="rtb-card rounded-2xl p-4 flex items-center justify-between gap-3 transition hover:border-amber-300 {{ ($filters['audit'] ?? '') === 'dormant' ? 'ring-2 ring-amber-400 border-amber-300' : '' }}">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Akun Dormant (&gt;{{ $dormantDays }} hari)</p>
                        <p class="mt-1 font-mono text-xl font-bold {{ $dormantCount > 0 ? 'text-amber-700' : 'text-slate-800' }}">{{ $dormantCount }} akun</p>
                    </div>
                    <span class="px-2.5 py-1 rounded-xl text-xs font-medium bg-amber-50 text-amber-800 border border-amber-200">
                        Saring
                    </span>
                </a>
                <a href="{{ route('admin.users.index', ['audit' => 'unreviewed']) }}"
                   class="rtb-card rounded-2xl p-4 flex items-center justify-between gap-3 transition hover:border-indigo-300 {{ ($filters['audit'] ?? '') === 'unreviewed' ? 'ring-2 ring-indigo-400 border-indigo-300' : '' }}">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Belum Ditinjau Akses</p>
                        <p class="mt-1 font-mono text-xl font-bold {{ $unreviewedCount > 0 ? 'text-indigo-700' : 'text-slate-800' }}">{{ $unreviewedCount }} akun</p>
                    </div>
                    <span class="px-2.5 py-1 rounded-xl text-xs font-medium bg-indigo-50 text-indigo-700 border border-indigo-200">
                        Saring
                    </span>
                </a>
            </div>

            <div class="rtb-card rounded-2xl p-5">
                <form method="GET" action="{{ route('admin.users.index') }}" class="flex flex-wrap items-center gap-3">
                    <div class="w-full sm:flex-1 sm:min-w-[170px]">
                        <label for="search" class="sr-only">Cari nama atau email</label>
                        <input id="search" name="search" type="text" value="{{ $filters['search'] }}" placeholder="Cari nama atau email..."
                               class="block w-full rounded-xl border border-slate-300 bg-slate-50/50 px-3.5 py-2 text-sm">
                    </div>
                    <div class="w-full sm:w-auto sm:min-w-[130px]">
                        <label for="filter_role" class="sr-only">Pilih Peran</label>
                        <select id="filter_role" name="role" class="block w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm bg-white">
                            <option value="">Semua Peran</option>
                            @foreach ($roles as $roleOption)
                                <option value="{{ $roleOption->value }}" @selected($filters['role'] === $roleOption->value)>
                                    {{ $roleOption->label() }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="w-full sm:w-auto sm:min-w-[130px]">
                        <label for="filter_status" class="sr-only">Pilih Status</label>
                        <select id="filter_status" name="status" class="block w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm bg-white">
                            <option value="">Semua Status</option>
                            @foreach ($statuses as $statusOption)
                                <option value="{{ $statusOption->value }}" @selected($filters['status'] === $statusOption->value)>
                                    {{ $statusOption->label() }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="w-full sm:w-auto sm:min-w-[150px]">
                        <label for="filter_audit" class="sr-only">Filter Audit Akses</label>
                        <select id="filter_audit" name="audit" class="block w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm bg-white">
                            <option value="">Semua Audit</option>
                            <option value="dormant" @selected(($filters['audit'] ?? '') === 'dormant')>Dormant (&gt;{{ $dormantDays }} hari)</option>
                            <option value="unreviewed" @selected(($filters['audit'] ?? '') === 'unreviewed')>Belum Ditinjau</option>
                        </select>
                    </div>
                    <div class="flex items-center gap-2 w-full sm:w-auto sm:shrink-0">
                        <button type="submit" class="flex-1 sm:flex-none inline-flex items-center justify-center py-2 px-4 rounded-xl text-sm font-medium text-white bg-slate-800 hover:bg-slate-900 whitespace-nowrap transition">
                            Terapkan
                        </button>
                        <a href="{{ route('admin.users.index') }}" class="flex-1 sm:flex-none inline-flex items-center justify-center py-2 px-3.5 rounded-xl text-sm font-medium text-slate-600 bg-slate-100 hover:bg-slate-200 whitespace-nowrap transition">
                            Atur Ulang
                        </a>
                    </div>
                </form>
            </div>

            <div class="rtb-card rounded-2xl overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm">
                        <thead class="bg-slate-50">
                            <tr>
                                <th scope="col" class="px-5 py-3.5 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Nama &amp; Email</th>
                                <th scope="col" class="px-5 py-3.5 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Peran</th>
                                <th scope="col" class="px-5 py-3.5 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Status</th>
                                <th scope="col" class="px-5 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200 bg-white">
                            @forelse ($users as $item)
                                @php
                                    $isDormant = $item->isDormant($dormantDays);
                                    $lastLoginText = $item->last_login_at
                                        ? $item->last_login_at->format('d M Y H:i')
                                        : 'Belum pernah masuk';
                                    $hasBorrowedLoans = ($item->borrowed_loans_count ?? 0) > 0;
                                @endphp
                                <tr>
                                    <td class="px-5 py-4">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="font-medium text-slate-900">{{ $item->name }}</span>
                                            @if ($item->hasTwoFactorEnabled())
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                    2FA Aktif ({{ $item->web_authn_credentials_count ?? 0 }})
                                                </span>
                                            @else
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium bg-slate-100 text-slate-600 border border-slate-200">
                                                    2FA Nonaktif
                                                </span>
                                            @endif
                                            @if ($isDormant)
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-semibold bg-amber-100 text-amber-900 border border-amber-300">
                                                    Dormant
                                                </span>
                                            @endif
                                        </div>
                                        <div class="text-xs text-slate-500">{{ $item->email }}</div>
                                        <div class="mt-1 text-[11px] text-slate-500 font-mono">
                                            Login terakhir: {{ $lastLoginText }}
                                        </div>
                                        <div class="mt-0.5 text-[11px] text-slate-500">
                                            @if ($item->last_reviewed_at)
                                                Ditinjau {{ $item->last_reviewed_at->format('d M Y') }}
                                                oleh <span class="font-medium text-slate-700">{{ $item->lastReviewer?->name ?? 'Admin' }}</span>
                                                ({{ $item->reviewDecisionLabel() ?? $item->last_review_decision }})
                                                @if ($item->last_review_note)
                                                    &mdash; <span class="italic">{{ $item->last_review_note }}</span>
                                                @endif
                                            @else
                                                <span class="italic text-slate-400">Belum pernah ditinjau</span>
                                            @endif
                                        </div>
                                        @if ($hasBorrowedLoans || ($item->unpaid_fines_count ?? 0) > 0)
                                            <div class="mt-1.5 flex flex-wrap gap-1.5">
                                                @if ($hasBorrowedLoans)
                                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium bg-amber-50 text-amber-800 border border-amber-200">
                                                        {{ $item->borrowed_loans_count }} pinjaman aktif
                                                    </span>
                                                @endif
                                                @if (($item->unpaid_fines_count ?? 0) > 0)
                                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium bg-rose-50 text-rose-700 border border-rose-200">
                                                        {{ $item->unpaid_fines_count }} denda belum lunas
                                                    </span>
                                                @endif
                                            </div>
                                        @endif
                                    </td>
                                    <td class="px-5 py-4">
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold uppercase tracking-wider bg-slate-100 text-slate-800">
                                            {{ $item->role?->name }}
                                        </span>
                                    </td>
                                    <td class="px-5 py-4">
                                        @if ($item->isActive())
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                Aktif
                                            </span>
                                        @elseif ($item->isInvited())
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-indigo-50 text-indigo-700 border border-indigo-200">
                                                Diundang
                                            </span>
                                            @if ($item->invitation)
                                                <div class="mt-1 text-[11px] text-slate-500">
                                                    Kedaluwarsa: {{ $item->invitation->expires_at?->format('d M Y H:i') }}
                                                </div>
                                            @endif
                                        @elseif ($item->isPendingVerification())
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-50 text-amber-800 border border-amber-200">
                                                Menunggu Verifikasi
                                            </span>
                                        @else
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-rose-50 text-rose-700 border border-rose-200">
                                                Nonaktif
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-5 py-4 text-right">
                                        @if (auth()->user()?->can('reviewAccess', $item) || auth()->user()?->can('toggleStatus', $item) || auth()->user()?->can('manageInvitation', $item))
                                            <div class="inline-flex flex-wrap items-center justify-end gap-1.5">
                                                @if ($item->isInvited())
                                                    @can('manageInvitation', $item)
                                                        <form method="POST" action="{{ route('admin.users.invitation.regenerate', $item) }}" class="inline">
                                                            @csrf
                                                            <button type="submit"
                                                                    class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-indigo-50 text-indigo-700 hover:bg-indigo-100 border border-indigo-200 transition whitespace-nowrap">
                                                                Buat Ulang Undangan
                                                            </button>
                                                        </form>
                                                        <form method="POST" action="{{ route('admin.users.invitation.cancel', $item) }}" class="inline"
                                                              data-confirm="Batalkan undangan untuk {{ $item->name }}?">
                                                            @csrf
                                                            @method('DELETE')
                                                            <button type="submit"
                                                                    class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-rose-50 text-rose-700 hover:bg-rose-100 border border-rose-200 transition whitespace-nowrap">
                                                                Batalkan
                                                            </button>
                                                        </form>
                                                    @endcan
                                                @else
                                                    @can('reviewAccess', $item)
                                                        <button type="button"
                                                                data-access-review-open
                                                                data-review-url="{{ route('admin.users.review', $item) }}"
                                                                data-user-name="{{ $item->name }}"
                                                                data-user-email="{{ $item->email }}"
                                                                data-user-role="{{ strtoupper((string) ($item->role?->name ?? '-')) }}"
                                                                data-user-dormant="{{ $isDormant ? '1' : '0' }}"
                                                                data-user-has-loans="{{ $hasBorrowedLoans ? '1' : '0' }}"
                                                                data-user-last-login="{{ $lastLoginText }}"
                                                                data-user-active="{{ $item->isActive() ? '1' : '0' }}"
                                                                class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-indigo-50 text-indigo-700 hover:bg-indigo-100 border border-indigo-200 transition whitespace-nowrap">
                                                            Tinjau Akses
                                                        </button>
                                                    @endcan

                                                    @can('toggleStatus', $item)
                                                        @if ($item->isActive() && $hasBorrowedLoans)
                                                            <button type="button"
                                                                    disabled
                                                                    title="Akun tidak dapat dinonaktifkan selama masih memiliki {{ $item->borrowed_loans_count }} pinjaman buku aktif."
                                                                    class="px-3.5 py-1.5 rounded-xl text-xs font-semibold bg-slate-100 text-slate-400 border border-slate-200 cursor-not-allowed whitespace-nowrap">
                                                                Nonaktifkan
                                                            </button>
                                                        @else
                                                            <form method="POST" action="{{ route('admin.users.toggle-status', $item) }}" class="inline"
                                                                  data-confirm="Apakah Anda yakin ingin mengubah status akun {{ $item->name }}?">
                                                                @csrf
                                                                @method('PATCH')
                                                                <button type="submit"
                                                                        class="px-3.5 py-1.5 rounded-xl text-xs font-semibold transition whitespace-nowrap {{ $item->isActive() ? 'bg-rose-50 text-rose-700 hover:bg-rose-100 border border-rose-200' : 'bg-emerald-50 text-emerald-700 hover:bg-emerald-100 border border-emerald-200' }}">
                                                                    {{ $item->isActive() ? 'Nonaktifkan' : 'Aktifkan' }}
                                                                </button>
                                                            </form>
                                                        @endif
                                                    @endcan

                                                    @can('resetTwoFactor', $item)
                                                        @if ($item->hasTwoFactorEnabled() || ($item->web_authn_credentials_count ?? 0) > 0)
                                                            <form method="POST" action="{{ route('admin.users.reset-two-factor', $item) }}" class="inline"
                                                                  data-confirm="Reset seluruh kredensial 2FA biometrik & kode pemulihan milik {{ $item->name }}? Semua sesi login aktif akun ini juga akan diputus.">
                                                                @csrf
                                                                @method('DELETE')
                                                                <button type="submit"
                                                                        class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-amber-50 text-amber-800 hover:bg-amber-100 border border-amber-200 transition whitespace-nowrap">
                                                                    Reset 2FA
                                                                </button>
                                                            </form>
                                                        @endif
                                                    @endcan

                                                    @can('issuePasswordRecovery', $item)
                                                        <form method="POST" action="{{ route('admin.users.password-recovery', $item) }}" class="inline"
                                                              data-confirm="Terbitkan tautan pemulihan kata sandi sekali pakai untuk Petugas {{ $item->name }}?">
                                                            @csrf
                                                            <button type="submit"
                                                                    class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-slate-100 text-slate-800 hover:bg-slate-200 border border-slate-300 transition whitespace-nowrap">
                                                                Reset Sandi (Link)
                                                            </button>
                                                        </form>
                                                    @endcan
                                                @endif
                                            </div>
                                        @else
                                            <span class="text-xs text-slate-400 italic">Akun Anda</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="px-5 py-10 text-center text-slate-500">
                                        Tidak ada data pengguna yang ditemukan.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if ($users->hasPages())
                    <div class="px-5 py-3.5 border-t border-slate-200 bg-slate-50">
                        {{ $users->links() }}
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- Modal Peninjauan Akses (User Access Review) --}}
    <div id="rtb-access-review-modal" class="fixed inset-0 z-50 hidden items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="rtb-access-review-title">
        <div id="rtb-access-review-backdrop" class="fixed inset-0 bg-stone-950/55 backdrop-blur-sm opacity-0 transition-opacity duration-300 ease-out" data-action="close-access-review-modal"></div>
        <div id="rtb-access-review-panel" class="rtb-card relative z-10 w-full max-w-lg rounded-2xl p-6 shadow-2xl transform scale-95 opacity-0 transition-all duration-300 ease-[cubic-bezier(0.22,1,0.36,1)]">
            <div class="flex items-start justify-between gap-3 pb-4 border-b border-slate-200">
                <div>
                    <h3 id="rtb-access-review-title" class="font-serif text-lg font-semibold text-slate-900">Tinjau Akses Pengguna</h3>
                    <p id="rtb-review-user-meta" class="mt-1 text-xs text-slate-600"></p>
                </div>
                <button type="button" data-action="close-access-review-modal" class="text-slate-400 hover:text-slate-700 p-1 rounded-lg transition" aria-label="Tutup modal">
                    &times;
                </button>
            </div>

            <form id="rtb-access-review-form" method="POST" action="" class="mt-4 space-y-4">
                @csrf
                <div class="rounded-xl bg-slate-50 border border-slate-200 p-3 text-xs text-slate-600 space-y-1">
                    <div>Login terakhir: <span id="rtb-review-last-login" class="font-mono font-medium text-slate-800">-</span></div>
                    <div id="rtb-review-dormant-hint" class="hidden text-amber-800 font-medium">
                        Akun ini tergolong dormant. Untuk mempertahankan akses, wajib isi alasan pengecualian minimal 5 karakter.
                    </div>
                    <div id="rtb-review-loans-hint" class="hidden text-rose-700 font-medium">
                        Akun ini masih memegang pinjaman buku aktif sehingga opsi nonaktifkan dikunci sampai buku dikembalikan.
                    </div>
                </div>

                <div>
                    <label for="rtb-review-decision" class="block text-sm font-medium text-slate-700">Keputusan Peninjauan</label>
                    <select id="rtb-review-decision" name="decision" required
                            class="mt-1.5 block w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm bg-white">
                        <option value="retained">Pertahankan Akses (Masih Diperlukan)</option>
                        <option value="deactivated">Nonaktifkan Akun (Cabut Akses)</option>
                    </select>
                </div>

                <div>
                    <label for="rtb-review-note" class="block text-sm font-medium text-slate-700">Catatan / Alasan Peninjauan</label>
                    <textarea id="rtb-review-note" name="note" rows="3" maxlength="255"
                              placeholder="Contoh: Akses masih diperlukan untuk tugas operasional kuartal ini."
                              class="mt-1.5 block w-full rounded-xl border border-slate-300 bg-slate-50/50 px-3.5 py-2 text-sm"></textarea>
                    <p class="mt-1 text-xs text-slate-500">Opsional untuk akun aktif normal; wajib minimal 5 karakter saat mempertahankan akun dormant.</p>
                </div>

                <div class="pt-2 flex items-center justify-end gap-2.5">
                    <button type="button" data-action="close-access-review-modal"
                            class="px-4 py-2 rounded-xl text-sm font-medium text-slate-700 bg-slate-100 hover:bg-slate-200 transition">
                        Batal
                    </button>
                    <button type="submit"
                            class="px-4 py-2 rounded-xl text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm transition">
                        Simpan Keputusan
                    </button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
