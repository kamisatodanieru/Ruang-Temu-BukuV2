<x-app-layout title="Verifikasi KTM Anggota" header="Antrean Verifikasi KTM Anggota">
    <div class="space-y-6">
        <div class="rtb-card rounded-2xl p-5 flex flex-wrap items-center justify-between gap-4">
            <div class="flex flex-wrap items-center gap-2">
                @php
                    $tabs = [
                        'ready' => ['label' => 'Siap Diperiksa', 'count' => $counts['ready']],
                        'awaiting_upload' => ['label' => 'Belum Unggah', 'count' => $counts['awaiting_upload']],
                        'rejected' => ['label' => 'Ditolak', 'count' => $counts['rejected']],
                        'all' => ['label' => 'Semua Pending', 'count' => array_sum($counts)],
                    ];
                @endphp
                @foreach ($tabs as $key => $tab)
                    <a href="{{ route('staff.verifications.index', array_filter(['filter' => $key, 'search' => $filters['search']])) }}"
                       class="px-3.5 py-2 rounded-xl text-xs font-semibold border transition {{ $filters['filter'] === $key ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50' }}">
                        {{ $tab['label'] }} ({{ $tab['count'] }})
                    </a>
                @endforeach
            </div>

            <form method="GET" action="{{ route('staff.verifications.index') }}" class="flex items-center gap-2">
                <input type="hidden" name="filter" value="{{ $filters['filter'] }}">
                <input type="text" name="search" value="{{ $filters['search'] }}" placeholder="Cari nama, email, NIM..."
                       class="rounded-xl border border-slate-300 bg-slate-50/50 px-3.5 py-2 text-sm shadow-sm">
                <button type="submit" class="px-4 py-2 rounded-xl text-sm font-semibold text-white bg-slate-800 hover:bg-slate-900 transition">
                    Cari
                </button>
            </form>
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
                            <th class="px-5 py-3.5">Anggota</th>
                            <th class="px-5 py-3.5">No. Identitas</th>
                            <th class="px-5 py-3.5">Status Foto KTM</th>
                            <th class="px-5 py-3.5 text-right">Tindakan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 bg-white">
                        @forelse ($members as $member)
                            <tr>
                                <td class="px-5 py-4 align-top">
                                    <p class="font-semibold text-slate-900">{{ $member->name }}</p>
                                    <p class="text-xs text-slate-600">{{ $member->email }}</p>
                                    <p class="text-[11px] text-slate-500 mt-1">Daftar: {{ $member->created_at?->format('d M Y H:i') }}</p>
                                </td>
                                <td class="px-5 py-4 align-top font-mono text-xs text-slate-700">
                                    <p>{{ $member->identity_masked ?? '-' }}</p>
                                    <p class="text-[11px] text-slate-500 mt-1">Unggah: {{ $member->ktm_upload_attempts }}x</p>
                                </td>
                                <td class="px-5 py-4 align-top space-y-2">
                                    @if ($member->hasPendingKtmReview())
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200">
                                            Diunggah {{ $member->ktm_uploaded_at?->format('d M Y H:i') }}
                                        </span>
                                        <div>
                                            <a href="{{ route('staff.verifications.ktm', $member) }}" target="_blank" rel="noopener noreferrer"
                                               class="inline-flex items-center px-3 py-1.5 rounded-lg text-xs font-semibold text-indigo-700 bg-indigo-50 border border-indigo-200 hover:bg-indigo-100 transition">
                                                Buka Foto KTM
                                            </a>
                                        </div>
                                    @elseif ($member->verification_rejection_reason)
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-rose-50 text-rose-700 border border-rose-200">
                                            Ditolak
                                        </span>
                                        <p class="text-xs text-rose-700 max-w-xs">{{ $member->verification_rejection_reason }}</p>
                                    @else
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-amber-50 text-amber-800 border border-amber-200">
                                            Belum Unggah Foto
                                        </span>
                                    @endif
                                </td>
                                <td class="px-5 py-4 align-top text-right">
                                    @if ($member->hasPendingKtmReview())
                                        <div class="flex flex-col items-end gap-2">
                                            <form method="POST" action="{{ route('staff.verifications.approve', $member) }}"
                                                  data-confirm="Setujui verifikasi {{ $member->name }}? Foto KTM akan langsung dihapus permanen.">
                                                @csrf
                                                @method('PATCH')
                                                <button type="submit" class="px-3.5 py-1.5 rounded-lg text-xs font-semibold text-white bg-emerald-600 hover:bg-emerald-700 transition">
                                                    Setujui & Hapus Foto
                                                </button>
                                            </form>

                                            <form method="POST" action="{{ route('staff.verifications.reject', $member) }}" class="flex items-center gap-1.5">
                                                @csrf
                                                @method('PATCH')
                                                <input type="text" name="reason" required minlength="5" maxlength="500"
                                                       placeholder="Alasan penolakan..."
                                                       class="w-44 rounded-lg border border-slate-300 px-2.5 py-1 text-xs">
                                                <button type="submit" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-white bg-rose-600 hover:bg-rose-700 transition">
                                                    Tolak
                                                </button>
                                            </form>
                                        </div>
                                    @else
                                        <span class="text-xs text-slate-400">Menunggu unggahan anggota</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-5 py-8 text-center text-sm text-slate-500">
                                    Tidak ada akun anggota yang sesuai dengan filter saat ini.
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
