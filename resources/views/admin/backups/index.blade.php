<x-app-layout title="Cadangan Data" header="Cadangan Data">
    <div class="space-y-6">
        {{-- Peringatan Kepatuhan RPO / Uji Restore --}}
        @if ($health['rpo_breached'])
            <div class="rtb-card rounded-2xl p-4 border border-amber-300 bg-amber-50/70 text-xs text-amber-900 flex items-start gap-3">
                <span class="font-semibold uppercase tracking-wider px-2 py-0.5 rounded-md bg-amber-200/80 text-amber-900 shrink-0">RPO</span>
                <p>
                    @if ($health['latest_backup_age_hours'] === null)
                        Belum ada arsip cadangan yang tersedia. Target RPO sistem adalah maksimal {{ $health['rpo_hours'] }} jam.
                    @else
                        Usia cadangan terbaru ({{ $health['latest_backup_age_hours'] }} jam) telah melampaui batas RPO {{ $health['rpo_hours'] }} jam. Segera buat atau periksa jadwal cadangan.
                    @endif
                </p>
            </div>
        @endif

        {{-- Ringkasan Pengaturan Cadangan --}}
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div class="rtb-reveal rtb-stagger-1 rtb-card rtb-card-hover rounded-2xl p-5 flex items-start justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Jadwal Otomatis</p>
                    <p class="mt-2 font-serif text-xl font-semibold text-slate-900">
                        <span class="text-emerald-700">{{ $scheduleData['overview']['headline'] }}</span>
                    </p>
                    <p class="mt-1 text-xs text-slate-500">
                        Berikutnya: {{ $scheduleData['overview']['next_backup_at']->format('d M H:i') }} WIB.
                    </p>
                </div>
                <span class="w-10 h-10 rounded-xl bg-indigo-50 border-indigo-200 text-indigo-600 border flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                </span>
            </div>

            <div class="rtb-reveal rtb-stagger-2 rtb-card rtb-card-hover rounded-2xl p-5 flex items-start justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Keamanan &amp; 3-2-1</p>
                    <p class="mt-2 font-serif text-xl font-semibold text-slate-900">
                        @if ($policy['encryption_enabled'])
                            <span class="text-emerald-700">AES-256</span>
                        @else
                            <span>Standar</span>
                        @endif
                    </p>
                    <p class="mt-1 text-xs text-slate-500">
                        @if ($health['offsite_configured'])
                            Offsite: {{ $health['offsite_replicated_count'] }} arsip ({{ $health['offsite_immutable'] ? 'Immutable' : 'Aktif' }}).
                        @else
                            {{ $policy['encryption_enabled'] ? 'Arsip terenkripsi + ' : '' }}{{ $health['dedicated_signing_key'] ? 'Signing key terpisah.' : 'Signing key APP_KEY.' }}
                        @endif
                    </p>
                </div>
                <span class="w-10 h-10 rounded-xl {{ $policy['encryption_enabled'] ? 'bg-emerald-50 border-emerald-200 text-emerald-600' : 'bg-slate-100 border-slate-200 text-slate-600' }} border flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z" />
                    </svg>
                </span>
            </div>

            <div class="rtb-reveal rtb-stagger-3 rtb-card rtb-card-hover rounded-2xl p-5 flex items-start justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Uji Restore &amp; RTO</p>
                    @php
                        $rt = $health['restore_test'];
                    @endphp
                    <p class="mt-2 font-serif text-xl font-semibold text-slate-900">
                        @if (is_array($rt) && ($rt['valid'] ?? false))
                            <span class="text-emerald-700">{{ $rt['duration_seconds'] }} dtk</span>
                        @elseif (is_array($rt))
                            <span class="text-rose-700">Gagal</span>
                        @else
                            <span class="text-amber-700">Belum Diuji</span>
                        @endif
                    </p>
                    <p class="mt-1 text-xs text-slate-500">
                        @if (is_array($rt) && !empty($rt['tested_at']))
                            Target RTO {{ $health['rto_hours'] }} jam &bull; {{ \Illuminate\Support\Carbon::parse($rt['tested_at'])->format('d M H:i') }} WIB.
                        @else
                            Target RTO maks. {{ $health['rto_hours'] }} jam (uji mingguan).
                        @endif
                    </p>
                </div>
                <span class="w-10 h-10 rounded-xl bg-emerald-50 border border-emerald-200 flex items-center justify-center text-emerald-600 shrink-0">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                </span>
            </div>

            <div class="rtb-reveal rtb-stagger-4 rtb-card rtb-card-hover rounded-2xl p-5 flex items-start justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Batas Penyimpanan</p>
                    <p class="mt-2 font-serif text-xl font-semibold text-slate-900">
                        Maks. {{ $policy['max_backups'] }} Arsip
                    </p>
                    <p class="mt-1 text-xs text-slate-500">
                        Disimpan hingga {{ $policy['retention_days'] }} hari (RPO {{ $health['rpo_hours'] }}j).
                    </p>
                </div>
                <span class="w-10 h-10 rounded-xl bg-amber-50 border border-amber-200 flex items-center justify-center text-amber-600 shrink-0">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M20.25 7.5l-.625 10.632a2.25 2.25 0 01-2.247 2.118H6.622a2.25 2.25 0 01-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125z" />
                    </svg>
                </span>
            </div>
        </div>

        {{-- Laporan Hasil Uji Restore Terisolasi --}}
        @if (session('restore_test_report'))
            @php
                $rtReport = session('restore_test_report');
            @endphp
            <div class="rtb-card rounded-2xl p-5 border {{ $rtReport['valid'] ? 'border-emerald-200 bg-emerald-50/40' : 'border-rose-200 bg-rose-50/40' }}">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider {{ $rtReport['valid'] ? 'text-emerald-700' : 'text-rose-700' }}">
                            Hasil Uji Restore Terisolasi
                        </p>
                        <p class="mt-0.5 font-mono text-sm font-semibold text-slate-900">{{ $rtReport['filename'] }}</p>
                    </div>
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold {{ $rtReport['valid'] ? 'bg-emerald-100 text-emerald-800 border border-emerald-200' : 'bg-rose-100 text-rose-800 border border-rose-200' }}">
                        {{ $rtReport['valid'] ? "TERPULIHKAN ({$rtReport['tables_verified']} tabel, {$rtReport['total_records_verified']} baris, {$rtReport['duration_seconds']} dtk)" : 'UJI RESTORE GAGAL' }}
                    </span>
                </div>
                @if (!empty($rtReport['errors']))
                    <ul class="mt-3 list-disc list-inside space-y-1 text-xs text-rose-700">
                        @foreach ($rtReport['errors'] as $err)
                            <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif

        {{-- Laporan Hasil Pemeriksaan Hash & Keaslian --}}
        @if (session('verification_report'))
            @php
                $report = session('verification_report');
            @endphp
            <div class="rtb-card rounded-2xl p-5 sm:p-6 border {{ $report['valid'] ? 'border-emerald-200 bg-emerald-50/40' : 'border-rose-200 bg-rose-50/40' }}">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pb-4 border-b {{ $report['valid'] ? 'border-emerald-200' : 'border-rose-200' }}">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider {{ $report['valid'] ? 'text-emerald-700' : 'text-rose-700' }}">
                            Laporan Verifikasi 3 Lapis
                        </p>
                        <h2 class="mt-0.5 font-serif text-base sm:text-lg font-semibold text-slate-900 font-mono break-all">
                            {{ $report['filename'] }}
                        </h2>
                    </div>

                    @if ($report['valid'])
                        <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-emerald-100 text-emerald-800 border border-emerald-200 shrink-0">
                            ASLI &amp; UTUH
                        </span>
                    @else
                        <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-rose-100 text-rose-800 border border-rose-200 shrink-0">
                            TIDAK VALID / TERINDIKASI MODIFIKASI
                        </span>
                    @endif
                </div>

                <div class="mt-4 grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 text-xs">
                    <div class="lg:col-span-2 rounded-xl bg-white/80 border border-slate-200 p-3.5">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-semibold uppercase tracking-wider text-slate-500">SHA-256 File (.zip)</span>
                            @if (!empty($report['archive_sha256']))
                                <button type="button"
                                        data-copy-text="{{ $report['archive_sha256'] }}"
                                        class="px-2 py-0.5 rounded-md text-[11px] font-medium text-indigo-700 bg-indigo-50 hover:bg-indigo-100 border border-indigo-200">
                                    <span data-copy-label>Salin Hash</span>
                                </button>
                            @endif
                        </div>
                        <p class="mt-1.5 font-mono text-[11px] text-slate-800 break-all">
                            {{ $report['archive_sha256'] ?? '-' }}
                        </p>
                        @if ($report['expected_sha256'] !== null)
                            <div class="mt-2 flex items-center gap-2">
                                <span class="text-slate-500">Pembanding:</span>
                                @if ($report['sha256_matched'])
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                        Cocok
                                    </span>
                                @else
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-rose-50 text-rose-700 border border-rose-200">
                                        Tidak Cocok
                                    </span>
                                @endif
                            </div>
                        @endif
                    </div>

                    <div class="rounded-xl bg-white/80 border border-slate-200 p-3.5">
                        <span class="font-semibold uppercase tracking-wider text-slate-500">Tanda Tangan (HMAC)</span>
                        <p class="mt-1.5 font-semibold {{ $report['signature_valid'] ? 'text-emerald-700' : 'text-rose-700' }}">
                            {{ $report['signature_valid'] ? 'Valid — Asli buatan sistem ini' : 'Tidak Valid / Dipalsukan' }}
                        </p>
                        <p class="mt-1 text-slate-500">
                            Enkripsi: <span class="font-medium text-slate-700">{{ $report['encrypted'] ? ($report['encryption_algorithm'] ?: 'AES-256') : 'Standar' }}</span>
                        </p>
                    </div>

                    <div class="rounded-xl bg-white/80 border border-slate-200 p-3.5">
                        <span class="font-semibold uppercase tracking-wider text-slate-500">Komponen Internal</span>
                        <p class="mt-1.5 font-semibold text-slate-900">
                            {{ $report['checked_files'] }} berkas terverifikasi SHA-256
                        </p>
                        @if (is_array($report['manifest']))
                            <p class="mt-1 text-slate-500">
                                {{ number_format((int) ($report['manifest']['total_records'] ?? 0)) }} baris data &bull;
                                {{ (int) ($report['manifest']['cover_files_count'] ?? 0) }} sampul
                            </p>
                        @endif
                    </div>
                </div>

                @if (!empty($report['errors']))
                    <div class="mt-4 rounded-xl bg-white/90 border border-rose-200 p-3.5">
                        <p class="text-xs font-semibold text-rose-700">Detail Temuan Kegagalan:</p>
                        <ul class="mt-1.5 list-disc list-inside space-y-1 text-xs text-rose-700">
                            @foreach ($report['errors'] as $err)
                                <li>{{ $err }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        @endif

        {{-- Panel Buat Cadangan Baru --}}
        <div class="rtb-reveal rtb-stagger-5 rtb-card rounded-2xl p-5 sm:p-6">
            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                <div>
                    <h2 class="font-serif text-base sm:text-lg font-semibold text-slate-900">
                        Buat Cadangan Baru
                    </h2>
                    <p class="mt-1 text-xs sm:text-sm text-slate-600">
                        Simpan salinan basis data perpustakaan beserta seluruh sampul buku dalam satu arsip.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2.5">
                    <form method="POST" action="{{ route('admin.backups.store') }}" class="inline">
                        @csrf
                        <input type="hidden" name="type" value="full">
                        <button type="submit"
                                class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M20.25 7.5l-.625 10.632a2.25 2.25 0 01-2.247 2.118H6.622a2.25 2.25 0 01-2.247-2.118L3.75 7.5m8.25 3v6.75m0 0l-3-3m3 3l3-3M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125z" />
                            </svg>
                            <span>Buat Cadangan</span>
                        </button>
                    </form>

                    <form method="POST" action="{{ route('admin.backups.store') }}" class="inline">
                        @csrf
                        <input type="hidden" name="type" value="diff">
                        <button type="submit"
                                class="inline-flex items-center gap-1.5 px-3.5 py-2.5 rounded-xl text-xs font-semibold text-indigo-700 bg-indigo-50 hover:bg-indigo-100 border border-indigo-200"
                                title="Cadangkan perubahan sejak Full backup terakhir">
                            <span>Buat Differential</span>
                        </button>
                    </form>

                    @if (count($backups) > 0)
                        <form method="POST" action="{{ route('admin.backups.prune') }}" class="inline">
                            @csrf
                            <button type="submit"
                                    class="inline-flex items-center gap-1.5 px-3.5 py-2.5 rounded-xl text-xs font-medium text-slate-600 hover:text-slate-900 bg-white border border-slate-200 hover:bg-slate-50"
                                    title="Hapus arsip lama yang melebihi batas penyimpanan">
                                <span>Bersihkan Arsip Lama</span>
                            </button>
                        </form>
                    @endif
                </div>
            </div>
        </div>

        {{-- Panel Pengaturan Jadwal Otomatis --}}
        @php
            $currentBackupFreq = old('backup_frequency', $scheduleData['backup']['frequency']);
            $currentBackupStrategy = old('backup_strategy', $scheduleData['backup']['strategy'] ?? 'full_plus_diff');
        @endphp
        <div class="rtb-reveal rtb-stagger-6 rtb-card rounded-2xl p-5 sm:p-6">
            <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                <div>
                    <h2 class="font-serif text-base sm:text-lg font-semibold text-slate-900">
                        Pengaturan Jadwal Otomatis
                    </h2>
                    <p class="mt-1 text-xs sm:text-sm text-slate-600">
                        Atur frekuensi dan waktu pencadangan otomatis (basis data &amp; sampul buku, zona waktu WIB) serta pemeriksaan integritas harian.
                    </p>
                </div>

                <form method="POST"
                      action="{{ route('admin.backups.schedule.reset') }}"
                      class="inline shrink-0"
                      data-confirm="Kembalikan jadwal backup otomatis ke pengaturan bawaan?">
                    @csrf
                    @method('DELETE')
                    <button type="submit"
                            class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl text-xs font-medium text-slate-600 hover:text-slate-900 bg-white border border-slate-200 hover:bg-slate-50">
                        <span>Kembalikan Default</span>
                    </button>
                </form>
            </div>

            <form method="POST" action="{{ route('admin.backups.schedule.update') }}" class="mt-5 space-y-4">
                @csrf
                @method('PUT')

                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    {{-- 1. Jadwal Cadangan Otomatis (Basis Data + Sampul Buku) --}}
                    <div class="rounded-xl border border-slate-200 bg-slate-50/50 p-4 space-y-3">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <span class="text-sm font-semibold text-slate-900">Cadangan Otomatis</span>
                                <p class="text-[11px] text-slate-500">Mencakup basis data dan seluruh sampul buku.</p>
                            </div>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-emerald-50 text-emerald-700 border border-emerald-200 shrink-0">
                                Wajib Aktif
                            </span>
                        </div>

                        <div>
                            <label for="backup_strategy" class="block text-xs font-medium text-slate-600">Strategi Backup</label>
                            <select id="backup_strategy"
                                    name="backup_strategy"
                                    class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs shadow-sm">
                                <option value="full_plus_diff" @selected($currentBackupStrategy === 'full_plus_diff')>Full Mingguan + Differential Harian</option>
                                <option value="full_only" @selected($currentBackupStrategy === 'full_only')>Full Setiap Jadwal</option>
                            </select>
                            @error('backup_strategy')
                                <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="backup_frequency" class="block text-xs font-medium text-slate-600">Frekuensi</label>
                            <select id="backup_frequency"
                                    name="backup_frequency"
                                    data-schedule-frequency="backup"
                                    class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs shadow-sm">
                                <option value="every_six_hours" @selected($currentBackupFreq === 'every_six_hours')>Setiap 6 Jam</option>
                                <option value="twice_daily" @selected($currentBackupFreq === 'twice_daily')>Setiap 12 Jam (2x Sehari)</option>
                                <option value="daily" @selected($currentBackupFreq === 'daily')>Setiap Hari</option>
                                <option value="weekly" @selected($currentBackupFreq === 'weekly')>Mingguan</option>
                                <option value="monthly" @selected($currentBackupFreq === 'monthly')>Bulanan</option>
                            </select>
                            @error('backup_frequency')
                                <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label for="backup_time" class="block text-xs font-medium text-slate-600">Jam (WIB)</label>
                                <input id="backup_time"
                                       name="backup_time"
                                       type="time"
                                       required
                                       value="{{ old('backup_time', $scheduleData['backup']['time']) }}"
                                       class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2 font-mono text-xs shadow-sm">
                                @error('backup_time')
                                    <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                                @enderror
                            </div>

                            <div data-schedule-field="backup-weekly" class="{{ $currentBackupFreq === 'weekly' ? '' : 'hidden' }}">
                                <label for="backup_day_of_week" class="block text-xs font-medium text-slate-600">Hari</label>
                                <select id="backup_day_of_week"
                                        name="backup_day_of_week"
                                        class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs shadow-sm">
                                    @foreach ($daysOfWeek as $dayIndex => $dayLabel)
                                        <option value="{{ $dayIndex }}" @selected((int) old('backup_day_of_week', $scheduleData['backup']['day_of_week']) === $dayIndex)>{{ $dayLabel }}</option>
                                    @endforeach
                                </select>
                                @error('backup_day_of_week')
                                    <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                                @enderror
                            </div>

                            <div data-schedule-field="backup-monthly" class="{{ $currentBackupFreq === 'monthly' ? '' : 'hidden' }}">
                                <label for="backup_day_of_month" class="block text-xs font-medium text-slate-600">Tanggal</label>
                                <select id="backup_day_of_month"
                                        name="backup_day_of_month"
                                        class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs shadow-sm">
                                    @for ($day = 1; $day <= 28; $day++)
                                        <option value="{{ $day }}" @selected((int) old('backup_day_of_month', $scheduleData['backup']['day_of_month']) === $day)>Tanggal {{ $day }}</option>
                                    @endfor
                                </select>
                                @error('backup_day_of_month')
                                    <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>

                        <p class="text-[11px] text-slate-500">
                            Berikutnya: <span class="font-mono font-medium text-slate-700">{{ $scheduleData['backup']['next_run_at']->format('d M Y H:i') }} WIB</span>
                        </p>
                    </div>

                    {{-- 2. Verifikasi Otomatis & Retensi --}}
                    <div class="rounded-xl border border-slate-200 bg-slate-50/50 p-4 space-y-3">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <span class="text-sm font-semibold text-slate-900">Verifikasi Hash Harian</span>
                                <p class="text-[11px] text-slate-500">Memeriksa keutuhan arsip cadangan terbaru setiap hari.</p>
                            </div>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-emerald-50 text-emerald-700 border border-emerald-200 shrink-0">
                                Wajib Aktif
                            </span>
                        </div>

                        <div>
                            <label for="verify_time" class="block text-xs font-medium text-slate-600">Jam Pemeriksaan (WIB)</label>
                            <input id="verify_time"
                                   name="verify_time"
                                   type="time"
                                   required
                                   value="{{ old('verify_time', $scheduleData['verify']['time']) }}"
                                   class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2 font-mono text-xs shadow-sm">
                            @error('verify_time')
                                <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <label class="flex items-start gap-2 pt-1 text-xs text-slate-700 cursor-pointer">
                            <input type="checkbox"
                                   name="auto_prune"
                                   value="1"
                                   @checked((bool) old('auto_prune', $scheduleData['auto_prune']))
                                   class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                            <span>Bersihkan arsip lama otomatis saat jadwal berjalan (maks. {{ $policy['max_backups'] }} arsip / {{ $policy['retention_days'] }} hari).</span>
                        </label>

                        <p class="text-[11px] text-slate-500">
                            Berikutnya: <span class="font-mono font-medium text-slate-700">{{ $scheduleData['verify']['next_run_at']->format('d M Y H:i') }} WIB</span>
                        </p>
                    </div>
                </div>

                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pt-1">
                    <p class="text-xs text-slate-500">
                        Jadwal pencadangan dan pemeriksaan harian berjalan otomatis sesuai waktu WIB yang diatur.
                    </p>
                    <button type="submit"
                            class="inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm shrink-0">
                        <span>Simpan Jadwal</span>
                    </button>
                </div>
            </form>
        </div>

        {{-- Panel Cek Hash & Keaslian File Backup Eksternal --}}
        <div class="rtb-reveal rtb-stagger-6 rtb-card rounded-2xl p-5 sm:p-6">
            <div>
                <h2 class="font-serif text-base sm:text-lg font-semibold text-slate-900">
                    Cek Hash &amp; Keaslian File Backup
                </h2>
                <p class="mt-1 text-xs sm:text-sm text-slate-600">
                    Unggah file cadangan <span class="font-mono">.zip</span> untuk memastikan arsip asli dari sistem ini dan isinya masih utuh.
                </p>
            </div>

            <form method="POST" action="{{ route('admin.backups.verify-upload') }}" enctype="multipart/form-data" class="mt-4 grid grid-cols-1 lg:grid-cols-12 gap-3 items-start">
                @csrf
                <div class="lg:col-span-5">
                    <label for="backup_file" class="block text-xs font-semibold uppercase tracking-wider text-slate-600">
                        File Arsip Cadangan (.zip)
                    </label>
                    <input id="backup_file"
                           name="backup_file"
                           type="file"
                           accept=".zip,application/zip"
                           required
                           class="mt-1.5 block w-full text-sm text-slate-600 file:mr-3 file:py-2 file:px-3.5 file:rounded-xl file:border-0 file:text-xs file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100">
                    @error('backup_file')
                        <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="lg:col-span-5">
                    <label for="expected_sha256" class="block text-xs font-semibold uppercase tracking-wider text-slate-600">
                        Hash SHA-256 Pembanding (Opsional)
                    </label>
                    <input id="expected_sha256"
                           name="expected_sha256"
                           type="text"
                           value="{{ old('expected_sha256') }}"
                           maxlength="200"
                           placeholder="Tempel kode SHA-256 atau isi file .sha256"
                           class="mt-1.5 block w-full rounded-xl border border-slate-300 bg-slate-50/50 px-3.5 py-2 font-mono text-xs shadow-sm">
                    @error('expected_sha256')
                        <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="lg:col-span-2 lg:pt-5">
                    <button type="submit"
                            class="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm">
                        <span>Cek Keaslian</span>
                    </button>
                </div>
            </form>
        </div>

        {{-- Tabel Daftar Arsip Cadangan --}}
        <div class="rtb-reveal rtb-stagger-6 rtb-card rounded-2xl overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between gap-3">
                <div>
                    <h3 class="font-serif text-base font-semibold text-slate-900">
                        Daftar Arsip Cadangan
                    </h3>
                    <p class="text-xs text-slate-500">
                        Unduh salinan arsip secara berkala untuk disimpan di perangkat lain.
                    </p>
                </div>
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-slate-100 text-slate-700 shrink-0">
                    {{ count($backups) }} / {{ $policy['max_backups'] }} Arsip
                </span>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50">
                        <tr>
                            <th scope="col" class="px-5 py-3.5 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Nama Arsip</th>
                            <th scope="col" class="px-5 py-3.5 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Keamanan</th>
                            <th scope="col" class="px-5 py-3.5 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Isi Data</th>
                            <th scope="col" class="px-5 py-3.5 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Ukuran</th>
                            <th scope="col" class="px-5 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 bg-white">
                        @forelse ($backups as $backup)
                            <tr>
                                <td class="px-5 py-4">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-mono text-xs font-semibold text-slate-900">
                                            {{ $backup['filename'] }}
                                        </span>
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold uppercase {{ $backup['backup_type'] === 'diff' ? 'bg-indigo-50 text-indigo-700 border border-indigo-200' : 'bg-slate-100 text-slate-700 border border-slate-200' }}">
                                            {{ $backup['backup_type'] }}
                                        </span>
                                        @if (!empty($backup['offsite_replicated']))
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                Offsite 3-2-1
                                            </span>
                                        @endif
                                    </div>
                                    <div class="mt-0.5 text-xs text-slate-500">
                                        {{ $backup['created_at']->format('d M Y H:i:s') }} WIB &bull; oleh {{ $backup['created_by'] }}
                                        @if (!empty($backup['base_backup']))
                                            &bull; Basis: <span class="font-mono">{{ $backup['base_backup'] }}</span>
                                        @endif
                                    </div>
                                    @if (!empty($backup['sha256']))
                                        <div class="mt-1 flex items-center gap-1.5">
                                            <span class="font-mono text-[11px] text-slate-500" title="{{ $backup['sha256'] }}">
                                                SHA-256: {{ substr($backup['sha256'], 0, 12) }}...{{ substr($backup['sha256'], -8) }}
                                            </span>
                                            <button type="button"
                                                    data-copy-text="{{ $backup['sha256'] }}"
                                                    class="px-1.5 py-0.5 rounded text-[10px] font-medium text-slate-600 bg-slate-100 hover:bg-slate-200 border border-slate-200">
                                                <span data-copy-label>Salin</span>
                                            </button>
                                        </div>
                                    @endif
                                </td>
                                <td class="px-5 py-4 whitespace-nowrap">
                                    @if ($backup['encrypted'])
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-emerald-50 text-emerald-700 border border-emerald-200">
                                            Terenkripsi
                                        </span>
                                    @else
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-50 text-amber-800 border border-amber-200">
                                            Standar
                                        </span>
                                    @endif
                                </td>
                                <td class="px-5 py-4 whitespace-nowrap text-xs text-slate-600">
                                    <div>{{ number_format($backup['total_records']) }} data</div>
                                    <div class="text-slate-500">{{ $backup['cover_files_count'] }} sampul</div>
                                </td>
                                <td class="px-5 py-4 whitespace-nowrap font-mono text-xs text-slate-600">
                                    {{ $backup['size_formatted'] }}
                                </td>
                                <td class="px-5 py-4 whitespace-nowrap text-right">
                                    <div class="inline-flex items-center justify-end gap-2">
                                        <form method="POST" action="{{ route('admin.backups.verify', $backup['filename']) }}" class="inline">
                                            @csrf
                                            <button type="submit"
                                                    class="px-2.5 py-1.5 rounded-lg text-xs font-medium text-emerald-700 bg-emerald-50 hover:bg-emerald-100 border border-emerald-200"
                                                    title="Periksa keutuhan arsip">
                                                Periksa
                                            </button>
                                        </form>

                                        <form method="POST" action="{{ route('admin.backups.restore-test', $backup['filename']) }}" class="inline">
                                            @csrf
                                            <button type="submit"
                                                    class="px-2.5 py-1.5 rounded-lg text-xs font-medium text-sky-700 bg-sky-50 hover:bg-sky-100 border border-sky-200"
                                                    title="Uji restore aktual pada basis data terisolasi">
                                                Uji Restore
                                            </button>
                                        </form>

                                        <a href="{{ route('admin.backups.checksum', $backup['filename']) }}"
                                           class="px-2.5 py-1.5 rounded-lg text-xs font-mono font-medium text-slate-700 bg-slate-100 hover:bg-slate-200 border border-slate-200"
                                           title="Unduh file checksum SHA-256">
                                            .sha256
                                        </a>

                                        <a href="{{ route('admin.backups.download', $backup['filename']) }}"
                                           class="px-2.5 py-1.5 rounded-lg text-xs font-medium text-indigo-700 bg-indigo-50 hover:bg-indigo-100 border border-indigo-200"
                                           title="Unduh arsip cadangan">
                                            Unduh
                                        </a>

                                        @if ($allowUiDelete)
                                            <form method="POST" action="{{ route('admin.backups.destroy', $backup['filename']) }}"
                                                  class="inline"
                                                  data-confirm="Hapus arsip {{ $backup['filename'] }} secara permanen?">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit"
                                                        class="px-2.5 py-1.5 rounded-lg text-xs font-medium text-rose-700 bg-rose-50 hover:bg-rose-100 border border-rose-200">
                                                    Hapus
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-5 py-12 text-center text-slate-500">
                                    <p class="font-medium text-slate-700">Belum ada arsip cadangan.</p>
                                    <p class="mt-1 text-xs text-slate-500">Pilih tombol di atas untuk membuat cadangan pertama.</p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
