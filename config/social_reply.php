<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Batas balasan Instagram
    |--------------------------------------------------------------------------
    | Nilai mengikuti batas publikasi Instagram Graph API. Batas publik kita
    | lebih ketat agar balasan tetap ringkas; tag @username tidak dihitung.
    */
    'instagram' => [
        'max_length' => (int) env('SOCIAL_REPLY_IG_MAX_LENGTH', 2200),
        'max_public_length' => (int) env('SOCIAL_REPLY_IG_MAX_PUBLIC_LENGTH', 1000),
        'max_hashtags' => (int) env('SOCIAL_REPLY_IG_MAX_HASHTAGS', 30),
        'max_urls' => (int) env('SOCIAL_REPLY_IG_MAX_URLS', 4),
        'max_extra_tags' => (int) env('SOCIAL_REPLY_IG_MAX_EXTRA_TAGS', 3),
    ],

    'facebook' => [
        'max_length' => (int) env('SOCIAL_REPLY_FB_MAX_LENGTH', 8000),
    ],

    'reopen_on_other_party' => (bool) env('SOCIAL_REOPEN_ON_OTHER_PARTY', true),

    /*
    |--------------------------------------------------------------------------
    | Pola teks yang tidak boleh tampil publik
    |--------------------------------------------------------------------------
    | Daftar ini sengaja berada di config agar bisa diperluas tanpa mengubah
    | validasi. Setiap pola memiliki pesan yang ditampilkan ke petugas.
    */
    'forbidden_patterns' => [
        [
            'key' => 'internal_route',
            'pattern' => '/(?:^|\s)(?:https?:\/\/\S+)?\/?(?:dashboard\/(?:admin|operator)\/)?incoming-reports\/\S*/i',
            'message' => 'Balasan publik tidak boleh berisi tautan atau path laporan internal.',
        ],
        [
            'key' => 'ticket_number',
            'pattern' => '/\b[A-Z]{1,3}-\d{4}\/\d{4,6}\/[A-Z0-9]+\b/i',
            'message' => 'Balasan publik tidak boleh berisi nomor tiket internal.',
        ],
        [
            'key' => 'prompt_markup',
            'pattern' => '/(```|~~~|<\/?[a-z][^>]*>|^\s{0,3}#{1,6}\s+\S|\bTemuan dari lapangan\b|\b(?:pages_manage_engagement|pages_read_engagement|instagram_business_account|business_management)\b)/im',
            'message' => 'Balasan mengandung markup prompt atau teks internal yang tidak boleh dikirim ke publik.',
        ],
    ],

    'invalid_target_message' => 'Komentar yang dibalas sudah dihapus atau tidak ditemukan di Instagram. Balasan tidak dikirim ulang.',

];
