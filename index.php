<?php
session_start();
date_default_timezone_set('Asia/Jakarta');

require_once 'config/database.php';

// Definisikan kredensial login admin
$admin_user = 'admin';
$admin_pass = 'admin123';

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

// ==========================================
// ENDPOINT AJAX DATA WILAYAH (PDO)
// ==========================================
if ($action === 'get_wilayah') {
    header('Content-Type: application/json');

    $tipe = $_GET['tipe'] ?? '';
    $kode = $_GET['kode'] ?? '';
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
        $data = [];
    }

    echo json_encode($data);
    exit;
}

// ==========================================
// LOGIKA AKSI (LOGOUT, DELETE, LOGIN, CRUD JABATAN, INSERT)
// ==========================================

// 1. Logout Admin
if ($action === 'logout') {
    session_destroy();
    header("Location: ?page=login");
    exit;
}



// 3. Hapus Data Pejabat/Jabatan (Khusus Admin)
if ($action === 'delete_jabatan' && isset($_GET['id'])) {
    if (!isset($_SESSION['admin_logged_in'])) {
        header("Location: ?page=login");
        exit;
    }
    $id = (int)$_GET['id'];
    try {
        $stmt = $pdo->prepare("DELETE FROM jabatan WHERE id_pejabat = :id");
        $stmt->execute(['id' => $id]);
        $alert_msg  = "Data pejabat berhasil dihapus.";
        $alert_type = "success";
    } catch (PDOException $e) {
        $alert_msg  = "Gagal menghapus data pejabat: " . $e->getMessage();
        $alert_type = "danger";
    }
    $page = 'jabatan';
}

// 4. Proses Login Admin
if ($page === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $in_user = trim($_POST['username'] ?? '');
    $in_pass = trim($_POST['password'] ?? '');

    if ($in_user === $admin_user && $in_pass === $admin_pass) {
        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_user']      = $in_user;
        header("Location: ?page=admin");
        exit;
    } else {
        $alert_msg  = "Username atau password salah!";
        $alert_type = "danger";
    }
}

// 5. Proteksi Halaman Admin & Kelola Jabatan
if (($page === 'admin' || $page === 'jabatan') && !isset($_SESSION['admin_logged_in'])) {
    header("Location: ?page=login");
    exit;
}

// 6. Proses Tambah / Edit Data Jabatan (Khusus Admin)
if ($page === 'jabatan' && $_SERVER['REQUEST_METHOD'] === 'POST') {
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
            $alert_msg  = "Gagal menyimpan data pejabat: " . $e->getMessage();
            $alert_type = "danger";
        }
    }
}

// 7. Proses Simpan Data Buku Tamu - Menggunakan PDO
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

    // Gabungkan komponen wilayah menjadi satu string alamat lengkap
    $parts = array_filter([$address_detail, $desa_nama, $kecamatan_nama, $kabupaten_nama, $provinsi_nama]);
    $address = implode(', ', $parts);

    if ($guest_name === '' || $phone_number === '' || $purpose === '') {
        $alert_msg  = "Nama, No. Telp/WA, dan Keperluan wajib diisi!";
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
            $alert_msg  = "Terjadi kesalahan saat menyimpan data: " . $e->getMessage();
            $alert_type = "danger";
            $old_input  = compact('guest_name', 'institution', 'address_detail', 'phone_number', 'email', 'host_name', 'purpose');
        }
    }
}

