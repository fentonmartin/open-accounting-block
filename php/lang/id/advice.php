<?php
declare(strict_types=1);

// Saran berbahasa sederhana untuk pemeriksaan kesehatan buku besar (Indonesia). Kuncinya sama dengan php/lang/en/advice.php.
// :count adalah jumlah temuan pada pemeriksaan itu, :amount nilai uang yang terlibat bila bisa dihitung.
// Ditulis untuk pemilik usaha yang tidak paham akuntansi; akuntan dapat meninjaunya di sini tanpa menyentuh kode.
return [
    'summary' => [
        'green' => 'Tidak ada masalah. Buku Anda konsisten pada semua yang diperiksa.',
        'yellow' => 'Ada beberapa hal yang perlu dilihat. Tidak ada yang rusak, tetapi laporan mungkin belum bisa dipercaya sampai hal itu diselesaikan.',
        'red' => 'Ada yang salah di buku Anda. Laporan bisa meleset sampai hal itu diperbaiki.',
    ],
    'generic' => [
        'title' => 'Pemeriksaan: :check',
        'what' => ':count hal perlu dilihat.',
        'why' => 'Penyebab yang lazim adalah data hasil impor, perubahan langsung di database, atau posting yang berhenti di tengah jalan.',
        'impact' => 'Laporan bisa tidak sesuai dengan dokumen Anda sampai hal ini diselesaikan.',
        'how' => 'Buka daftarnya dan bandingkan setiap butir dengan dokumen asalnya.',
    ],
    'fixes' => [
        'reclassify' => 'Pindahkan nilainya ke akun yang benar (menambah jurnal koreksi; tidak ada yang dihapus)',
        'reverse' => 'Balik jurnal yang tersisa (menambah jurnal pembalik; tidak ada yang dihapus)',
        'recalculate' => 'Hitung ulang harga pokok penjualan pada transaksi itu',
        'review' => 'Perlu keputusan orang; bagikan ke akuntan Anda',
        'repost' => 'Posting ulang (ditampilkan dulu; menambah jurnal, tidak menghapus)',
        'resave' => 'Buka dokumennya dan simpan ulang supaya diposting',
    ],
    'causes' => [
        'auto_journal_off' => 'Posting otomatis dimatikan, sehingga dokumen baru tidak diposting.',
        'posting_failed' => 'Posting gagal atau terlewat. Aplikasi tetap berjalan saat posting gagal, jadi cari pesan kesalahannya di log aplikasi.',
    ],
    'checks' => [
        'unbalanced' => [
            'title' => 'Jurnal yang tidak seimbang',
            'what' => ':count jurnal punya total debit yang tidak sama dengan total kredit.',
            'why' => 'Mesin menolak jurnal seperti ini saat dibuat, jadi biasanya asalnya dari impor lama, perubahan langsung di database, atau proses yang berhenti di tengah jalan. Buku yang tidak seimbang tidak bisa dipercaya untuk laba maupun neraca.',
            'impact' => 'Selisihnya sekitar :amount.',
            'how' => 'Buka jurnalnya dan tentukan sisi mana yang benar, biasanya dengan melihat dokumen asalnya, lalu perbaiki dengan jurnal baru. Sisi yang benar harus diputuskan orang, jadi bagikan temuan ini ke akuntan Anda.',
        ],
        'missing_account' => [
            'title' => 'Jurnal menunjuk akun yang tidak ada',
            'what' => ':count baris jurnal memakai akun yang sudah dihapus, tidak dikenal, atau milik perusahaan lain.',
            'why' => 'Akun dihapus atau diganti setelah transaksi diposting ke sana, atau datanya berasal dari impor.',
            'impact' => 'Nilai pada baris itu tidak muncul di akun mana pun pada laporan.',
            'how' => 'Pindahkan baris itu ke akun yang benar dengan koreksi pindah akun. Jurnal koreksi ditambahkan; jurnal lama tetap ada.',
        ],
        'header_posting' => [
            'title' => 'Transaksi diposting di akun induk',
            'what' => ':count akun induk, yang seharusnya hanya mengelompokkan sub-akunnya, menerima transaksi langsung.',
            'why' => 'Akun induk seharusnya hanya menjumlahkan sub-akunnya. Nilai yang diposting di induk bisa terhitung dua kali atau hilang di laporan.',
            'impact' => 'Akun induk itu memuat sekitar :amount.',
            'how' => 'Pindahkan posting ke sub-akun yang tepat dengan koreksi pindah akun.',
        ],
        'type_mismatch' => [
            'title' => 'Sub-akun berjenis lain dari induknya',
            'what' => ':count sub-akun berjenis lain dari induknya, misalnya beban di bawah aset.',
            'why' => 'Induk yang dipilih salah saat akun dibuat.',
            'impact' => 'Nilainya berpindah antara neraca dan laporan laba rugi.',
            'how' => 'Ubah induk atau jenis akunnya. Tanyakan dulu ke akuntan Anda karena ini mengubah laporan.',
        ],
        'orphan_posting' => [
            'title' => 'Jurnal tersisa dari dokumen yang sudah dihapus',
            'what' => ':count dokumen sudah dihapus tetapi jurnalnya masih ada di buku.',
            'why' => 'Dokumen dihapus saat posting otomatis mati, atau penghapusan gagal membalik jurnalnya.',
            'impact' => 'Sekitar :amount masih terhitung di laporan tanpa dokumen di baliknya.',
            'how' => 'Balik jurnal dokumen itu. Ini menambah jurnal pembalik; tidak ada yang dihapus.',
        ],
        'wrong_side' => [
            'title' => 'Saldo di sisi yang tidak wajar',
            'what' => ':count akun bersaldo negatif, misalnya persediaan atau piutang di bawah nol.',
            'why' => 'Yang keluar lebih besar dari yang masuk, sering karena dokumen belum diposting atau urutan input terbalik.',
            'impact' => 'Neraca menampilkan angka yang tidak mungkin benar (sekitar :amount).',
            'how' => 'Lihat transaksi terakhir pada akun itu. Sering selesai dengan memposting dokumen yang terlewat.',
        ],
        'inventory_source' => [
            'title' => 'Persediaan tersentuh jenis transaksi yang salah',
            'what' => ':count jenis transaksi yang seharusnya tidak menyentuh persediaan meninggalkan saldo di sana.',
            'why' => 'Transaksi non-stok, seperti biaya atau pembayaran, diposting ke akun persediaan.',
            'impact' => 'Nilai persediaan di neraca meleset sekitar :amount.',
            'how' => 'Pindahkan nilainya ke akun yang seharusnya dengan koreksi pindah akun, lalu cocokkan persediaan dengan nilai stok.',
        ],
        'inventory_gap' => [
            'title' => 'Persediaan di buku berbeda dari stok',
            'what' => 'Akun persediaan tidak sama dengan nilai stok yang ada.',
            'why' => 'Stok berubah tanpa jurnal, atau jurnal diposting tanpa pergerakan stok.',
            'impact' => 'Nilai persediaan di neraca meleset sekitar :amount.',
            'how' => 'Cari selisihnya dengan melihat pergerakan stok terakhir, lalu posting koreksi agar keduanya sama.',
        ],
        'sale_cost_short' => [
            'title' => 'Harga pokok penjualan terlalu rendah',
            'what' => ':count penjualan diposting dengan harga pokok lebih rendah dari yang didapat sekarang.',
            'why' => 'Penjualan terjadi sebelum pembelian atau sebelum harga pokok diketahui, dan tidak ada yang mengoreksinya setelah itu.',
            'impact' => 'Laba terlalu tinggi sekitar :amount.',
            'how' => 'Hitung ulang harga pokok pada penjualan itu. Jurnal lama dibalik dan yang baru diposting pada tanggal penjualan.',
        ],
        'missing_posting' => [
            'title' => 'Dokumen tanpa jurnal',
            'what' => ':count dokumen (penjualan, pembelian, pembayaran, biaya, dan sejenisnya) ada di sistem tetapi tidak ada di buku.',
            'why' => 'Posting terjadi setelah dokumen disimpan dan tidak pernah menghalangi kasir. Bila gagal, atau posting otomatis sedang mati saat itu, dokumen tidak masuk ke buku.',
            'impact' => 'Sekitar :amount transaksi tidak ada di laporan, sehingga laba, kas, dan neraca bisa meleset sebesar itu.',
            'how' => 'Periksa penyebabnya di atas. Untuk penjualan, pembelian, dan biaya, aplikasi bisa memostingnya ulang setelah menunjukkan apa yang akan berubah. Untuk dokumen lain, buka satu per satu lalu simpan ulang.',
        ],
    ],
];
