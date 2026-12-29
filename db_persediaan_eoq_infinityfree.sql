-- Database SIPEOQ - Dadang Store (Versi Deploy InfinityFree)
-- Aman diimpor ulang di phpMyAdmin hosting (memakai DROP TABLE IF EXISTS).
-- Semua tabel menggunakan ENGINE=MyISAM, TANPA FOREIGN KEY, TRIGGER, VIEW,
-- PROCEDURE, FUNCTION, EVENT, DEFINER, CREATE DATABASE, atau USE.

DROP TABLE IF EXISTS `detail_po`;
DROP TABLE IF EXISTS `pesanan_pembelian`;
DROP TABLE IF EXISTS `hasil_eoq`;
DROP TABLE IF EXISTS `transaksi_stok`;
DROP TABLE IF EXISTS `barang`;
DROP TABLE IF EXISTS `pemasok`;
DROP TABLE IF EXISTS `pengguna`;

CREATE TABLE `pengguna` (
  `id_pengguna` VARCHAR(20) NOT NULL,
  `nama` VARCHAR(100) NOT NULL,
  `username` VARCHAR(50) NOT NULL,
  `password_hash` CHAR(64) NOT NULL,
  `peran` ENUM('admin_gudang','penjualan','pembelian','pemilik') NOT NULL,
  PRIMARY KEY (`id_pengguna`),
  UNIQUE KEY `uq_pengguna_username` (`username`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pemasok` (
  `id_pemasok` VARCHAR(20) NOT NULL,
  `nama_pemasok` VARCHAR(100) NOT NULL,
  `alamat` VARCHAR(200) NOT NULL,
  `no_telepon` VARCHAR(30) NOT NULL,
  `lead_time` INT NOT NULL DEFAULT 3,
  PRIMARY KEY (`id_pemasok`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `barang` (
  `id_barang` VARCHAR(20) NOT NULL,
  `id_pemasok` VARCHAR(20) NOT NULL,
  `nama_barang` VARCHAR(100) NOT NULL,
  `kategori` VARCHAR(50) NOT NULL DEFAULT 'Sembako',
  `satuan` VARCHAR(30) NOT NULL,
  `harga_beli` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `stok` INT NOT NULL DEFAULT 0,
  `biaya_pesan` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `biaya_simpan` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `safety_stock` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id_barang`),
  KEY `idx_barang_pemasok` (`id_pemasok`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `transaksi_stok` (
  `id_transaksi` VARCHAR(20) NOT NULL,
  `id_barang` VARCHAR(20) NOT NULL,
  `id_pengguna` VARCHAR(20) NOT NULL,
  `tanggal` DATE NOT NULL,
  `jenis` ENUM('masuk','keluar') NOT NULL,
  `jumlah` INT NOT NULL,
  PRIMARY KEY (`id_transaksi`),
  KEY `idx_trx_barang` (`id_barang`),
  KEY `idx_trx_pengguna` (`id_pengguna`),
  KEY `idx_trx_tanggal` (`tanggal`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `hasil_eoq` (
  `id_hasil` VARCHAR(20) NOT NULL,
  `id_barang` VARCHAR(20) NOT NULL,
  `tanggal_hitung` DATE NOT NULL,
  `permintaan_tahunan` INT NOT NULL DEFAULT 0,
  `eoq` INT NOT NULL DEFAULT 0,
  `rop` INT NOT NULL DEFAULT 0,
  `safety_stock` INT NOT NULL DEFAULT 0,
  `total_biaya` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id_hasil`),
  KEY `idx_eoq_barang` (`id_barang`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pesanan_pembelian` (
  `id_po` VARCHAR(20) NOT NULL,
  `id_pemasok` VARCHAR(20) NOT NULL,
  `id_pengguna` VARCHAR(20) NOT NULL,
  `tanggal_po` DATE NOT NULL,
  `total_biaya` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `status_po` ENUM('dibuat','dikirim','diterima') NOT NULL DEFAULT 'dibuat',
  PRIMARY KEY (`id_po`),
  KEY `idx_po_pemasok` (`id_pemasok`),
  KEY `idx_po_pengguna` (`id_pengguna`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `detail_po` (
  `id_detail` INT NOT NULL AUTO_INCREMENT,
  `id_po` VARCHAR(20) NOT NULL,
  `id_barang` VARCHAR(20) NOT NULL,
  `jumlah_pesan` INT NOT NULL,
  `harga_satuan` DECIMAL(12,2) NOT NULL,
  `subtotal` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id_detail`),
  KEY `idx_det_po` (`id_po`),
  KEY `idx_det_barang` (`id_barang`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Data Awal Akun (Password di-hash SHA-256)
INSERT INTO `pengguna` (`id_pengguna`, `nama`, `username`, `password_hash`, `peran`) VALUES
('USR-01', 'Admin', 'admin', SHA2('admin123', 256), 'admin_gudang'),
('USR-02', 'Bagian Penjualan', 'jual', SHA2('jual123', 256), 'penjualan'),
('USR-03', 'Staf Pembelian', 'beli', SHA2('beli123', 256), 'pembelian'),
('USR-04', 'Pemilik Toko', 'pemilik', SHA2('pemilik123', 256), 'pemilik');

-- Data Awal Pemasok
INSERT INTO `pemasok` (`id_pemasok`, `nama_pemasok`, `alamat`, `no_telepon`, `lead_time`) VALUES
('SUP-01', 'PT Sumber Pangan Jaya', 'Jl. Ahmad Yani No. 12, Cilacap', '081234567890', 4),
('SUP-02', 'CV Berkah Sembako', 'Jl. Sudirman No. 45, Purwokerto', '081298765432', 3),
('SUP-03', 'UD Makmur Sentosa', 'Jl. Diponegoro No. 8, Bantarsari', '085611223344', 2);

-- Data Awal Barang
INSERT INTO `barang` (`id_barang`, `id_pemasok`, `nama_barang`, `kategori`, `satuan`, `harga_beli`, `stok`, `biaya_pesan`, `biaya_simpan`, `safety_stock`) VALUES
('BRG-001', 'SUP-01', 'Beras Premium 5kg', 'Sembako', 'karung', 65000.00, 30, 150000.00, 6000.00, 20),
('BRG-002', 'SUP-02', 'Minyak Goreng 1L', 'Sembako', 'dus', 180000.00, 80, 120000.00, 8000.00, 15),
('BRG-003', 'SUP-02', 'Gula Pasir 1kg', 'Sembako', 'karung', 75000.00, 18, 100000.00, 5000.00, 12),
('BRG-004', 'SUP-03', 'Tepung Terigu 1kg', 'Sembako', 'dus', 95000.00, 50, 90000.00, 4500.00, 10);

-- Data Awal Transaksi Keluar (agar D, EOQ, ROP langsung terhitung)
INSERT INTO `transaksi_stok` (`id_transaksi`, `id_barang`, `id_pengguna`, `tanggal`, `jenis`, `jumlah`) VALUES
('TRX-0001', 'BRG-001', 'USR-02', DATE_SUB(CURDATE(), INTERVAL 60 DAY), 'keluar', 600),
('TRX-0002', 'BRG-001', 'USR-02', DATE_SUB(CURDATE(), INTERVAL 20 DAY), 'keluar', 600),
('TRX-0003', 'BRG-002', 'USR-02', DATE_SUB(CURDATE(), INTERVAL 45 DAY), 'keluar', 480),
('TRX-0004', 'BRG-002', 'USR-02', DATE_SUB(CURDATE(), INTERVAL 15 DAY), 'keluar', 320),
('TRX-0005', 'BRG-003', 'USR-02', DATE_SUB(CURDATE(), INTERVAL 40 DAY), 'keluar', 500),
('TRX-0006', 'BRG-003', 'USR-02', DATE_SUB(CURDATE(), INTERVAL 10 DAY), 'keluar', 400),
('TRX-0007', 'BRG-004', 'USR-02', DATE_SUB(CURDATE(), INTERVAL 30 DAY), 'keluar', 360);

-- Data Awal PO berstatus dikirim (untuk langsung tes Barang Masuk)
INSERT INTO `pesanan_pembelian` (`id_po`, `id_pemasok`, `id_pengguna`, `tanggal_po`, `total_biaya`, `status_po`) VALUES
('PO-0001', 'SUP-02', 'USR-03', DATE_SUB(CURDATE(), INTERVAL 2 DAY), 12000000.00, 'dikirim');

INSERT INTO `detail_po` (`id_po`, `id_barang`, `jumlah_pesan`, `harga_satuan`, `subtotal`) VALUES
('PO-0001', 'BRG-003', 160, 75000.00, 12000000.00);