// Proteksi Halaman Terima Kasih
if ($page === 'thanks' && !isset($_SESSION['last_guest'])) {
    header("Location: ?page=guest");
    exit;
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
?>

<?php if ($page === 'admin'): ?>
    <!-- ==========================================
         HALAMAN 1: DASHBOARD ADMIN (DAFTAR TAMU)
    =========================================== -->
    <?php
    $search = trim($_GET['search'] ?? '');
    if ($search !== '') {
        $stmt = $pdo->prepare("SELECT * FROM guests 
                               WHERE guest_name LIKE :s 
                                  OR institution LIKE :s
                                  OR address LIKE :s 
                                  OR purpose LIKE :s 
                                  OR host_name LIKE :s 
                               ORDER BY id DESC");
        $stmt->execute(['s' => "%$search%"]);
        $guests = $stmt->fetchAll();
    } else {
        $stmt = $pdo->query("SELECT * FROM guests ORDER BY id DESC");
        $guests = $stmt->fetchAll();
    }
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
                    <a href="?action=logout" class="btn btn-outline-light btn-sm" onclick="return confirm('Apakah Anda yakin ingin keluar?');">
                        <i class="bi bi-box-arrow-right me-1"></i> Log Out
                    </a>
                </div>
            </div>
        </nav>

        <div class="container pb-5">
            <?php if ($alert_msg): ?>
                <div class="alert alert-<?= $alert_type ?> alert-dismissible fade show" role="alert">
                    <?= htmlspecialchars($alert_msg) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-3 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                    <h5 class="mb-0 fw-bold"><i class="bi bi-table me-2"></i>Daftar Tamu Masuk</h5>

                    <form action="" method="GET" class="d-flex gap-2 col-md-5">
                        <input type="hidden" name="page" value="admin">
                        <div class="input-group">
                            <input type="text" name="search" class="form-control" placeholder="Cari nama, instansi, alamat..." value="<?= htmlspecialchars($search) ?>">
                            <button class="btn btn-outline-primary" type="submit"><i class="bi bi-search"></i> Cari</button>
                            <?php if ($search !== ''): ?>
                                <a href="?page=admin" class="btn btn-outline-secondary">Reset</a>
                            <?php endif; ?>
                        </div>
                    </form>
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
                                        $dt = formatTanggalIndo($row['created_at']);
                                        $wa_clean = formatWaNumber($row['phone_number']);
                                        ?>
                                        <tr>
                                            <td class="text-center fw-bold"><?= $no++ ?></td>
                                            <td>
                                                <small class="d-block fw-semibold text-dark"><?= $dt['tanggal'] ?></small>
                                                <small class="text-muted"><i class="bi bi-clock me-1"></i><?= $dt['waktu'] ?></small>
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
                                                    <a href="https://wa.me/<?= $wa_clean ?>" target="_blank" class="text-decoration-none text-success fw-semibold">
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
                                        <td colspan="9" class="text-center py-4 text-muted">Belum ada data tamu yang ditemukan.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    </body>

    </html>

<?php elseif ($page === 'jabatan'): ?>
    <!-- ==========================================
         HALAMAN 2: KELOLA PEJABAT / JABATAN (ADMIN)
    =========================================== -->
    <?php
    $jabatan_list = [];
    try {
        $stmt_j = $pdo->query("SELECT id_pejabat, nama, jabatan FROM jabatan ORDER BY id_pejabat ASC");
        $jabatan_list = $stmt_j->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $alert_msg  = "Gagal memuat tabel jabatan: " . $e->getMessage();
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
                    <a href="?action=logout" class="btn btn-outline-light btn-sm" onclick="return confirm('Apakah Anda yakin ingin keluar?');">
                        <i class="bi bi-box-arrow-right me-1"></i> Log Out
                    </a>
                </div>
            </div>
        </nav>

        <div class="container pb-5">
            <?php if ($alert_msg): ?>
                <div class="alert alert-<?= $alert_type ?> alert-dismissible fade show" role="alert">
                    <?= htmlspecialchars($alert_msg) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-3 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
                    <h5 class="mb-0 fw-bold"><i class="bi bi-people-fill me-2"></i>Daftar Pejabat / Jabatan (Bertemu Dengan)</h5>
                    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modalJabatan" onclick="openAddModal()">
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
                                                    class="btn btn-outline-primary btn-sm me-1"
                                                    title="Edit"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#modalJabatan"
                                                    onclick='openEditModal(<?= (int)$j["id_pejabat"] ?>, <?= json_encode($nama_clean) ?>, <?= json_encode($jabatan_clean) ?>)'>
                                                    <i class="bi bi-pencil"></i>
                                                </button>
                                                <a href="?page=jabatan&action=delete_jabatan&id=<?= (int)$j['id_pejabat'] ?>"
                                                    class="btn btn-outline-danger btn-sm"
                                                    onclick="return confirm('Yakin ingin menghapus pejabat ini?')"
                                                    title="Hapus">
                                                    <i class="bi bi-trash"></i>
                                                </a>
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
            function openAddModal() {
                document.getElementById('modalJabatanTitle').textContent = 'Tambah Pejabat';
                document.getElementById('input_id_pejabat').value = '0';
                document.getElementById('input_nama').value = '';
                document.getElementById('input_jabatan').value = '';
            }

            function openEditModal(id, nama, jabatan) {
                document.getElementById('modalJabatanTitle').textContent = 'Edit Pejabat';
                document.getElementById('input_id_pejabat').value = id;
                document.getElementById('input_nama').value = nama;
                document.getElementById('input_jabatan').value = jabatan;
            }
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
                                <div class="alert alert-<?= $alert_type ?> py-2 small" role="alert">
                                    <?= htmlspecialchars($alert_msg) ?>
                                </div>
                            <?php endif; ?>

                            <form action="?page=login" method="POST">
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
    $last = $_SESSION['last_guest'];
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
        $stmt_prov = $pdo->query("SELECT kode, nama FROM wilayah WHERE CHAR_LENGTH(kode) = 2 ORDER BY nama ASC");
        $provinsi_list = $stmt_prov->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $wilayah_err = $e->getMessage();
    }

    // Muat daftar Pejabat / Jabatan langsung dari database
    $pejabat_list = [];
    try {
        $stmt_pj = $pdo->query("SELECT nama, jabatan FROM jabatan ORDER BY id_pejabat ASC");
        $pejabat_list = $stmt_pj->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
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
                                <div class="alert alert-<?= $alert_type ?> alert-dismissible fade show" role="alert">
                                    <?= htmlspecialchars($alert_msg) ?>
                                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                                </div>
                            <?php endif; ?>

                            <form action="?page=guest" method="POST" id="guestForm">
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
                                        <small class="text-danger d-block mb-2">Error DB wilayah: <?= htmlspecialchars($wilayah_err) ?></small>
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
