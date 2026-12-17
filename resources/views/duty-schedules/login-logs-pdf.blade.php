@component('recap.layouts.pdf', [
    'orientasi' => 'landscape',
    'marginHalaman' => '8mm',
    'title' => 'Log Login Pengguna - Melati BPS Provinsi Riau',
])
    @php
        $judulDokumen = 'LAPORAN LOG LOGIN PENGGUNA APLIKASI MELATI';
        $subjudulDokumen = $filterSummary;
    @endphp
    <style>
        th, td {
            white-space: normal;
            word-wrap: break-word;
            font-size: 7.5pt;
        }
        col.col-no { width: 3%; }
        col.col-nama { width: 14%; }
        col.col-role { width: 9%; }
        col.col-tgl { width: 9%; }
        col.col-login { width: 8%; }
        col.col-logout { width: 14%; }
        col.col-piket { width: 9%; }
        col.col-telat { width: 10%; }
        col.col-ip { width: 8%; }
        col.col-device { width: 10%; }
        col.col-status { width: 6%; }
        .status-ok { color: #065f46; font-weight: bold; }
        .status-fail { color: #991b1b; font-weight: bold; }
        .status-late { color: #92400e; font-weight: bold; }
        .print-bar {
            margin-bottom: 10px;
            display: flex;
            justify-content: flex-end;
            gap: 8px;
        }
        .print-bar button {
            padding: 6px 14px;
            font-size: 9pt;
            border: 1px solid #1e3a5f;
            background: #1e3a5f;
            color: #ffffff;
            border-radius: 4px;
            cursor: pointer;
        }
        @media print {
            .print-bar { display: none !important; }
        }
    </style>

    <div class="print-bar">
        <button type="button" onclick="window.print()">Cetak / Simpan PDF</button>
    </div>

    @include('recap.partials.letterhead', ['judulDokumen' => $judulDokumen, 'subjudulDokumen' => $subjudulDokumen])

    <table>
        <colgroup>
            <col class="col-no">
            <col class="col-nama">
            <col class="col-role">
            <col class="col-tgl">
            <col class="col-login">
            <col class="col-logout">
            <col class="col-piket">
            <col class="col-telat">
            <col class="col-ip">
            <col class="col-device">
            <col class="col-status">
        </colgroup>
        <thead>
            <tr>
                <th>No</th>
                <th>Nama</th>
                <th>Role</th>
                <th>Tanggal</th>
                <th>Jam Login (WIB)</th>
                <th>Waktu Logout (WIB)</th>
                <th>Status Piket</th>
                <th>Keterlambatan</th>
                <th>IP</th>
                <th>Perangkat</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $index => $row)
                <tr>
                    <td class="tengah">{{ $index + 1 }}</td>
                    <td>{{ $row['name'] }}</td>
                    <td class="tengah">{{ $row['role_label'] }}</td>
                    <td class="tengah">{{ $row['date_wib'] }}</td>
                    <td class="tengah">{{ $row['login_time_wib'] }}</td>
                    <td class="tengah">{{ $row['logout_display'] }}</td>
                    <td class="tengah">{{ $row['duty_status_label'] }}</td>
                    <td class="tengah {{ $row['is_late'] ? 'status-late' : '' }}">{{ $row['lateness_label'] }}</td>
                    <td class="tengah">{{ $row['ip_address'] }}</td>
                    <td>{{ $row['device'] }}</td>
                    <td class="tengah {{ $row['status'] === 'success' ? 'status-ok' : 'status-fail' }}">
                        {{ $row['status_label'] }}
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="11" class="tengah">Tidak ada data log login untuk bulan dan filter yang dipilih.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <p class="keterangan">
        Dicetak pada {{ $printedAt }} · Zona waktu: Asia/Jakarta (WIB) · Total data: {{ count($rows) }} baris.
    </p>

    <script>
        if (!window.matchMedia || !window.matchMedia('print').matches) {
            window.addEventListener('load', function () {
                setTimeout(function () { window.print(); }, 250);
            });
        }
    </script>
@endcomponent
