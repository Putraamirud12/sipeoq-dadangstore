// Pindah data saat pilihan barang / nomor PO diganti
document.querySelectorAll('select[data-pilih]').forEach(function (pilihan) {
    pilihan.addEventListener('change', function () {
        var url = new URL(window.location.href);
        url.searchParams.set(pilihan.dataset.pilih, pilihan.value);
        window.location.href = url.toString();
    });
});

// Konfirmasi sebelum menghapus
document.querySelectorAll('[data-konfirmasi]').forEach(function (tautan) {
    tautan.addEventListener('click', function (e) {
        if (!confirm(tautan.dataset.konfirmasi)) e.preventDefault();
    });
});

// Tombol Unduh PDF
document.querySelectorAll('[data-cetak]').forEach(function (tombol) {
    tombol.addEventListener('click', function () { window.print(); });
});
