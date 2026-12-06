<?php

/*
|--------------------------------------------------------------------------
| Jadwal Operator (Piket)
|--------------------------------------------------------------------------
|
| Konfigurasi jam piket per hari (ISO weekday: 1 = Senin ... 7 = Minggu),
| toleransi keterlambatan, dan TTL cache Redis. Jangan menulis jam piket
| langsung di komponen frontend.
|
*/

return [

    'timezone' => env('DUTY_TIMEZONE', 'Asia/Jakarta'),

    // Hari yang punya jadwal piket. Sabtu/Minggu nonaktif.
    'work_days' => [1, 2, 3, 4, 5],

    // Jam piket per ISO weekday. Jumat pulang 16:30.
    'hours' => [
        1 => ['start' => '07:30', 'end' => '16:00'],
        2 => ['start' => '07:30', 'end' => '16:00'],
        3 => ['start' => '07:30', 'end' => '16:00'],
        4 => ['start' => '07:30', 'end' => '16:00'],
        5 => ['start' => '07:30', 'end' => '16:30'],
    ],

    // Operator dianggap terlambat setelah jam mulai + toleransi ini.
    'late_tolerance_minutes' => (int) env('DUTY_LATE_TOLERANCE_MINUTES', 10),

    // TTL cache (detik). Data harian memakai TTL sampai akhir hari.
    'cache' => [
        'week_ttl' => (int) env('DUTY_WEEK_CACHE_TTL', 3600),
        'holidays_ttl' => (int) env('DUTY_HOLIDAY_CACHE_TTL', 86400),
        'leaves_ttl' => (int) env('DUTY_LEAVE_CACHE_TTL', 1800),
        'calendar_ttl' => (int) env('DUTY_CALENDAR_CACHE_TTL', 1800),
    ],

    // Kalender operator.
    'calendar' => [
        // Tampilkan nama operator lain yang bertugas di tanggal tersebut.
        // Detail cuti operator lain tidak pernah dikirim, apa pun nilainya.
        'show_other_operators' => filter_var(env('DUTY_CALENDAR_SHOW_OTHER_OPERATORS', true), FILTER_VALIDATE_BOOL),
    ],

    // Lock Redis per tanggal saat assign/ganti operator.
    'lock_seconds' => (int) env('DUTY_LOCK_SECONDS', 10),
    'lock_wait_seconds' => (int) env('DUTY_LOCK_WAIT_SECONDS', 5),

];
