<?php
// ==========================================
// KONFIGURASI KEAMANAN SESI & HTTP HEADER
// ==========================================
$is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $is_https,
    'httponly' => true,
    'samesite' => 'Lax'
]);
session_start();
date_default_timezone_set('Asia/Jakarta');

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

require_once 'config/database.php';

// ==========================================
// KREDENSIAL ADMIN (GUNAKAN HASH BCRYPT/ARGON2)
// Generate hash: php -r "echo password_hash('PasswordKuat', PASSWORD_DEFAULT);"
// ==========================================
$admin_user      = 'admin';
$admin_pass_hash = '$2y$10$7AWfrSsSk8a3QdP/sQhvGuC3n5IZpwNzjuY0rx3J6qoTOj2OwJ71e';

// Batas percobaan login (Brute-Force Protection)
$max_login_attempts = 5;
$lockout_seconds    = 300; // 5 menit

// Buat CSRF Token jika belum ada
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function verifyCsrfToken($token)
{
    return isset($_SESSION['csrf_token']) && is_string($token) && hash_equals($_SESSION['csrf_token'], $token);
}

// Menentukan halaman aktif (default: guest)
$page   = $_GET['page'] ?? 'guest';
$action = $_GET['action'] ?? '';

$alert_msg  = '';
$alert_type = '';

// Helper merapikan newline (\r\n) pada teks dari database
function cleanText($str)
{
    return trim(preg_replace('/\s+/', ' ', $str ?? ''));
}

// Helper format nomor WhatsApp ke standar internasional (628xxx)
function formatWaNumber($phone)
{
    $wa = preg_replace('/[^0-9]/', '', $phone ?? '');

    if (substr($wa, 0, 2) === '62') {
        if (substr($wa, 0, 3) === '620') {
            $wa = '62' . substr($wa, 3);
        }
    } elseif (substr($wa, 0, 1) === '0') {
        $wa = '62' . substr($wa, 1);
    } elseif (substr($wa, 0, 1) === '8') {
        $wa = '62' . $wa;
    }

    return $wa;
}

// Helper mencegah CSV / Formula Injection saat dibuka di Excel
function safeCsvCell($value)
{
    $str = (string)($value ?? '');
    if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $str;
    }
    return $str;
}

// Helper membangun query filter tamu (dipakai di tabel Admin & Export CSV)
function buildGuestFilterQuery($pdo, $params_input)
{
    $search      = trim($params_input['search'] ?? '');
    $tgl_dari    = trim($params_input['tgl_dari'] ?? '');
    $tgl_sampai  = trim($params_input['tgl_sampai'] ?? '');
    $bulan       = $params_input['bulan'] ?? date('n'); // Default: bulan ini (1-12)
    $tahun       = $params_input['tahun'] ?? date('Y'); // Default: tahun ini
    $host_filter = trim($params_input['host_filter'] ?? '');
    $jenis_tamu  = trim($params_input['jenis_tamu'] ?? '');

    $where  = [];
    $params = [];

    if ($search !== '') {
        $where[] = "(guest_name LIKE :s OR institution LIKE :s OR address LIKE :s OR purpose LIKE :s OR host_name LIKE :s OR phone_number LIKE :s)";
        $params['s'] = "%$search%";
    }

    // Jika rentang tanggal diisi, prioritaskan rentang tanggal; jika kosong, gunakan bulan & tahun
    if ($tgl_dari !== '' || $tgl_sampai !== '') {
        if ($tgl_dari !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_dari)) {
            $where[] = "DATE(created_at) >= :tgl_dari";
            $params['tgl_dari'] = $tgl_dari;
        }
        if ($tgl_sampai !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_sampai)) {
            $where[] = "DATE(created_at) <= :tgl_sampai";
            $params['tgl_sampai'] = $tgl_sampai;
        }
    } else {
        if ($bulan !== 'all' && $bulan !== '') {
            $where[] = "MONTH(created_at) = :bulan";
            $params['bulan'] = (int)$bulan;
        }
        if ($tahun !== 'all' && $tahun !== '') {
            $where[] = "YEAR(created_at) = :tahun";
            $params['tahun'] = (int)$tahun;
        }
    }

    if ($host_filter !== '') {
        $where[] = "host_name = :host_filter";
        $params['host_filter'] = $host_filter;
    }
    if ($jenis_tamu === 'instansi') {
        $where[] = "(institution IS NOT NULL AND TRIM(institution) <> '')";
    } elseif ($jenis_tamu === 'perorangan') {
        $where[] = "(institution IS NULL OR TRIM(institution) = '')";
    }

    $sql = "SELECT * FROM guests";
    if (!empty($where)) {
        $sql .= " WHERE " . implode(" AND ", $where);
    }
    $sql .= " ORDER BY id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Fungsi Helper Format Tanggal Indonesia
function formatTanggalIndo($datetime)
{
    $hari = [
        'Sunday'    => 'Minggu',
        'Monday'    => 'Senin',
        'Tuesday'   => 'Selasa',
        'Wednesday' => 'Rabu',
        'Thursday'  => 'Kamis',
        'Friday'    => 'Jumat',
        'Saturday'  => 'Sabtu'
    ];
    $timestamp = strtotime($datetime);
    $nama_hari = $hari[date('l', $timestamp)];
    return [
        'tanggal' => $nama_hari . ', ' . date('d/m/Y', $timestamp),
        'waktu'   => date('H:i', $timestamp) . ' WIB'
    ];
}

