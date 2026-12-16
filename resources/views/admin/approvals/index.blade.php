<x-app-layout title="Persetujuan Admin (Four-Eyes)" header="Persetujuan Admin (Four-Eyes)">
    <div class="space-y-6">
        @if (session('invitation_handoff'))
            @php $handoff = session('invitation_handoff'); @endphp
            <div role="region" aria-label="Detail Undangan Sekali Tampil" class="rtb-card rounded-2xl border-2 border-indigo-300 bg-indigo-50/70 p-6 shadow-sm">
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
                                Email: <span class="font-medium text-slate-800">{{ $handoff['email'] }}</span> &bull; Berlaku hingga <span class="font-mono font-semibold">{{ $handoff['expires_at'] }}</span>.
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

        <div class="rtb-card rounded-2xl p-5 flex flex-wrap items-center justify-between gap-4">
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-serif text-base font-semibold text-slate-900">Kontrol Dua Admin (Maker–Checker)</span>
                    @if ($fourEyesActive)
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                            Aktif (Admin aktif: {{ $activeAdminCount }})
                        </span>
                    @else
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-amber-50 text-amber-800 border border-amber-200">
                            Siaga (Aktif otomatis saat Admin &ge; 2; saat ini: {{ $activeAdminCount }})
                        </span>
                    @endif
                </div>
                <p class="text-xs text-slate-600">
                    Undangan Admin baru dan reset 2FA sesama Admin memerlukan persetujuan Admin kedua yang berbeda dari pengaju dan target.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ route('admin.approvals.index', ['filter' => 'pending']) }}"
                   class="px-3.5 py-2 rounded-xl text-xs font-semibold border transition {{ $filter === 'pending' ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50' }}">
                    Menunggu ({{ $pendingCount }})
                </a>
                <a href="{{ route('admin.approvals.index', ['filter' => 'history']) }}"
                   class="px-3.5 py-2 rounded-xl text-xs font-semibold border transition {{ $filter === 'history' ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50' }}">
                    Riwayat
                </a>
                <a href="{{ route('admin.approvals.index', ['filter' => 'all']) }}"
                   class="px-3.5 py-2 rounded-xl text-xs font-semibold border transition {{ $filter === 'all' ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50' }}">
                    Semua
                </a>
            </div>
        </div>

        @if ($errors->any())
            <div class="rounded-2xl bg-rose-50 border border-rose-200 p-4 text-sm text-rose-800">
                <ul class="list-disc list-inside space-y-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="rtb-card rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">
                        <tr>
                            <th class="px-5 py-3.5">Aksi &amp; Target</th>
                            <th class="px-5 py-3.5">Pengaju (Maker)</th>
                            <th class="px-5 py-3.5">Status &amp; Penyetuju</th>
                            <th class="px-5 py-3.5 text-right">Tindakan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 bg-white">
                        @forelse ($approvals as $approval)
                            <tr>
                                <td class="px-5 py-4 align-top">
                                    <p class="font-semibold text-slate-900">{{ $approval->action->label() }}</p>
                                    @if ($approval->action === \App\Enums\AdminApprovalAction::InviteAdmin)
                                        <p class="text-xs text-slate-600 mt-0.5">
                                            Calon Admin: <span class="font-medium text-slate-800">{{ $approval->payload['name'] ?? '-' }}</span> ({{ $approval->payload['email'] ?? '-' }})
                                        </p>
                                    @elseif ($approval->targetUser)
                                        <p class="text-xs text-slate-600 mt-0.5">
                                            Target: <span class="font-medium text-slate-800">{{ $approval->targetUser->name }}</span> ({{ $approval->targetUser->email }})
                                        </p>
                                    @endif
                                    <p class="text-[11px] text-slate-500 mt-1">
                                        Batas waktu: {{ $approval->expires_at?->format('d M Y H:i') }}
                                    </p>
                                </td>
                                <td class="px-5 py-4 align-top text-xs text-slate-700">
                                    <p class="font-medium text-slate-900">{{ $approval->maker?->name ?? '-' }}</p>
                                    <p class="text-slate-500">{{ $approval->maker?->email ?? '-' }}</p>
                                    <p class="text-[11px] text-slate-400 mt-1">{{ $approval->created_at?->format('d M Y H:i') }}</p>
                                </td>
                                <td class="px-5 py-4 align-top space-y-1">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold
                                        {{ match ($approval->status) {
                                            \App\Enums\AdminApprovalStatus::Approved => 'bg-emerald-50 text-emerald-700 border border-emerald-200',
                                            \App\Enums\AdminApprovalStatus::Rejected => 'bg-rose-50 text-rose-700 border border-rose-200',
                                            \App\Enums\AdminApprovalStatus::Cancelled, \App\Enums\AdminApprovalStatus::Expired => 'bg-slate-100 text-slate-600 border border-slate-200',
                                            default => 'bg-amber-50 text-amber-800 border border-amber-200',
                                        } }}">
                                        {{ $approval->status->label() }}
                                    </span>
                                    @if ($approval->checker)
                                        <p class="text-xs text-slate-600">
                                            Oleh: {{ $approval->checker->name }} ({{ $approval->decided_at?->format('d M Y H:i') }})
                                        </p>
                                    @endif
                                    @if ($approval->decision_note)
                                        <p class="text-xs text-slate-500 italic">{{ $approval->decision_note }}</p>
                                    @endif
                                </td>
                                <td class="px-5 py-4 align-top text-right">
                                    @if ($approval->isPending())
                                        <div class="flex flex-col items-end gap-2">
                                            @can('approve', $approval)
                                                <form method="POST" action="{{ route('admin.approvals.approve', $approval) }}"
                                                      data-confirm="Setujui dan eksekusi {{ $approval->action->label() }} ini?">
                                                    @csrf
                                                    @method('PATCH')
                                                    <button type="submit" class="px-3.5 py-1.5 rounded-lg text-xs font-semibold text-white bg-emerald-600 hover:bg-emerald-700 transition">
                                                        Setujui &amp; Eksekusi
                                                    </button>
                                                </form>

                                                <form method="POST" action="{{ route('admin.approvals.reject', $approval) }}" class="flex items-center gap-1.5">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="text" name="decision_note" required minlength="5" maxlength="500"
                                                           placeholder="Alasan penolakan..."
                                                           class="w-40 rounded-lg border border-slate-300 px-2.5 py-1 text-xs">
                                                    <button type="submit" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-white bg-rose-600 hover:bg-rose-700 transition">
                                                        Tolak
                                                    </button>
                                                </form>
                                            @endcan

                                            @can('cancel', $approval)
                                                <form method="POST" action="{{ route('admin.approvals.cancel', $approval) }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-700 bg-slate-100 hover:bg-slate-200 border border-slate-200 transition">
                                                        Batalkan Pengajuan
                                                    </button>
                                                </form>
                                            @endcan
                                        </div>
                                    @else
                                        <span class="text-xs text-slate-400">Selesai</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-5 py-8 text-center text-sm text-slate-500">
                                    Belum ada pengajuan persetujuan Four-Eyes.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($approvals->hasPages())
                <div class="px-5 py-4 border-t border-slate-200">
                    {{ $approvals->links() }}
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
