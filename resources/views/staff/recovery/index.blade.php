<x-app-layout title="Reset Sandi Anggota" header="Pemulihan Kata Sandi Anggota (Loket)">
    <div class="space-y-6">
        @if (session('recovery_handoff'))
            @php $handoff = session('recovery_handoff'); @endphp
            <div role="region" aria-label="Detail Pemulihan Sandi Sekali Tampil" class="rtb-card rounded-2xl border-2 border-amber-300 bg-amber-50/70 p-6 shadow-sm">
                <div class="flex flex-col md:flex-row md:items-start justify-between gap-6">
                    <div class="space-y-3 flex-1">
                        <div>
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold uppercase tracking-wider bg-amber-100 text-amber-900 border border-amber-200">
                                Tampil Sekali Saja
                            </span>
                            <h2 class="mt-2 font-serif text-lg font-semibold text-slate-900">
                                Tautan Reset Sandi: {{ $handoff['name'] }} ({{ $handoff['role'] }})
                            </h2>
                            <p class="text-xs text-slate-600">
                                Email: <span class="font-medium text-slate-800">{{ $handoff['email'] }}</span> &bull; Berlaku hingga <span class="font-mono font-semibold">{{ $handoff['expires_at'] }}</span>. Anggota membuat kata sandinya sendiri melalui tautan ini.
                            </p>
                        </div>

                        <div class="space-y-2">
                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-600">Tautan Pemulihan Sekali Pakai</p>
                                <div class="mt-1 flex flex-wrap items-center gap-2">
                                    <code class="px-3 py-1.5 rounded-xl bg-white border border-slate-200 text-xs font-mono text-slate-800 break-all">{{ $handoff['url'] }}</code>
                                    <button type="button" data-copy-text="{{ $handoff['url'] }}"
                                            class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-indigo-600 text-white hover:bg-indigo-700 transition">
                                        <span data-copy-label>Salin Tautan</span>
                                    </button>
                                </div>
                            </div>

                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-600">Kode Konfirmasi Out-of-Band</p>
                                <div class="mt-1 flex flex-wrap items-center gap-2">
                                    <code class="px-3.5 py-1.5 rounded-xl bg-white border border-amber-200 text-base font-mono font-bold tracking-widest text-amber-800">{{ $handoff['confirmation_code'] }}</code>
                                    <button type="button" data-copy-text="{{ $handoff['confirmation_code'] }}"
                                            class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-slate-800 text-white hover:bg-slate-900 transition">
                                        <span data-copy-label>Salin Kode</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="shrink-0 flex flex-col items-center">
                        <canvas data-qr-text="{{ $handoff['url'] }}" class="rounded-xl border border-slate-200 bg-white p-1.5" aria-label="QR Code Tautan Pemulihan"></canvas>
                        <p class="mt-1.5 text-[11px] text-slate-600">Pindai QR di ponsel anggota</p>
                    </div>
                </div>
            </div>
        @endif

        <div class="rtb-card rounded-2xl p-5 flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="font-serif text-base font-semibold text-slate-900">Verifikasi Identitas di Loket</h2>
                <p class="text-xs text-slate-600 mt-0.5">
                    Pastikan anggota menunjukkan KTM/KTP asli sebelum menerbitkan tautan reset sekali pakai berdurasi singkat.
                </p>
            </div>

            <form method="GET" action="{{ route('staff.recovery.index') }}" class="flex items-center gap-2">
                <input type="text" name="search" value="{{ $search }}" placeholder="Cari nama, email, NIM..."
                       class="rounded-xl border border-slate-300 bg-slate-50/50 px-3.5 py-2 text-sm shadow-sm">
                <button type="submit" class="px-4 py-2 rounded-xl text-sm font-semibold text-white bg-slate-800 hover:bg-slate-900 transition">
                    Cari
                </button>
            </form>
        </div>

        <div class="rtb-card rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">
                        <tr>
                            <th class="px-5 py-3.5">Anggota</th>
                            <th class="px-5 py-3.5">No. Identitas</th>
                            <th class="px-5 py-3.5">Status Akun</th>
                            <th class="px-5 py-3.5 text-right">Pemulihan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 bg-white">
                        @forelse ($members as $member)
                            <tr>
                                <td class="px-5 py-4">
                                    <p class="font-semibold text-slate-900">{{ $member->name }}</p>
                                    <p class="text-xs text-slate-600">{{ $member->email }}</p>
                                </td>
                                <td class="px-5 py-4 font-mono text-xs text-slate-700">
                                    {{ $member->identity_masked ?? '-' }}
                                </td>
                                <td class="px-5 py-4">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium {{ $member->isActive() ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-amber-50 text-amber-800 border border-amber-200' }}">
                                        {{ $member->status->label() }}
                                    </span>
                                </td>
                                <td class="px-5 py-4 text-right">
                                    <form method="POST" action="{{ route('staff.recovery.issue', $member) }}"
                                          data-confirm="Apakah Anda sudah memverifikasi identitas fisik {{ $member->name }}? Tautan reset sekali pakai akan diterbitkan.">
                                        @csrf
                                        <button type="submit" class="px-3.5 py-1.5 rounded-xl text-xs font-semibold text-white bg-amber-600 hover:bg-amber-700 transition">
                                            Terbitkan Tautan Reset
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-5 py-8 text-center text-sm text-slate-500">
                                    Tidak ada akun anggota aktif yang ditemukan.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($members->hasPages())
                <div class="px-5 py-4 border-t border-slate-200">
                    {{ $members->links() }}
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