// ==========================================
// ENDPOINT AJAX DATA WILAYAH (PDO)
// ==========================================
if ($action === 'get_wilayah') {
    header('Content-Type: application/json; charset=utf-8');

    $tipe = $_GET['tipe'] ?? '';
    $kode = trim($_GET['kode'] ?? '');
    $data = [];

    try {
        if ($tipe === 'provinsi') {
            $stmt = $pdo->query("SELECT kode, nama FROM wilayah WHERE CHAR_LENGTH(kode) = 2 ORDER BY nama ASC");
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($tipe === 'kabupaten' && $kode !== '') {
            $stmt = $pdo->prepare("SELECT kode, nama FROM wilayah WHERE kode LIKE CONCAT(:kode, '.%') AND CHAR_LENGTH(kode) = 5 ORDER BY nama ASC");
            $stmt->execute(['kode' => $kode]);
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($tipe === 'kecamatan' && $kode !== '') {
            $stmt = $pdo->prepare("SELECT kode, nama FROM wilayah WHERE kode LIKE CONCAT(:kode, '.%') AND CHAR_LENGTH(kode) = 8 ORDER BY nama ASC");
            $stmt->execute(['kode' => $kode]);
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($tipe === 'desa' && $kode !== '') {
            $stmt = $pdo->prepare("SELECT kode, nama FROM wilayah WHERE kode LIKE CONCAT(:kode, '.%') AND CHAR_LENGTH(kode) = 13 ORDER BY nama ASC");
            $stmt->execute(['kode' => $kode]);
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $e) {
        error_log('Error AJAX get_wilayah: ' . $e->getMessage());
        $data = [];
    }

    echo json_encode($data);
    exit;
}

// ==========================================
// LOGIKA AKSI (LOGOUT, EXPORT CSV, DELETE JABATAN, LOGIN, CRUD JABATAN, INSERT)
// ==========================================

// 1. Logout Admin (Khusus POST + CSRF)
if ($action === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    }
    header("Location: ?page=login");
    exit;
}

// 2. Export Excel (.xls) Data Tamu sesuai filter aktif (Khusus Admin)
if ($action === 'export_csv') {
    if (empty($_SESSION['admin_logged_in'])) {
        header("Location: ?page=login");
        exit;
    }

    try {
        $rows = buildGuestFilterQuery($pdo, $_GET);
    } catch (PDOException $e) {
        error_log('Error export_excel: ' . $e->getMessage());
        http_response_code(500);
        exit('Gagal mengekspor data.');
    }

    $bulan_list = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember'
    ];

    $tgl_dari    = trim($_GET['tgl_dari'] ?? '');
    $tgl_sampai  = trim($_GET['tgl_sampai'] ?? '');
    $bulan       = $_GET['bulan'] ?? date('n');
    $tahun       = $_GET['tahun'] ?? date('Y');
    $host_filter = trim($_GET['host_filter'] ?? '');
    $jenis_tamu  = trim($_GET['jenis_tamu'] ?? '');
    $search      = trim($_GET['search'] ?? '');

    // Label periode untuk judul laporan
    if ($tgl_dari !== '' || $tgl_sampai !== '') {
        $label_dari   = $tgl_dari !== '' ? date('d/m/Y', strtotime($tgl_dari)) : 'Awal';
        $label_sampai = $tgl_sampai !== '' ? date('d/m/Y', strtotime($tgl_sampai)) : 'Sekarang';
        $periode_text = $label_dari . ' s/d ' . $label_sampai;
    } else {
        $nama_bln = ($bulan !== 'all' && isset($bulan_list[(int)$bulan])) ? $bulan_list[(int)$bulan] : 'Semua Bulan';
        $nama_thn = ($tahun !== 'all' && $tahun !== '') ? $tahun : 'Semua Tahun';
        $periode_text = $nama_bln . ' - ' . $nama_thn;
    }

    // Ringkasan filter tambahan
    $info_filter = [];
    if ($host_filter !== '') $info_filter[] = 'Bertemu: ' . $host_filter;
    if ($jenis_tamu !== '')  $info_filter[] = 'Jenis: ' . ucfirst($jenis_tamu);
    if ($search !== '')      $info_filter[] = 'Kata kunci: "' . $search . '"';

    // Hitung total untuk baris footer
    $total_data       = count($rows);
    $total_instansi   = 0;
    $total_perorangan = 0;
    foreach ($rows as $r) {
        if (!empty(trim($r['institution'] ?? ''))) {
            $total_instansi++;
        } else {
            $total_perorangan++;
        }
    }

    $filename = 'rekap_buku_tamu_' . date('Ymd_His') . '.xls';

    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
?>
    <html xmlns:o="urn:schemas-microsoft-com:office:office"
        xmlns:x="urn:schemas-microsoft-com:office:excel"
        xmlns="http://www.w3.org/TR/REC-html40">

    <head>
        <meta charset="UTF-8">
        <style>
            body {
                font-family: Calibri, Arial, sans-serif;
                font-size: 11pt;
            }

            .title {
                font-size: 14pt;
                font-weight: bold;
                text-align: center;
                color: #1B365D;
                height: 28px;
            }

            .subtitle {
                font-size: 10pt;
                text-align: center;
                color: #444444;
                height: 20px;
            }

            table.data {
                border-collapse: collapse;
                width: 100%;
            }

            table.data th {
                background-color: #1B365D;
                color: #FFFFFF;
                font-weight: bold;
                text-align: center;
                vertical-align: middle;
                border: 1px solid #1B365D;
                padding: 8px 6px;
                height: 30px;
            }

            table.data td {
                border: 1px solid #BFBFBF;
                padding: 6px;
                vertical-align: middle;
                mso-wrap-text: yes;
            }

            .zebra {
                background-color: #F4F7FA;
            }

            .text-center {
                text-align: center;
            }

            .text-format {
                mso-number-format: "\@";
            }

            .footer-row td {
                background-color: #E8EEF5;
                font-weight: bold;
                border: 1px solid #1B365D;
                padding: 8px 6px;
            }
        </style>
    </head>

    <body>
        <table border="0" style="border-collapse: collapse; width: 100%;">
            <tr>
                <td colspan="10" class="title">REKAPITULASI BUKU TAMU DIGITAL</td>
            </tr>
            <tr>
                <td colspan="10" class="subtitle">UNIT PRAMBANAN &amp; RATU BOKO</td>
            </tr>
            <tr>
                <td colspan="10" class="subtitle">
                    Periode: <?= htmlspecialchars($periode_text) ?>
                    <?php if (!empty($info_filter)): ?>
                        &nbsp;|&nbsp; <?= htmlspecialchars(implode(' | ', $info_filter)) ?>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <td colspan="10" class="subtitle">
                    Dicetak pada: <?= date('d/m/Y H:i') ?> WIB
                </td>
            </tr>
            <tr>
                <td colspan="10" style="height: 10px;"></td>
            </tr>
        </table>

        <table class="data">
            <colgroup>
                <col width="45">
                <col width="140">
                <col width="85">
                <col width="170">
                <col width="160">
                <col width="220">
                <col width="135">
                <col width="170">
                <col width="220">
                <col width="240">
            </colgroup>
            <thead>
                <tr>
                    <th>No</th>
                    <th>Tanggal</th>
                    <th>Waktu</th>
                    <th>Nama Lengkap</th>
                    <th>Instansi / Perusahaan</th>
                    <th>Alamat</th>
                    <th>No. Telp / WA</th>
                    <th>Email</th>
                    <th>Bertemu Dengan</th>
                    <th>Keperluan / Tujuan</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($total_data > 0): ?>
                    <?php $no = 1;
                    foreach ($rows as $r): ?>
                        <?php
                        $dt        = formatTanggalIndo($r['created_at']);
                        $row_class = ($no % 2 === 0) ? ' class="zebra"' : '';
                        ?>
                        <tr<?= $row_class ?>>
                            <td class="text-center"><?= $no++ ?></td>
                            <td class="text-center"><?= htmlspecialchars($dt['tanggal']) ?></td>
                            <td class="text-center"><?= htmlspecialchars($dt['waktu']) ?></td>
                            <td><?= htmlspecialchars(safeCsvCell($r['guest_name'])) ?></td>
                            <td><?= htmlspecialchars(safeCsvCell($r['institution'] ?: '-')) ?></td>
                            <td><?= htmlspecialchars(safeCsvCell($r['address'] ?: '-')) ?></td>
                            <td class="text-center text-format"><?= htmlspecialchars(preg_replace('/[^0-9+\-\s]/', '', $r['phone_number'] ?? '')) ?></td>
                            <td><?= htmlspecialchars(safeCsvCell($r['email'] ?: '-')) ?></td>
                            <td><?= htmlspecialchars(safeCsvCell($r['host_name'] ?: '-')) ?></td>
                            <td><?= htmlspecialchars(safeCsvCell($r['purpose'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="10" class="text-center" style="padding: 15px;">Tidak ada data kunjungan pada periode ini.</td>
                        </tr>
                    <?php endif; ?>
            </tbody>
            <tfoot>
                <tr class="footer-row">
                    <td colspan="4">TOTAL KUNJUNGAN: <?= $total_data ?> tamu</td>
                    <td colspan="6">Tamu Berinstansi: <?= $total_instansi ?> &nbsp;|&nbsp; Tamu Perorangan: <?= $total_perorangan ?></td>
                </tr>
            </tfoot>
        </table>
    </body>

    </html>
<?php
    exit;
}


// 3. Hapus Data Pejabat/Jabatan (Khusus Admin + POST + CSRF)
if ($action === 'delete_jabatan' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_SESSION['admin_logged_in'])) {
        header("Location: ?page=login");
        exit;
    }

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $alert_msg  = "Sesi formulir tidak valid. Silakan muat ulang halaman.";
        $alert_type = "danger";
    } else {
        $id = (int)($_POST['id_pejabat'] ?? 0);
        try {
            $stmt = $pdo->prepare("DELETE FROM jabatan WHERE id_pejabat = :id");
            $stmt->execute(['id' => $id]);
            $alert_msg  = "Data pejabat berhasil dihapus.";
            $alert_type = "success";
        } catch (PDOException $e) {
            error_log('Error delete_jabatan: ' . $e->getMessage());
            $alert_msg  = "Gagal menghapus data pejabat.";
            $alert_type = "danger";
        }
    }
    $page = 'jabatan';
}

// 4. Proses Login Admin (Rate limit + password_verify + session_regenerate_id + CSRF)
if ($page === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $now          = time();
    $locked_until = $_SESSION['login_locked_until'] ?? 0;

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $alert_msg  = "Sesi formulir tidak valid. Silakan muat ulang halaman.";
        $alert_type = "danger";
    } elseif ($now < $locked_until) {
        $sisa_menit = (int)ceil(($locked_until - $now) / 60);
        $alert_msg  = "Terlalu banyak percobaan gagal. Coba lagi dalam {$sisa_menit} menit.";
        $alert_type = "danger";
    } elseif ($admin_pass_hash === 'PASTE_HASH_PASSWORD_DI_SINI') {
        $alert_msg  = "Admin belum mengonfigurasi hash password pada kode.";
        $alert_type = "danger";
    } else {
        $in_user = trim($_POST['username'] ?? '');
        $in_pass = (string)($_POST['password'] ?? '');

        $user_ok = hash_equals($admin_user, $in_user);
        $pass_ok = password_verify($in_pass, $admin_pass_hash);

        if ($user_ok && $pass_ok) {
            session_regenerate_id(true);
            unset($_SESSION['login_attempts'], $_SESSION['login_locked_until']);
            $_SESSION['admin_logged_in'] = true;
            $_SESSION['admin_user']      = $in_user;
            $_SESSION['csrf_token']      = bin2hex(random_bytes(32));
            header("Location: ?page=admin");
            exit;
        } else {
            $_SESSION['login_attempts'] = ($_SESSION['login_attempts'] ?? 0) + 1;
            if ($_SESSION['login_attempts'] >= $max_login_attempts) {
                $_SESSION['login_locked_until'] = $now + $lockout_seconds;
                $_SESSION['login_attempts']     = 0;
                $alert_msg = "Terlalu banyak percobaan gagal. Login dikunci sementara selama 5 menit.";
            } else {
                $sisa = $max_login_attempts - $_SESSION['login_attempts'];
                $alert_msg = "Username atau password salah! (Sisa percobaan: {$sisa})";
            }
            $alert_type = "danger";
        }
    }
}

// 5. Proteksi Halaman Admin & Kelola Jabatan
if (($page === 'admin' || $page === 'jabatan') && empty($_SESSION['admin_logged_in'])) {
    header("Location: ?page=login");
    exit;
}

// 6. Proses Tambah / Edit Data Jabatan (Khusus Admin + CSRF)
if ($page === 'jabatan' && $_SERVER['REQUEST_METHOD'] === 'POST' && $action === '') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $alert_msg  = "Sesi formulir tidak valid. Silakan muat ulang halaman.";
        $alert_type = "danger";
    } else {
        $id_pejabat = (int)($_POST['id_pejabat'] ?? 0);
        $nama       = cleanText($_POST['nama'] ?? '');
        $jabatan    = cleanText($_POST['jabatan'] ?? '');

        if ($nama === '' || $jabatan === '') {
            $alert_msg  = "Nama dan Jabatan wajib diisi!";
            $alert_type = "danger";
        } else {
            try {
                if ($id_pejabat > 0) {
                    $stmt = $pdo->prepare("UPDATE jabatan SET nama = :nama, jabatan = :jabatan WHERE id_pejabat = :id");
                    $stmt->execute([
                        'nama'    => $nama,
                        'jabatan' => $jabatan,
                        'id'      => $id_pejabat
                    ]);
                    $alert_msg  = "Data pejabat berhasil diperbarui.";
                    $alert_type = "success";
                } else {
                    $stmt = $pdo->prepare("INSERT INTO jabatan (nama, jabatan) VALUES (:nama, :jabatan)");
                    $stmt->execute([
                        'nama'    => $nama,
                        'jabatan' => $jabatan
                    ]);
                    $alert_msg  = "Data pejabat baru berhasil ditambahkan.";
                    $alert_type = "success";
                }
            } catch (PDOException $e) {
                error_log('Error save_jabatan: ' . $e->getMessage());
                $alert_msg  = "Gagal menyimpan data pejabat. Silakan coba lagi.";
                $alert_type = "danger";
            }
        }
    }
}

