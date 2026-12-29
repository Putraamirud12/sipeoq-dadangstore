<?php
/*
 * Contoh konfigurasi koneksi (AMAN di-push ke GitHub karena hanya berisi placeholder).
 * Salin file ini menjadi config.php lalu isi dengan data dari panel InfinityFree.
 */
const DB_HOST = 'ISI_MYSQL_HOSTNAME';      // contoh: sql123.infinityfree.com
const DB_PORT = 3306;
const DB_NAME = 'ISI_NAMA_DATABASE';       // contoh: if0_12345678_db_persediaan_eoq
const DB_USER = 'ISI_USERNAME_DB';         // contoh: if0_12345678
const DB_PASS = 'ISI_PASSWORD_DB';

const APP_NAME  = 'SIPEOQ - Dadang Store';
const APP_DEBUG = false;                   // dimatikan di salinan deploy

date_default_timezone_set('Asia/Jakarta');
