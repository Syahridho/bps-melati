<?php

return [
    'app_name' => env('LEGAL_APP_NAME', 'Melati (Aplikasi Pelaporan)'),
    'organization' => env('LEGAL_ORGANIZATION', 'BPS Provinsi Riau'),
    'contact_email' => env('LEGAL_CONTACT_EMAIL', 'bps1400@bps.go.id'),
    'deletion_days' => (int) env('LEGAL_DELETION_DAYS', 30),
    'updated_at' => env('LEGAL_UPDATED_AT', '2026-12-09'),

    'documents' => [
        'privacy-policy' => [
            'slug' => 'privacy-policy',
            'route_name' => 'legal.privacy',
            'title' => 'Kebijakan Privasi',
            'description' => 'Kebijakan Privasi Melati (Aplikasi Pelaporan) mengenai pengumpulan, penggunaan, penyimpanan, dan perlindungan data pelapor serta pengguna.',
            'updated_at' => env('LEGAL_UPDATED_AT', '2026-12-09'),
            'sections' => [
                [
                    'id' => 'pendahuluan',
                    'heading' => '1. Pendahuluan & Ruang Lingkup',
                    'paragraphs' => [
                        'Kebijakan Privasi ini menjelaskan bagaimana :organization mengelola data pribadi melalui :app_name dalam penyelenggaraan layanan konsultasi statistik, pengaduan, aspirasi, dan permintaan informasi publik.',
                        'Dengan menggunakan layanan pelaporan atau berinteraksi melalui kanal resmi yang terhubung dengan :app_name, Anda memahami dan menyetujui praktik pengelolaan data sebagaimana dijelaskan dalam dokumen ini.',
                    ],
                ],
                [
                    'id' => 'data-dikumpulkan',
                    'heading' => '2. Data yang Dikumpulkan',
                    'paragraphs' => [
                        'Kami hanya mengumpulkan data yang diperlukan untuk memproses laporan, pertanyaan, dan komunikasi layanan publik:',
                    ],
                    'list' => [
                        'Komentar, pesan, atau balasan yang dikirimkan melalui kanal media sosial resmi yang terhubung.',
                        'Nama tampilan (display name) dan ID pengguna atau username dari platform terkait.',
                        'Isi laporan, pengaduan, aspirasi, permintaan informasi, beserta lampiran yang disertakan.',
                        'Data kontak (seperti alamat email atau nomor WhatsApp) apabila diberikan secara sukarela oleh pelapor.',
                    ],
                ],
                [
                    'id' => 'tujuan-penggunaan',
                    'heading' => '3. Tujuan Penggunaan Data',
                    'paragraphs' => [
                        'Data yang terkumpul digunakan secara terbatas untuk keperluan pelayanan publik dan operasional sistem:',
                    ],
                    'list' => [
                        'Menanggapi pertanyaan, permintaan informasi, aspirasi, serta pengaduan masyarakat secara tepat dan terstruktur.',
                        'Melakukan tindak lanjut internal, penugasan petugas, dan pemantauan penyelesaian laporan.',
                        'Menyusun rekapitulasi dan evaluasi kualitas layanan tanpa mempublikasikan identitas pribadi pelapor.',
                    ],
                ],
                [
                    'id' => 'pembagian-data',
                    'heading' => '4. Dasar Pemrosesan & Pembagian Data',
                    'paragraphs' => [
                        ':organization tidak pernah menjual, menyewakan, atau memperdagangkan data pribadi pelapor kepada pihak ketiga mana pun.',
                        'Data hanya dapat diakses oleh petugas berwenang sesuai peran tugasnya dan tidak dibagikan ke pihak luar, kecuali apabila diwajibkan oleh ketentuan peraturan perundang-undangan yang berlaku di Indonesia.',
                    ],
                ],
                [
                    'id' => 'integrasi-pihak-ketiga',
                    'heading' => '5. Integrasi Pihak Ketiga (Meta / Facebook / Instagram)',
                    'paragraphs' => [
                        ':app_name terintegrasi dengan API resmi Meta (Facebook dan Instagram) serta layanan media sosial resmi lainnya untuk menarik komentar publik pada akun resmi instansi dan mengirimkan balasan resmi dari petugas.',
                        'Izin akses (permissions) yang digunakan terbatas pada pembacaan komentar/postingan halaman resmi dan pengiriman balasan tanggapan layanan (seperti pages_read_engagement, pages_manage_engagement, serta izin komentar Instagram terkait). Kami tidak mengakses pesan pribadi yang berada di luar cakupan izin resmi tersebut.',
                    ],
                ],
                [
                    'id' => 'penyimpanan-keamanan',
                    'heading' => '6. Penyimpanan & Keamanan Data',
                    'paragraphs' => [
                        'Seluruh data disimpan pada infrastruktur server yang dikelola dengan kontrol akses berbasis peran (role-based access control), pencatatan audit (audit log), serta enkripsi untuk kredensial integrasi dan komunikasi jaringan (HTTPS).',
                    ],
                ],
                [
                    'id' => 'masa-retensi',
                    'heading' => '7. Masa Retensi Data',
                    'paragraphs' => [
                        'Data laporan dan tanggapan disimpan selama diperlukan untuk penyelesaian layanan, pemenuhan akuntabilitas pelayanan publik, serta kewajiban kearsipan instansi sesuai ketentuan yang berlaku.',
                    ],
                ],
                [
                    'id' => 'hak-pengguna',
                    'heading' => '8. Hak Pengguna',
                    'paragraphs' => [
                        'Anda berhak untuk:',
                    ],
                    'list' => [
                        'Meminta akses atau informasi mengenai data Anda yang tersimpan dalam sistem.',
                        'Meminta koreksi atas data yang tidak akurat atau perlu diperbarui.',
                        'Mengajukan permintaan penghapusan data pribadi sesuai prosedur pada halaman Penghapusan Data.',
                    ],
                ],
                [
                    'id' => 'perubahan-kebijakan',
                    'heading' => '9. Perubahan Kebijakan',
                    'paragraphs' => [
                        'Kebijakan Privasi ini dapat diperbarui sewaktu-waktu mengikuti perkembangan layanan atau ketentuan hukum yang berlaku. Tanggal pembaruan terakhir selalu dicantumkan pada bagian atas halaman ini.',
                    ],
                ],
                [
                    'id' => 'kontak',
                    'heading' => '10. Kontak',
                    'paragraphs' => [
                        'Apabila Anda memiliki pertanyaan atau permintaan terkait privasi dan pengelolaan data pribadi, silakan menghubungi :organization melalui email resmi :contact_email.',
                    ],
                ],
            ],
        ],

        'terms' => [
            'slug' => 'terms',
            'route_name' => 'legal.terms',
            'title' => 'Syarat & Ketentuan Layanan',
            'description' => 'Syarat dan Ketentuan penggunaan layanan Melati (Aplikasi Pelaporan) oleh pelapor dan pengguna kanal resmi.',
            'updated_at' => env('LEGAL_UPDATED_AT', '2026-12-09'),
            'sections' => [
                [
                    'id' => 'penerimaan-syarat',
                    'heading' => '1. Penerimaan Syarat',
                    'paragraphs' => [
                        'Dengan mengakses, mengirimkan laporan, atau berinteraksi melalui :app_name maupun kanal resmi :organization yang terhubung, Anda menyatakan telah membaca, memahami, dan menyetujui untuk terikat pada Syarat & Ketentuan ini.',
                    ],
                ],
                [
                    'id' => 'deskripsi-layanan',
                    'heading' => '2. Deskripsi Layanan',
                    'paragraphs' => [
                        ':app_name adalah sistem pengelolaan konsultasi, pengaduan, aspirasi, dan permintaan informasi publik yang dikelola oleh :organization untuk menerima, mengklasifikasikan, dan menindaklanjuti masukan masyarakat dari berbagai kanal resmi.',
                    ],
                ],
                [
                    'id' => 'penggunaan-diperbolehkan',
                    'heading' => '3. Penggunaan yang Diperbolehkan & Dilarang',
                    'paragraphs' => [
                        'Pengguna wajib menggunakan layanan secara jujur, santun, dan sesuai tujuan pelayanan publik. Pengguna dilarang:',
                    ],
                    'list' => [
                        'Mengirimkan informasi palsu, fitnah, ujaran kebencian, atau konten yang melanggar hukum.',
                        'Melakukan spam, pengiriman berulang secara otomatis (bot), atau upaya mengganggu ketersediaan sistem.',
                        'Menyalahgunakan data atau menyamar sebagai pihak lain tanpa hak.',
                    ],
                ],
                [
                    'id' => 'konten-pengguna',
                    'heading' => '4. Konten Pengguna',
                    'paragraphs' => [
                        'Pengguna bertanggung jawab penuh atas kebenaran informasi dan lampiran yang disampaikan. Dengan mengirimkan laporan atau komentar pada kanal resmi, Anda memberikan kewenangan kepada :organization untuk memproses, mendokumentasikan, dan menanggapi konten tersebut dalam rangka pelayanan publik.',
                    ],
                ],
                [
                    'id' => 'batasan-tanggung-jawab',
                    'heading' => '5. Batasan Tanggung Jawab',
                    'paragraphs' => [
                        ':organization berupaya menjaga ketersediaan dan ketepatan layanan sebaik mungkin. Namun, kami tidak bertanggung jawab atas gangguan sementara yang disebabkan oleh kendala jaringan, pemeliharaan sistem, atau gangguan layanan pihak ketiga (seperti platform media sosial eksternal).',
                    ],
                ],
                [
                    'id' => 'perubahan-layanan',
                    'heading' => '6. Perubahan Layanan & Ketentuan',
                    'paragraphs' => [
                        ':organization berhak memperbarui fitur layanan maupun isi Syarat & Ketentuan ini kapan saja sesuai kebutuhan operasional dan peraturan yang berlaku.',
                    ],
                ],
                [
                    'id' => 'hukum-berlaku',
                    'heading' => '7. Hukum yang Berlaku',
                    'paragraphs' => [
                        'Syarat & Ketentuan ini diatur dan ditafsirkan berdasarkan hukum Negara Kesatuan Republik Indonesia.',
                    ],
                ],
                [
                    'id' => 'kontak',
                    'heading' => '8. Kontak',
                    'paragraphs' => [
                        'Pertanyaan mengenai Syarat & Ketentuan ini dapat disampaikan kepada :organization melalui email :contact_email.',
                    ],
                ],
            ],
        ],

        'data-deletion' => [
            'slug' => 'data-deletion',
            'route_name' => 'legal.data-deletion',
            'title' => 'Penghapusan Data Pengguna',
            'description' => 'Prosedur resmi permintaan penghapusan data pengguna dari Melati (Aplikasi Pelaporan) dan kanal yang terhubung.',
            'updated_at' => env('LEGAL_UPDATED_AT', '2026-12-09'),
            'sections' => [
                [
                    'id' => 'hak-penghapusan',
                    'heading' => '1. Hak Penghapusan Data',
                    'paragraphs' => [
                        ':organization menghormati hak setiap pelapor dan pengguna kanal media sosial untuk mengajukan penghapusan data pribadi yang tercatat di :app_name.',
                        'Permintaan penghapusan data diproses melalui verifikasi resmi guna memastikan bahwa permohonan diajukan oleh pemilik akun atau pihak yang berhak.',
                    ],
                    'callout' => [
                        'variant' => 'warning',
                        'title' => 'Pengecualian Kewajiban Hukum & Arsip',
                        'body' => 'Data atau catatan tertentu yang wajib disimpan berdasarkan peraturan perundang-undangan, kepentingan audit pemerintahan, atau ketentuan kearsipan instansi dapat dikecualikan dari penghapusan sebagian atau seluruhnya sesuai batas hukum yang berlaku.',
                    ],
                ],
                [
                    'id' => 'prosedur',
                    'heading' => '2. Prosedur Pengajuan Penghapusan Data',
                    'paragraphs' => [
                        'Ikuti langkah-langkah berikut untuk mengajukan penghapusan data Anda secara resmi:',
                    ],
                ],
            ],
            'steps' => [
                [
                    'number' => 1,
                    'title' => 'Kirim Email Permohonan Resmi',
                    'description' => 'Kirimkan email ke :contact_email dengan subjek "Permintaan Penghapusan Data".',
                ],
                [
                    'number' => 2,
                    'title' => 'Sertakan Identitas Akun & Tautan Terkait',
                    'description' => 'Cantumkan nama akun atau ID pengguna Facebook/Instagram Anda beserta tautan (URL) atau tangkapan layar komentar/pesan yang ingin dihapus.',
                ],
                [
                    'number' => 3,
                    'title' => 'Verifikasi Identitas Pemohon',
                    'description' => 'Tim :organization akan memverifikasi kepemilikan akun dan mencocokkan data yang tersimpan dalam sistem :app_name.',
                ],
                [
                    'number' => 4,
                    'title' => 'Penghapusan & Konfirmasi Resmi',
                    'description' => 'Data yang memenuhi syarat akan dihapus atau dianonimkan maksimal dalam :deletion_days hari kerja setelah verifikasi selesai, dan Anda akan menerima email konfirmasi.',
                ],
            ],
            'mailto_subject' => 'Permintaan Penghapusan Data',
        ],
    ],
];