// 7. Proses Simpan Data Buku Tamu - Menggunakan PDO + CSRF
$old_input = [
    'guest_name'     => '',
    'institution'    => '',
    'address_detail' => '',
    'phone_number'   => '',
    'email'          => '',
    'host_name'      => '',
    'purpose'        => ''
];
if ($page === 'guest' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $guest_name     = trim($_POST['guest_name'] ?? '');
    $institution    = trim($_POST['institution'] ?? '');
    $address_detail = trim($_POST['address_detail'] ?? '');
    $provinsi_nama  = trim($_POST['provinsi_nama'] ?? '');
    $kabupaten_nama = trim($_POST['kabupaten_nama'] ?? '');
    $kecamatan_nama = trim($_POST['kecamatan_nama'] ?? '');
    $desa_nama      = trim($_POST['desa_nama'] ?? '');
    $phone_number   = trim($_POST['phone_number'] ?? '');
    $email          = trim($_POST['email'] ?? '');
    $host_name      = cleanText($_POST['host_name'] ?? '');
    $purpose        = trim($_POST['purpose'] ?? '');

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $alert_msg  = "Sesi formulir tidak valid. Silakan muat ulang halaman lalu kirim kembali.";
        $alert_type = "danger";
        $old_input  = compact('guest_name', 'institution', 'address_detail', 'phone_number', 'email', 'host_name', 'purpose');
    } else {
        // Gabungkan komponen wilayah menjadi satu string alamat lengkap
        $parts   = array_filter([$address_detail, $desa_nama, $kecamatan_nama, $kabupaten_nama, $provinsi_nama]);
        $address = implode(', ', $parts);

        if ($guest_name === '' || $phone_number === '' || $purpose === '') {
            $alert_msg  = "Nama, No. Telp/WA, dan Keperluan wajib diisi!";
            $alert_type = "danger";
            $old_input  = compact('guest_name', 'institution', 'address_detail', 'phone_number', 'email', 'host_name', 'purpose');
        } elseif (!preg_match('/^[0-9+\-\s]{9,18}$/', $phone_number)) {
            $alert_msg  = "Format No. Telp/WA tidak valid!";
            $alert_type = "danger";
            $old_input  = compact('guest_name', 'institution', 'address_detail', 'phone_number', 'email', 'host_name', 'purpose');
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $alert_msg  = "Format email tidak valid!";
            $alert_type = "danger";
            $old_input  = compact('guest_name', 'institution', 'address_detail', 'phone_number', 'email', 'host_name', 'purpose');
        } else {
            try {
                $sql = "INSERT INTO guests (guest_name, institution, address, phone_number, email, host_name, purpose) 
                        VALUES (:guest_name, :institution, :address, :phone_number, :email, :host_name, :purpose)";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    'guest_name'   => $guest_name,
                    'institution'  => $institution !== '' ? $institution : null,
                    'address'      => $address,
                    'phone_number' => $phone_number,
                    'email'        => $email,
                    'host_name'    => $host_name,
                    'purpose'      => $purpose
                ]);

                // Simpan ringkasan tamu ke session lalu arahkan ke halaman Terima Kasih
                $_SESSION['last_guest'] = [
                    'guest_name'   => $guest_name,
                    'institution'  => $institution,
                    'address'      => $address,
                    'phone_number' => $phone_number,
                    'email'        => $email,
                    'host_name'    => $host_name,
                    'purpose'      => $purpose,
                    'submitted_at' => date('Y-m-d H:i:s')
                ];

                header("Location: ?page=thanks");
                exit;
            } catch (PDOException $e) {
                error_log('Error insert_guest: ' . $e->getMessage());
                $alert_msg  = "Terjadi kesalahan saat menyimpan data. Silakan coba beberapa saat lagi.";
                $alert_type = "danger";
                $old_input  = compact('guest_name', 'institution', 'address_detail', 'phone_number', 'email', 'host_name', 'purpose');
            }
        }
    }
}

