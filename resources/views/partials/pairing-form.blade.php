@php
    $pairing = session('pairing_result');
@endphp

<section id="pair-labels" class="card mt-6 overflow-hidden">
    <div class="card-header">
        <div>
            <p class="section-kicker">Scope 1 · Operational pairing</p>
            <h2 class="section-title">Combine / Pair Outer + Inner</h2>
        </div>
        <span class="badge badge-info">Ownership untouched</span>
    </div>

    <div class="grid gap-5 p-5 sm:p-6 lg:grid-cols-[1.1fr_0.9fr]">
        <form method="POST" action="{{ route('factory.pair-labels') }}" class="space-y-3">
            @csrf
            <div>
                <label for="pair-outer" class="label">Step 1 — Outer box serial / QR</label>
                <textarea id="pair-outer" name="outer_serial" rows="2" required class="input font-mono text-xs"
                    placeholder="DHK04-M01-B202611-000001|2026-11-01|2028-11-01">{{ old('outer_serial') }}</textarea>
            </div>
            <div>
                <label for="pair-inner" class="label">Step 2 — Inner seal signature</label>
                <textarea id="pair-inner" name="inner_serial" rows="3" required class="input font-mono text-xs"
                    placeholder="Base64 Ed25519 signature">{{ old('inner_serial') }}</textarea>
            </div>
            <div>
                <label for="pair-station" class="label">Station</label>
                <select id="pair-station" name="station_id" class="input">
                    <option value="qc_check">QC / Quality check</option>
                    <option value="labeling" selected>Labeling</option>
                    <option value="carton_packing">Carton packing</option>
                    <option value="dispatch">Dispatch</option>
                </select>
            </div>
            <button type="submit" class="btn btn-primary w-full">
                <x-icon name="key" class="h-4 w-4" />
                Verify pairing
            </button>
            <p class="text-[11px] leading-5 text-slate-500">
                The inner Ed25519 signature must verify against the exact outer serial. Pairing records
                <span class="font-mono">paired_at</span>, <span class="font-mono">paired_by</span> and the station only.
                It never claims, transfers or flags customer ownership.
            </p>
        </form>

        <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
            <p class="text-[10px] font-bold tracking-[0.12em] text-slate-500 uppercase">Pairing result</p>
            @if ($pairing)
                <div class="mt-3 rounded-lg border border-brand-200 bg-brand-50 p-3">
                    <p class="text-sm font-bold text-brand-800">PAIRING VERIFIED — MATCHED</p>
                    <dl class="mt-2 space-y-1 text-xs text-slate-700">
                        <div><span class="font-semibold">Outer:</span> <span
                                class="font-mono break-all">{{ $pairing['outer_serial'] }}</span></div>
                        <div><span class="font-semibold">PO:</span> {{ $pairing['po_number'] ?? '—' }}</div>
                        <div><span class="font-semibold">Factory / Machine / Batch:</span> {{ $pairing['factory_id'] }}
                            · {{ $pairing['machine_id'] }} · {{ $pairing['batch_id'] }}</div>
                        <div><span class="font-semibold">Unit:</span> {{ $pairing['unit_number'] }} · <span
                                class="font-semibold">Station:</span> {{ $pairing['station_id'] ?? '—' }}</div>
                        <div><span class="font-semibold">Paired at:</span>
                            {{ \Illuminate\Support\Carbon::parse($pairing['paired_at'])->format('d M Y, H:i:s') }}
                        </div>
                    </dl>
                    <p class="mt-2 text-[10px] font-semibold text-brand-800">affects_ownership = false</p>
                </div>
            @else
                <p class="mt-3 text-xs leading-6 text-slate-500">
                    No pairing checked in this session yet. A wrong inner/outer pair is rejected with
                    <span class="font-semibold text-red-700">PAIRING MISMATCH — WRONG INNER/OUTER LABEL PAIR</span>.
                </p>
            @endif
        </div>
    </div>
</section>
