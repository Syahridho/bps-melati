<?php

return [
    // Nilai rating yang diberikan saat tiket ditutup otomatis.
    'rating' => 5,

    // Bila true, rating otomatis tetap diberikan walaupun fitur
    // "Penilaian Pelapor" (rating_enabled) sedang OFF. Default false agar
    // perilaku konsisten dengan fitur penilaian.
    'rating_ignores_toggle' => (bool) env('AUTO_CLOSE_RATING_IGNORES_TOGGLE', false),
];