// Proteksi Halaman Terima Kasih
if ($page === 'thanks' && !isset($_SESSION['last_guest'])) {
    header("Location: ?page=guest");
    exit;
}
?>

<?php if ($page === 'admin'): ?>
    <!-- ==========================================
         HALAMAN 1: DASHBOARD ADMIN (DAFTAR TAMU + FILTER OTOMATIS + RENTANG TANGGAL + REKAP)
    =========================================== -->
    <?php
    $bulan_list = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember'
    ];

    $bulan_sekarang = (string)date('n');
    $tahun_sekarang = (string)date('Y');
    $today          = date('Y-m-d');

    $search      = trim($_GET['search'] ?? '');
    $tgl_dari    = trim($_GET['tgl_dari'] ?? '');
    $tgl_sampai  = trim($_GET['tgl_sampai'] ?? '');
    $bulan       = $_GET['bulan'] ?? $bulan_sekarang;
    $tahun       = $_GET['tahun'] ?? $tahun_sekarang;
    $host_filter = trim($_GET['host_filter'] ?? '');
    $jenis_tamu  = trim($_GET['jenis_tamu'] ?? '');

    $guests        = [];
    $tahun_options = [(int)$tahun_sekarang];
    $host_options  = [];

    try {
        $guests = buildGuestFilterQuery($pdo, [
            'search'      => $search,
            'tgl_dari'    => $tgl_dari,
            'tgl_sampai'  => $tgl_sampai,
            'bulan'       => $bulan,
            'tahun'       => $tahun,
            'host_filter' => $host_filter,
            'jenis_tamu'  => $jenis_tamu
        ]);

        // Ambil daftar tahun unik dari database + pastikan tahun ini selalu ada
        $stmt_years    = $pdo->query("SELECT DISTINCT YEAR(created_at) AS thn FROM guests ORDER BY thn DESC");
        $tahun_options = $stmt_years->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array((int)$tahun_sekarang, array_map('intval', $tahun_options), true)) {
            array_unshift($tahun_options, (int)$tahun_sekarang);
        }

        // Ambil daftar unik host_name untuk dropdown filter
        $stmt_hosts   = $pdo->query("SELECT DISTINCT host_name FROM guests WHERE host_name IS NOT NULL AND TRIM(host_name) <> '' ORDER BY host_name ASC");
        $host_options = $stmt_hosts->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        error_log('Error load admin dashboard: ' . $e->getMessage());
        $alert_msg  = "Gagal memuat data kunjungan dari database.";
        $alert_type = "danger";
    }

    // Hitung ringkasan KPI sesuai data yang tampil
    $total_kunjungan  = count($guests);
    $total_instansi   = 0;
    $total_perorangan = 0;
    $host_counts      = [];

    foreach ($guests as $g) {
        if (!empty(trim($g['institution'] ?? ''))) {
            $total_instansi++;
        } else {
            $total_perorangan++;
        }
        $h = trim($g['host_name'] ?? '');
        if ($h !== '') {
            $host_counts[$h] = ($host_counts[$h] ?? 0) + 1;
        }
    }

    $top_host_name  = '-';
    $top_host_count = 0;
    if (!empty($host_counts)) {
        arsort($host_counts);
        $top_host_name  = array_key_first($host_counts);
        $top_host_count = $host_counts[$top_host_name];
    }

    // Parameter URL untuk tombol Export CSV
    $export_params = http_build_query([
        'action'      => 'export_csv',
        'search'      => $search,
        'tgl_dari'    => $tgl_dari,
        'tgl_sampai'  => $tgl_sampai,
        'bulan'       => $bulan,
        'tahun'       => $tahun,
        'host_filter' => $host_filter,
        'jenis_tamu'  => $jenis_tamu
    ]);

    // Tombol Reset muncul jika filter berbeda dari default (bulan & tahun ini)
    $pakai_rentang = ($tgl_dari !== '' || $tgl_sampai !== '');
    $has_filter    = ($search !== '' || $pakai_rentang || $bulan !== $bulan_sekarang || $tahun !== $tahun_sekarang || $host_filter !== '' || $jenis_tamu !== '');
    ?>
    <!DOCTYPE html>
    <html lang="id">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Dashboard Admin - Daftar Buku Tamu</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    </head>

    <body class="bg-light">
        <nav class="navbar navbar-expand-lg navbar-dark bg-primary mb-4 shadow-sm">
            <div class="container">
                <a class="navbar-brand fw-bold" href="?page=admin"><i class="bi bi-journal-bookmark-fill me-2"></i>Admin Buku Tamu</a>
                <div class="d-flex align-items-center gap-2">
                    <a href="?page=jabatan" class="btn btn-warning btn-sm text-dark fw-semibold">
                        <i class="bi bi-people-fill me-1"></i> Kelola Jabatan
                    </a>
                    <a href="?page=guest" class="btn btn-light btn-sm text-primary">
                        <i class="bi bi-plus-circle me-1"></i> Form Tamu
                    </a>
                    <form action="?action=logout" method="POST" class="d-inline" onsubmit="return confirm('Apakah Anda yakin ingin keluar?');">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <button type="submit" class="btn btn-outline-light btn-sm">
                            <i class="bi bi-box-arrow-right me-1"></i> Log Out
                        </button>
                    </form>
                </div>
            </div>
        </nav>

        <div class="container pb-5">
            <?php if ($alert_msg): ?>
                <div class="alert alert-<?= htmlspecialchars($alert_type) ?> alert-dismissible fade show" role="alert">
                    <?= htmlspecialchars($alert_msg) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- Kartu Ringkasan KPI -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <div class="text-muted small mb-1"><i class="bi bi-people me-1"></i>Total Kunjungan</div>
                            <h3 class="fw-bold text-primary mb-0"><?= $total_kunjungan ?></h3>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <div class="text-muted small mb-1"><i class="bi bi-building me-1"></i>Tamu Berinstansi</div>
                            <h3 class="fw-bold text-success mb-0"><?= $total_instansi ?></h3>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <div class="text-muted small mb-1"><i class="bi bi-person me-1"></i>Tamu Perorangan</div>
                            <h3 class="fw-bold text-secondary mb-0"><?= $total_perorangan ?></h3>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <div class="text-muted small mb-1"><i class="bi bi-star me-1"></i>Terbanyak Dikunjungi</div>
                            <div class="fw-bold text-dark text-truncate" title="<?= htmlspecialchars($top_host_name) ?>">
                                <?= htmlspecialchars($top_host_name) ?>
                            </div>
                            <?php if ($top_host_count > 0): ?>
                                <small class="text-muted"><?= $top_host_count ?> kunjungan</small>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Panel Filter Otomatis -->
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <h6 class="fw-bold mb-0"><i class="bi bi-funnel me-1"></i>Filter Data Kunjungan</h6>
                            <?php if ($pakai_rentang): ?>
                                <span class="badge bg-info-subtle text-info-emphasis">Mode Rentang Tanggal</span>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <a href="?page=admin&tgl_dari=<?= $today ?>&tgl_sampai=<?= $today ?>" class="btn btn-outline-primary btn-sm">Hari Ini</a>
                            <?php if ($has_filter): ?>
                                <a href="?page=admin" class="btn btn-outline-secondary btn-sm">
                                    <i class="bi bi-arrow-counterclockwise me-1"></i>Reset (Bulan Ini)
                                </a>
                            <?php endif; ?>
                            <a href="?<?= htmlspecialchars($export_params) ?>" class="btn btn-success btn-sm">
                                <i class="bi bi-file-earmark-excel me-1"></i>Export CSV (Excel)
                            </a>
                        </div>
                    </div>

                    <form action="" method="GET" id="filterForm" class="row g-2 align-items-end">
                        <input type="hidden" name="page" value="admin">

                        <!-- Baris 1: Bulan, Tahun, Rentang Tanggal -->
                        <div class="col-6 col-md-3">
                            <label class="form-label small text-muted mb-1">Bulan</label>
                            <select name="bulan" id="bulanSelect" class="form-select form-select-sm" onchange="onBulanTahunChange()">
                                <option value="all" <?= $bulan === 'all' ? 'selected' : '' ?>>Semua Bulan</option>
                                <?php foreach ($bulan_list as $num => $nama_bulan): ?>
                                    <option value="<?= $num ?>" <?= (string)$bulan === (string)$num ? 'selected' : '' ?>>
                                        <?= $nama_bulan ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-6 col-md-3">
                            <label class="form-label small text-muted mb-1">Tahun</label>
                            <select name="tahun" id="tahunSelect" class="form-select form-select-sm" onchange="onBulanTahunChange()">
                                <option value="all" <?= $tahun === 'all' ? 'selected' : '' ?>>Semua Tahun</option>
                                <?php foreach ($tahun_options as $thn): ?>
                                    <option value="<?= (int)$thn ?>" <?= (string)$tahun === (string)$thn ? 'selected' : '' ?>>
                                        <?= (int)$thn ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-6 col-md-3">
                            <label class="form-label small text-muted mb-1">Dari Tanggal</label>
                            <input type="date" name="tgl_dari" id="tglDari" class="form-control form-control-sm"
                                value="<?= htmlspecialchars($tgl_dari) ?>" onchange="this.form.submit()">
                        </div>

                        <div class="col-6 col-md-3">
                            <label class="form-label small text-muted mb-1">Sampai Tanggal</label>
                            <input type="date" name="tgl_sampai" id="tglSampai" class="form-control form-control-sm"
                                value="<?= htmlspecialchars($tgl_sampai) ?>" onchange="this.form.submit()">
                        </div>

                        <!-- Baris 2: Bertemu Dengan, Jenis Tamu, Pencarian -->
                        <div class="col-md-5">
                            <label class="form-label small text-muted mb-1">Bertemu Dengan</label>
                            <select name="host_filter" class="form-select form-select-sm" onchange="this.form.submit()">
                                <option value="">-- Semua Pejabat / Divisi --</option>
                                <?php foreach ($host_options as $h_opt): ?>
                                    <option value="<?= htmlspecialchars($h_opt) ?>" <?= $host_filter === $h_opt ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($h_opt) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label small text-muted mb-1">Jenis Tamu</label>
                            <select name="jenis_tamu" class="form-select form-select-sm" onchange="this.form.submit()">
                                <option value="">Semua</option>
                                <option value="instansi" <?= $jenis_tamu === 'instansi' ? 'selected' : '' ?>>Instansi</option>
                                <option value="perorangan" <?= $jenis_tamu === 'perorangan' ? 'selected' : '' ?>>Perorangan</option>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label small text-muted mb-1">Cari Bebas</label>
                            <input type="text" name="search" id="searchInput" class="form-control form-control-sm"
                                placeholder="Nama, instansi, alamat, keperluan..."
                                value="<?= htmlspecialchars($search) ?>" autocomplete="off">
                        </div>
                    </form>
                </div>
            </div>

            <!-- Tabel Data Tamu -->
            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h5 class="mb-0 fw-bold"><i class="bi bi-table me-2"></i>Daftar Tamu Masuk</h5>
                    <span class="badge bg-primary-subtle text-primary"><?= $total_kunjungan ?> data</span>
                </div>

                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center" style="width: 50px;">No</th>
                                    <th>Tanggal & Waktu</th>
                                    <th>Nama</th>
                                    <th>Instansi</th>
                                    <th>Alamat</th>
                                    <th>No. Telp / WA</th>
                                    <th>Email</th>
                                    <th>Bertemu Dengan</th>
                                    <th>Keperluan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($guests) > 0): ?>
                                    <?php $no = 1;
                                    foreach ($guests as $row): ?>
                                        <?php
                                        $dt       = formatTanggalIndo($row['created_at']);
                                        $wa_clean = formatWaNumber($row['phone_number']);
                                        ?>
                                        <tr>
                                            <td class="text-center fw-bold"><?= $no++ ?></td>
                                            <td>
                                                <small class="d-block fw-semibold text-dark"><?= htmlspecialchars($dt['tanggal']) ?></small>
                                                <small class="text-muted"><i class="bi bi-clock me-1"></i><?= htmlspecialchars($dt['waktu']) ?></small>
                                            </td>
                                            <td>
                                                <div class="fw-bold text-dark"><?= htmlspecialchars($row['guest_name']) ?></div>
                                            </td>
                                            <td>
                                                <?= !empty($row['institution']) ? htmlspecialchars($row['institution']) : '<span class="text-muted">-</span>' ?>
                                            </td>
                                            <td>
                                                <small class="d-block text-wrap" style="max-width: 200px;">
                                                    <?= $row['address'] ? htmlspecialchars($row['address']) : '<span class="text-muted">-</span>' ?>
                                                </small>
                                            </td>
                                            <td>
                                                <?php if ($wa_clean): ?>
                                                    <a href="https://wa.me/<?= htmlspecialchars($wa_clean) ?>" target="_blank" rel="noopener noreferrer" class="text-decoration-none text-success fw-semibold">
                                                        <i class="bi bi-whatsapp me-1"></i><?= htmlspecialchars($row['phone_number']) ?>
                                                    </a>
                                                <?php else: ?>
                                                    <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?= $row['email'] ? htmlspecialchars($row['email']) : '<span class="text-muted">-</span>' ?>
                                            </td>
                                            <td>
                                                <?= $row['host_name'] ? '<span class="badge bg-info text-dark text-wrap text-start">' . htmlspecialchars($row['host_name']) . '</span>' : '<span class="text-muted">-</span>' ?>
                                            </td>
                                            <td>
                                                <small class="d-block text-wrap" style="max-width: 250px;"><?= htmlspecialchars($row['purpose']) ?></small>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="9" class="text-center py-4 text-muted">Belum ada data tamu yang sesuai dengan filter.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
        <script>
            function onBulanTahunChange() {
                document.getElementById('tglDari').value = '';
                document.getElementById('tglSampai').value = '';
                document.getElementById('filterForm').submit();
            }

            let searchTimer;
            const searchInput = document.getElementById('searchInput');
            if (searchInput) {
                searchInput.addEventListener('input', function() {
                    clearTimeout(searchTimer);
                    searchTimer = setTimeout(() => {
                        document.getElementById('filterForm').submit();
                    }, 500);
                });
            }
        </script>
    </body>

    </html>

<?php elseif ($page === 'jabatan'): ?>
    <!-- ==========================================
         HALAMAN 2: KELOLA PEJABAT / JABATAN (ADMIN)
    =========================================== -->
    <?php
    $jabatan_list = [];
    try {
        $stmt_j       = $pdo->query("SELECT id_pejabat, nama, jabatan FROM jabatan ORDER BY id_pejabat ASC");
        $jabatan_list = $stmt_j->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('Error load jabatan: ' . $e->getMessage());
        $alert_msg  = "Gagal memuat data pejabat.";
        $alert_type = "danger";
    }
    ?>
    <!DOCTYPE html>
    <html lang="id">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Kelola Pejabat & Jabatan - Admin Buku Tamu</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    </head>

    <body class="bg-light">
        <nav class="navbar navbar-expand-lg navbar-dark bg-primary mb-4 shadow-sm">
            <div class="container">
                <a class="navbar-brand fw-bold" href="?page=admin"><i class="bi bi-journal-bookmark-fill me-2"></i>Admin Buku Tamu</a>
                <div class="d-flex align-items-center gap-2">
                    <a href="?page=admin" class="btn btn-outline-light btn-sm">
                        <i class="bi bi-table me-1"></i> Daftar Tamu
                    </a>
                    <a href="?page=guest" class="btn btn-light btn-sm text-primary">
                        <i class="bi bi-plus-circle me-1"></i> Form Tamu
                    </a>
                    <form action="?action=logout" method="POST" class="d-inline" onsubmit="return confirm('Apakah Anda yakin ingin keluar?');">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <button type="submit" class="btn btn-outline-light btn-sm">
                            <i class="bi bi-box-arrow-right me-1"></i> Log Out
                        </button>
                    </form>
                </div>
            </div>
        </nav>

        <div class="container pb-5">
            <?php if ($alert_msg): ?>
                <div class="alert alert-<?= htmlspecialchars($alert_type) ?> alert-dismissible fade show" role="alert">
                    <?= htmlspecialchars($alert_msg) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-3 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
                    <h5 class="mb-0 fw-bold"><i class="bi bi-people-fill me-2"></i>Daftar Pejabat / Jabatan (Bertemu Dengan)</h5>
                    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modalJabatan" id="btnAddJabatan">
                        <i class="bi bi-plus-lg me-1"></i> Tambah Pejabat
                    </button>
                </div>

                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center" style="width: 60px;">No</th>
                                    <th>Nama Pejabat</th>
                                    <th>Jabatan</th>
                                    <th class="text-center" style="width: 130px;">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($jabatan_list) > 0): ?>
                                    <?php $no = 1;
                                    foreach ($jabatan_list as $j): ?>
                                        <?php
                                        $nama_clean    = cleanText($j['nama']);
                                        $jabatan_clean = cleanText($j['jabatan']);
                                        ?>
                                        <tr>
                                            <td class="text-center fw-bold"><?= $no++ ?></td>
                                            <td class="fw-semibold text-dark"><?= htmlspecialchars($nama_clean) ?></td>
                                            <td><?= htmlspecialchars($jabatan_clean) ?></td>
                                            <td class="text-center">
                                                <button type="button"
                                                    class="btn btn-outline-primary btn-sm me-1 btn-edit-jabatan"
                                                    title="Edit"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#modalJabatan"
                                                    data-id="<?= (int)$j['id_pejabat'] ?>"
                                                    data-nama="<?= htmlspecialchars($nama_clean, ENT_QUOTES, 'UTF-8') ?>"
                                                    data-jabatan="<?= htmlspecialchars($jabatan_clean, ENT_QUOTES, 'UTF-8') ?>">
                                                    <i class="bi bi-pencil"></i>
                                                </button>
                                                <form action="?page=jabatan&action=delete_jabatan" method="POST" class="d-inline" onsubmit="return confirm('Yakin ingin menghapus pejabat ini?');">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                                    <input type="hidden" name="id_pejabat" value="<?= (int)$j['id_pejabat'] ?>">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm" title="Hapus">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="4" class="text-center py-4 text-muted">Belum ada data pejabat/jabatan.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Tambah / Edit Pejabat -->
        <div class="modal fade" id="modalJabatan" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow">
                    <form action="?page=jabatan" method="POST">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <div class="modal-header bg-primary text-white">
                            <h5 class="modal-title fw-bold" id="modalJabatanTitle">Tambah Pejabat</h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body p-4">
                            <input type="hidden" name="id_pejabat" id="input_id_pejabat" value="0">
                            <div class="mb-3">
                                <label for="input_nama" class="form-label fw-semibold">Nama Pejabat</label>
                                <input type="text" class="form-control" id="input_nama" name="nama" placeholder="Contoh: LEONARDUS ADITYO NUGROHO" required>
                            </div>
                            <div class="mb-3">
                                <label for="input_jabatan" class="form-label fw-semibold">Jabatan</label>
                                <textarea class="form-control" id="input_jabatan" name="jabatan" rows="2" placeholder="Contoh: GENERAL MANAGER PRAMBANAN & RATU BOKO" required></textarea>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                            <button type="submit" class="btn btn-primary fw-semibold">Simpan</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
        <script>
            document.getElementById('btnAddJabatan').addEventListener('click', function() {
                document.getElementById('modalJabatanTitle').textContent = 'Tambah Pejabat';
                document.getElementById('input_id_pejabat').value = '0';
                document.getElementById('input_nama').value = '';
                document.getElementById('input_jabatan').value = '';
            });

            document.querySelectorAll('.btn-edit-jabatan').forEach(btn => {
                btn.addEventListener('click', function() {
                    document.getElementById('modalJabatanTitle').textContent = 'Edit Pejabat';
                    document.getElementById('input_id_pejabat').value = this.dataset.id;
                    document.getElementById('input_nama').value = this.dataset.nama;
                    document.getElementById('input_jabatan').value = this.dataset.jabatan;
                });
            });
        </script>
    </body>

    </html>

<?php elseif ($page === 'login'): ?>
    <!-- ==========================================
         HALAMAN 3: LOGIN ADMIN
    =========================================== -->
    <!DOCTYPE html>
    <html lang="id">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Login Admin - Buku Tamu</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    </head>

    <body class="bg-light d-flex align-items-center vh-100">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-md-5 col-lg-4">
                    <div class="card shadow-sm border-0">
                        <div class="card-body p-4">
                            <div class="text-center mb-4">
                                <i class="bi bi-person-badge-fill display-4 text-primary"></i>
                                <h4 class="fw-bold mt-2">Login Admin</h4>
                                <small class="text-muted">Masuk untuk mengelola data buku tamu</small>
                            </div>

                            <?php if ($alert_msg): ?>
                                <div class="alert alert-<?= htmlspecialchars($alert_type) ?> py-2 small" role="alert">
                                    <?= htmlspecialchars($alert_msg) ?>
                                </div>
                            <?php endif; ?>

                            <form action="?page=login" method="POST">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                <div class="mb-3">
                                    <label for="username" class="form-label">Username</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-white"><i class="bi bi-person"></i></span>
                                        <input type="text" class="form-control" id="username" name="username" placeholder="Masukkan username" required autocomplete="off">
                                    </div>
                                </div>

                                <div class="mb-4">
                                    <label for="password" class="form-label">Password</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-white"><i class="bi bi-lock"></i></span>
                                        <input type="password" class="form-control" id="password" name="password" placeholder="Masukkan password" required>
                                        <button class="btn btn-outline-secondary" type="button" id="togglePassword">
                                            <i class="bi bi-eye" id="eyeIcon"></i>
                                        </button>
                                    </div>
                                </div>

                                <div class="d-grid gap-2">
                                    <button type="submit" class="btn btn-primary btn-lg">Masuk</button>
                                </div>
                            </form>
                        </div>
                    </div>
                    <div class="text-center mt-3">
                        <a href="?page=guest" class="text-decoration-none small text-muted"><i class="bi bi-arrow-left me-1"></i> Kembali ke Form Tamu</a>
                    </div>
                </div>
            </div>
        </div>
        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
        <script>
            const togglePassword = document.querySelector('#togglePassword');
            const password = document.querySelector('#password');
            const eyeIcon = document.querySelector('#eyeIcon');

            togglePassword.addEventListener('click', function() {
                const type = password.getAttribute('type') === 'password' ? 'text' : 'password';
                password.setAttribute('type', type);
                eyeIcon.classList.toggle('bi-eye');
                eyeIcon.classList.toggle('bi-eye-slash');
            });
        </script>
    </body>

    </html>

<?php elseif ($page === 'thanks'): ?>
    <!-- ==========================================
         HALAMAN 4: TERIMA KASIH (SETELAH SUBMIT)
    =========================================== -->
    <?php
    $last      = $_SESSION['last_guest'];
    $dt_submit = formatTanggalIndo($last['submitted_at']);
    ?>
    <!DOCTYPE html>
    <html lang="id">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Terima Kasih - Buku Tamu Digital</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
        <style>
            body {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                min-height: 100vh;
                display: flex;
                align-items: center;
                padding: 40px 0;
            }

            .card {
                border-radius: 15px;
                box-shadow: 0 15px 35px rgba(0, 0, 0, 0.2);
                border: none;
            }

            .success-badge {
                width: 72px;
                height: 72px;
                border-radius: 50%;
                background: #dcfce7;
                color: #16a34a;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                font-size: 2.2rem;
            }

            .btn-primary {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                border: none;
                transition: transform 0.2s;
            }

            .btn-primary:hover {
                transform: translateY(-2px);
                box-shadow: 0 5px 15px rgba(102, 126, 234, 0.4);
            }

            .summary-box {
                background: #f8f9fa;
                border: 1px solid #e9ecef;
                border-radius: 10px;
                padding: 16px;
                text-align: left;
                font-size: 0.92rem;
            }

            .summary-row {
                display: flex;
                justify-content: space-between;
                gap: 12px;
                padding: 6px 0;
                border-bottom: 1px dashed #dee2e6;
            }

            .summary-row:last-child {
                border-bottom: none;
            }

            .summary-label {
                color: #6c757d;
                white-space: nowrap;
            }

            .summary-value {
                color: #212529;
                font-weight: 600;
                text-align: right;
            }
        </style>
    </head>

    <body>
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-md-7 col-lg-5">
                    <div class="card shadow-sm border-0">
                        <div class="card-body p-4 p-md-5 text-center">
                            <div class="success-badge mb-3">
                                <i class="bi bi-check-lg"></i>
                            </div>
                            <h3 class="fw-bold text-dark mb-1">Terima Kasih!</h3>
                            <p class="text-muted mb-4">Data kunjungan Anda telah berhasil dikirim dan tersimpan.</p>

                            <div class="summary-box mb-4">
                                <div class="summary-row">
                                    <span class="summary-label">Waktu</span>
                                    <span class="summary-value"><?= htmlspecialchars($dt_submit['tanggal']) ?>, <?= htmlspecialchars($dt_submit['waktu']) ?></span>
                                </div>
                                <div class="summary-row">
                                    <span class="summary-label">Nama</span>
                                    <span class="summary-value"><?= htmlspecialchars($last['guest_name']) ?></span>
                                </div>
                                <?php if (!empty($last['institution'])): ?>
                                    <div class="summary-row">
                                        <span class="summary-label">Instansi</span>
                                        <span class="summary-value"><?= htmlspecialchars($last['institution']) ?></span>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($last['address'])): ?>
                                    <div class="summary-row">
                                        <span class="summary-label">Alamat</span>
                                        <span class="summary-value"><?= htmlspecialchars($last['address']) ?></span>
                                    </div>
                                <?php endif; ?>
                                <div class="summary-row">
                                    <span class="summary-label">No. Telp / WA</span>
                                    <span class="summary-value"><?= htmlspecialchars($last['phone_number']) ?></span>
                                </div>
                                <?php if (!empty($last['email'])): ?>
                                    <div class="summary-row">
                                        <span class="summary-label">Email</span>
                                        <span class="summary-value"><?= htmlspecialchars($last['email']) ?></span>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($last['host_name'])): ?>
                                    <div class="summary-row">
                                        <span class="summary-label">Bertemu Dengan</span>
                                        <span class="summary-value"><?= htmlspecialchars($last['host_name']) ?></span>
                                    </div>
                                <?php endif; ?>
                                <div class="summary-row">
                                    <span class="summary-label">Keperluan</span>
                                    <span class="summary-value"><?= htmlspecialchars($last['purpose']) ?></span>
                                </div>
                            </div>

                            <div class="d-grid gap-2">
                                <a href="?page=guest" class="btn btn-primary btn-lg py-2 fw-semibold">
                                    <i class="bi bi-arrow-left me-2"></i>Isi Form Tamu Baru
                                </a>
                            </div>
                        </div>
                    </div>

                    <div class="text-center mt-4">
                        <small class="text-white-50">&copy; 2026 Kantor Unit Prambanan</small>
                    </div>
                </div>
            </div>
        </div>
        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    </body>

    </html>

<?php else: ?>
    <!-- ==========================================
         HALAMAN 5: FORM BUKU TAMU (DEFAULT)
    =========================================== -->
    <?php
    // Muat daftar Provinsi langsung lewat PHP
    $provinsi_list = [];
    $wilayah_err   = '';
    try {
        $stmt_prov     = $pdo->query("SELECT kode, nama FROM wilayah WHERE CHAR_LENGTH(kode) = 2 ORDER BY nama ASC");
        $provinsi_list = $stmt_prov->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('Error load provinsi: ' . $e->getMessage());
        $wilayah_err = 'Daftar wilayah belum dapat dimuat.';
    }

    // Muat daftar Pejabat / Jabatan langsung dari database
    $pejabat_list = [];
    try {
        $stmt_pj      = $pdo->query("SELECT nama, jabatan FROM jabatan ORDER BY id_pejabat ASC");
        $pejabat_list = $stmt_pj->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('Error load pejabat datalist: ' . $e->getMessage());
        $pejabat_list = [];
    }
    ?>
    <!DOCTYPE html>
    <html lang="id">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Buku Tamu Digital</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
        <style>
            body {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                min-height: 100vh;
                padding: 40px 0;
            }

            .card {
                border-radius: 15px;
                box-shadow: 0 15px 35px rgba(0, 0, 0, 0.2);
                border: none;
            }

            .card-body {
                padding: 2rem;
            }

            .btn-primary {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                border: none;
                transition: transform 0.2s;
            }

            .btn-primary:hover {
                transform: translateY(-2px);
                box-shadow: 0 5px 15px rgba(102, 126, 234, 0.4);
            }

            .form-control:focus,
            .form-select:focus {
                border-color: #667eea;
                box-shadow: 0 0 0 0.25rem rgba(102, 126, 234, 0.25);
            }

            .required-star {
                color: #dc3545;
                font-weight: bold;
            }

            .alert {
                border-radius: 10px;
            }
        </style>
    </head>

    <body>
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-md-8 col-lg-6">
                    <div class="card shadow-sm border-0">
                        <div class="">
                            <img src="header-buku-tamu.png" class="card-img-top img-fluid" alt="Header Buku Tamu">
                        </div>
                        <div class="card-body p-4">

                            <?php if ($alert_msg): ?>
                                <div class="alert alert-<?= htmlspecialchars($alert_type) ?> alert-dismissible fade show" role="alert">
                                    <?= htmlspecialchars($alert_msg) ?>
                                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                                </div>
                            <?php endif; ?>

                            <form action="?page=guest" method="POST" id="guestForm">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">

                                <div class="mb-3">
                                    <label for="guest_name" class="form-label fw-semibold">
                                        Nama Lengkap <span class="required-star">*</span>
                                    </label>
                                    <input type="text" class="form-control" id="guest_name" name="guest_name"
                                        placeholder="Masukkan nama lengkap" required
                                        value="<?= htmlspecialchars($old_input['guest_name']) ?>">
                                </div>

                                <div class="mb-3">
                                    <label for="institution" class="form-label fw-semibold">Instansi / Perusahaan</label>
                                    <input type="text" class="form-control" id="institution" name="institution"
                                        placeholder="Masukkan nama instansi / perusahaan"
                                        value="<?= htmlspecialchars($old_input['institution']) ?>">
                                    <small class="text-muted">Opsional</small>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label fw-semibold">Alamat</label>
                                    <div class="row g-2 mb-2">
                                        <div class="col-md-6">
                                            <select class="form-select" id="provinsi" name="provinsi">
                                                <option value="">-- Pilih Provinsi --</option>
                                                <?php foreach ($provinsi_list as $p): ?>
                                                    <option value="<?= htmlspecialchars($p['kode']) ?>"><?= htmlspecialchars($p['nama']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <input type="hidden" name="provinsi_nama" id="provinsi_nama">
                                        </div>
                                        <div class="col-md-6">
                                            <select class="form-select" id="kabupaten" name="kabupaten" disabled>
                                                <option value="">-- Pilih Kabupaten/Kota --</option>
                                            </select>
                                            <input type="hidden" name="kabupaten_nama" id="kabupaten_nama">
                                        </div>
                                        <div class="col-md-6">
                                            <select class="form-select" id="kecamatan" name="kecamatan" disabled>
                                                <option value="">-- Pilih Kecamatan --</option>
                                            </select>
                                            <input type="hidden" name="kecamatan_nama" id="kecamatan_nama">
                                        </div>
                                        <div class="col-md-6">
                                            <select class="form-select" id="desa" name="desa" disabled>
                                                <option value="">-- Pilih Desa/Kelurahan --</option>
                                            </select>
                                            <input type="hidden" name="desa_nama" id="desa_nama">
                                        </div>
                                    </div>
                                    <?php if ($wilayah_err !== ''): ?>
                                        <small class="text-danger d-block mb-2"><?= htmlspecialchars($wilayah_err) ?></small>
                                    <?php endif; ?>
                                    <textarea class="form-control" id="address_detail" name="address_detail" rows="2"
                                        placeholder="Detail alamat (Jalan, RT/RW, Nomor Rumah - Opsional)"><?= htmlspecialchars($old_input['address_detail']) ?></textarea>
                                </div>

                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label for="phone_number" class="form-label fw-semibold">
                                            No. Telp / WA <span class="required-star">*</span>
                                        </label>
                                        <input type="tel" class="form-control" id="phone_number" name="phone_number"
                                            inputmode="numeric" pattern="[0-9+\-\s]{9,18}"
                                            placeholder="Contoh: 081234567890" required
                                            oninput="this.value = this.value.replace(/[^0-9+\-\s]/g, '')"
                                            value="<?= htmlspecialchars($old_input['phone_number']) ?>">
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label for="email" class="form-label fw-semibold">Email</label>
                                        <input type="email" class="form-control" id="email" name="email"
                                            placeholder="nama@email.com"
                                            value="<?= htmlspecialchars($old_input['email']) ?>">
                                        <small class="text-muted">Opsional</small>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label for="host_name" class="form-label fw-semibold">Bertemu Dengan</label>
                                    <input type="text" class="form-control" id="host_name" name="host_name" list="daftar_pejabat"
                                        placeholder="Pilih dari daftar atau ketik nama / divisi..."
                                        value="<?= htmlspecialchars($old_input['host_name']) ?>" autocomplete="off">
                                    <datalist id="daftar_pejabat">
                                        <?php foreach ($pejabat_list as $pj): ?>
                                            <?php $label_pj = cleanText($pj['nama']) . ' - ' . cleanText($pj['jabatan']); ?>
                                            <option value="<?= htmlspecialchars($label_pj) ?>"></option>
                                        <?php endforeach; ?>
                                    </datalist>
                                    <small class="text-muted">Opsional — klik untuk memilih, atau ketik manual jika nama tidak ada</small>
                                </div>

                                <div class="mb-3">
                                    <label for="purpose" class="form-label fw-semibold">
                                        Keperluan / Tujuan <span class="required-star">*</span>
                                    </label>
                                    <textarea class="form-control" id="purpose" name="purpose" rows="3"
                                        placeholder="Jelaskan keperluan kunjungan" required><?= htmlspecialchars($old_input['purpose']) ?></textarea>
                                </div>

                                <div class="d-grid gap-2 mt-4">
                                    <button type="submit" class="btn btn-primary btn-lg py-2 fw-semibold">
                                        <i class="bi bi-send me-2"></i>Kirim Data Tamu
                                    </button>
                                </div>
                            </form>

                            <div class="text-center mt-4">
                                <a href="?page=login" class="text-decoration-none text-secondary small">
                                    <i class="bi bi-shield-lock me-1"></i> Login Admin
                                </a>

                            </div>
                        </div>
                    </div>

                    <div class="text-center mt-4">
                        <small class="text-white-50">&copy; 2026 Kantor Unit Prambanan</small>
                    </div>
                </div>
            </div>
        </div>
        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
        <script>
            const provSelect = document.getElementById('provinsi');
            const kabSelect = document.getElementById('kabupaten');
            const kecSelect = document.getElementById('kecamatan');
            const desaSelect = document.getElementById('desa');

            const provNama = document.getElementById('provinsi_nama');
            const kabNama = document.getElementById('kabupaten_nama');
            const kecNama = document.getElementById('kecamatan_nama');
            const desaNama = document.getElementById('desa_nama');

            async function loadWilayah(selectEl, url, placeholder) {
                selectEl.innerHTML = `<option value="">-- ${placeholder} --</option>`;
                selectEl.disabled = true;
                try {
                    const res = await fetch(url);
                    const list = await res.json();
                    list.forEach(item => {
                        const opt = document.createElement('option');
                        opt.value = item.kode;
                        opt.textContent = item.nama;
                        selectEl.appendChild(opt);
                    });
                    if (list.length > 0) selectEl.disabled = false;
                } catch (err) {
                    console.error('Gagal memuat data wilayah:', err);
                }
            }

            provSelect.addEventListener('change', () => {
                provNama.value = provSelect.value ? provSelect.options[provSelect.selectedIndex].text : '';
                kabNama.value = kecNama.value = desaNama.value = '';

                kabSelect.innerHTML = '<option value="">-- Pilih Kabupaten/Kota --</option>';
                kecSelect.innerHTML = '<option value="">-- Pilih Kecamatan --</option>';
                desaSelect.innerHTML = '<option value="">-- Pilih Desa/Kelurahan --</option>';
                kabSelect.disabled = kecSelect.disabled = desaSelect.disabled = true;

                if (provSelect.value) {
                    loadWilayah(kabSelect, `?action=get_wilayah&tipe=kabupaten&kode=${encodeURIComponent(provSelect.value)}`, 'Pilih Kabupaten/Kota');
                }
            });

            kabSelect.addEventListener('change', () => {
                kabNama.value = kabSelect.value ? kabSelect.options[kabSelect.selectedIndex].text : '';
                kecNama.value = desaNama.value = '';

                kecSelect.innerHTML = '<option value="">-- Pilih Kecamatan --</option>';
                desaSelect.innerHTML = '<option value="">-- Pilih Desa/Kelurahan --</option>';
                kecSelect.disabled = desaSelect.disabled = true;

                if (kabSelect.value) {
                    loadWilayah(kecSelect, `?action=get_wilayah&tipe=kecamatan&kode=${encodeURIComponent(kabSelect.value)}`, 'Pilih Kecamatan');
                }
            });

            kecSelect.addEventListener('change', () => {
                kecNama.value = kecSelect.value ? kecSelect.options[kecSelect.selectedIndex].text : '';
                desaNama.value = '';

                desaSelect.innerHTML = '<option value="">-- Pilih Desa/Kelurahan --</option>';
                desaSelect.disabled = true;

                if (kecSelect.value) {
                    loadWilayah(desaSelect, `?action=get_wilayah&tipe=desa&kode=${encodeURIComponent(kecSelect.value)}`, 'Pilih Desa/Kelurahan');
                }
            });

            desaSelect.addEventListener('change', () => {
                desaNama.value = desaSelect.value ? desaSelect.options[desaSelect.selectedIndex].text : '';
            });
        </script>
    </body>

    </html>
<?php endif; ?>