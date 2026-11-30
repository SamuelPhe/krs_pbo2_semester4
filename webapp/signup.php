<?php
declare(strict_types=1);

require __DIR__ . '/config.php';

// Pendaftaran publik hanya membuat akun Mahasiswa; akun staf tetap dikelola Admin.
if (is_array($_SESSION['krs_user'] ?? null)) {
    header('Location: index.php', true, 303);
    exit;
}

$error = '';
$formValues = [
    'nama_mahasiswa' => '',
    'angkatan' => '',
    'semester' => '',
    'id_prodi' => '',
];
$programs = [];

// Ignore non-string POST values instead of casting malicious arrays to strings.
$postString = static function (string $key): string {
    $value = $_POST[$key] ?? '';
    return is_string($value) ? $value : '';
};

try {
    $pdo = krs_db();
    $programs = $pdo->query(
        'SELECT id_prodi, nama_prodi FROM prodi ORDER BY nama_prodi'
    )->fetchAll();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $knownToken = (string)($_SESSION['csrf_token'] ?? '');
        $sentToken = $postString('csrf_token');

        if ($knownToken === '' || !hash_equals($knownToken, $sentToken)) {
            http_response_code(403);
            $error = 'Sesi formulir tidak valid. Muat ulang halaman dan coba lagi.';
        } else {
            $formValues = [
                'nama_mahasiswa' => trim($postString('nama_mahasiswa')),
                'angkatan' => trim($postString('angkatan')),
                'semester' => trim($postString('semester')),
                'id_prodi' => trim($postString('id_prodi')),
            ];
            $name = $formValues['nama_mahasiswa'];
            $password = $postString('password');
            $confirmation = $postString('confirm_password');
            $nameLength = preg_match_all('/./us', $name, $characters);
            $cohort = filter_var($formValues['angkatan'], FILTER_VALIDATE_INT);
            $semester = filter_var($formValues['semester'], FILTER_VALIDATE_INT);
            $programId = filter_var($formValues['id_prodi'], FILTER_VALIDATE_INT);

            if ($name === '' || $nameLength === false || $nameLength > 50) {
                $error = 'Nama wajib diisi dan tidak boleh lebih dari 50 karakter.';
            } elseif ($cohort === false || $cohort < 1 || $cohort > 9999) {
                $error = 'Angkatan harus berupa angka antara 1 dan 9999.';
            } elseif ($semester === false || $semester < 1 || $semester > 14) {
                $error = 'Semester harus berupa angka antara 1 dan 14.';
            } elseif ($programId === false || $programId < 1) {
                $error = 'Pilih program studi yang valid.';
            } elseif ($password === '' || $confirmation === '') {
                $error = 'Password dan konfirmasi password wajib diisi.';
            } elseif (strlen($password) < 8 || strlen($password) > 1024) {
                $error = 'Password harus terdiri dari 8 sampai 1024 karakter.';
            } elseif (!hash_equals($password, $confirmation)) {
                $error = 'Konfirmasi password tidak cocok.';
            } else {
                // Periksa ulang pilihan prodi di server; nilai dari dropdown tidak dipercaya.
                $programCheck = $pdo->prepare(
                    'SELECT id_prodi FROM prodi WHERE id_prodi = ? LIMIT 1'
                );
                $programCheck->execute([$programId]);

                if (!$programCheck->fetchColumn()) {
                    $error = 'Program studi yang dipilih tidak ditemukan.';
                } else {
                    // Seperti form Swing, dosen PA belum ditetapkan saat akun dibuat.
                    $insert = $pdo->prepare(
                        'INSERT INTO mahasiswa
                            (id_prodi, id_dosen_pa, nama_mahasiswa, angkatan, semester, password)
                         VALUES (?, NULL, ?, ?, ?, ?)'
                    );
                    $insert->execute([
                        $programId,
                        $name,
                        $cohort,
                        $semester,
                        krs_password_hash($password),
                    ]);

                    session_regenerate_id(true);
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                    $_SESSION['krs_signup_flash'] = 'Pendaftaran berhasil. Silakan login menggunakan nama dan password yang baru dibuat.';
                    header('Location: index.php', true, 303);
                    exit;
                }
            }
        }
    }

    if (!$programs && $error === '') {
        $error = 'Data program studi belum tersedia. Pendaftaran belum dapat dilakukan.';
    }
} catch (PDOException $exception) {
    error_log('KRS signup database error: ' . $exception->getMessage());
    if ((string)$exception->getCode() === '23000') {
        $error = 'Nama mahasiswa sudah digunakan. Silakan pilih nama lain.';
    } else {
        http_response_code(500);
        $error = 'Pendaftaran tidak dapat diproses saat ini. Periksa koneksi database.';
    }
} catch (Throwable $exception) {
    error_log('KRS signup error: ' . $exception->getMessage());
    http_response_code(500);
    $error = 'Form pendaftaran tidak dapat dimuat saat ini.';
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign Up — KRS</title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;padding:14px;background:#e7e9eb;color:#1f2e2c;font:15px/1.45 "Segoe UI",Arial,sans-serif;display:grid;place-items:center}
.page{width:min(1024px,100%)}
.signup-screen{position:relative;width:100%;aspect-ratio:1024/600;overflow:hidden;background:#fff;box-shadow:0 15px 45px #182d2a30}
.signup-bg{position:absolute;inset:0;width:100%;height:100%;object-fit:fill;user-select:none;pointer-events:none}
.signup-form{position:absolute;inset:0}
.field{position:absolute;display:flex}
.field label,.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
.field input,.field select{width:100%;height:100%;min-height:40px;padding:0 12px;border:1px solid #b7c3c8;background:#fff;color:#23383b;font:16px "Segoe UI",Arial,sans-serif;outline-color:#147d77}
.name{left:11.72%;top:36.67%;width:33.2%;height:6.67%}
.password{left:11.72%;top:48.33%;width:33.2%;height:6.67%}
.confirm{left:11.72%;top:60%;width:33.2%;height:6.67%}
.cohort{left:53.71%;top:36.67%;width:34.18%;height:6.67%}
.semester{left:53.71%;top:48.33%;width:34.18%;height:6.67%}
.program{left:53.71%;top:60%;width:34.18%;height:6.67%}
.show-password{position:absolute;left:6.8%;top:50%;width:20px;height:20px;display:flex;align-items:center;justify-content:center;cursor:pointer}
.show-password input{width:18px;height:18px;accent-color:#08796e}
.submit{position:absolute;left:39.06%;top:71.67%;width:22.46%;height:8.33%;border:0;border-radius:3px;background:#08796e;color:#fff;font:700 18px "Segoe UI",Arial,sans-serif;cursor:pointer}
.submit:hover{background:#00665f}
.submit:disabled{background:#899894;cursor:not-allowed}
.login{position:absolute;left:61.52%;top:81.67%;width:9%;height:5%;display:flex;align-items:center;justify-content:center;color:#1468b1;text-decoration:underline;font-size:14px}
.error{position:absolute;left:34.18%;top:12%;width:49%;padding:9px 12px;background:#fff0f0;border:1px solid #e6b5b5;color:#922d2d;font-size:13px;z-index:2}
.note{margin:12px 0 0;text-align:center;color:#647773;font-size:12px}
@media(max-width:720px){
 body{display:block;padding:12px}
 .page{width:min(620px,100%);margin:0 auto}
 .signup-screen{aspect-ratio:auto;overflow:visible;border:1px solid #dce4e3;border-top:5px solid #08796e}
 .signup-bg{display:none}
 .signup-form{position:relative;display:grid;gap:14px;padding:22px;background:#fff}
 .field{position:static;display:flex;flex-direction:column;gap:6px;width:100%;height:auto}
 .field label{position:static;width:auto;height:auto;padding:0;margin:0;overflow:visible;clip:auto;white-space:normal;border:0;font-weight:600;color:#314542}
 .field input,.field select{width:100%;height:44px;min-height:44px;border-radius:3px}
 .show-password{position:static;width:auto;height:auto;justify-content:flex-start;gap:7px;font-size:13px;color:#465b56}
 .show-password input{width:18px;height:18px}
 .show-password .sr-only{position:static;width:auto;height:auto;padding:0;margin:0;overflow:visible;clip:auto;white-space:normal;border:0}
 .submit,.login{position:static;width:100%;height:46px}
 .login{display:block;padding:12px;text-align:center}
 .error{position:static;width:auto;margin:0}
 .note{padding:0 5px;line-height:1.5}
}
</style>
<link rel="stylesheet" href="ui.css?v=20261122">
</head>
<body>
<main class="page">
<section class="signup-screen">
<img class="signup-bg" src="https://raw.githubusercontent.com/SamuelPhe/krs_pbo2_semester4/master/src/main/resources/desain/sign%20up.png" alt="">
<?php if ($error !== ''): ?><div class="error" role="alert"><?=krs_e($error)?></div><?php endif; ?>
<form class="signup-form" method="post" action="signup.php" autocomplete="on">
<input type="hidden" name="csrf_token" value="<?=krs_e((string)($_SESSION['csrf_token'] ?? ''))?>">
<div class="field name">
<label for="nama_mahasiswa">Nama Lengkap</label>
<input id="nama_mahasiswa" name="nama_mahasiswa" type="text" maxlength="50" value="<?=krs_e($formValues['nama_mahasiswa'])?>" autocomplete="name" required>
</div>
<div class="field password">
<label for="password">Password</label>
<input id="password" name="password" type="password" minlength="8" maxlength="1024" autocomplete="new-password" required>
</div>
<div class="field confirm">
<label for="confirm_password">Konfirmasi Password</label>
<input id="confirm_password" name="confirm_password" type="password" minlength="8" maxlength="1024" autocomplete="new-password" required>
</div>
<div class="field cohort">
<label for="angkatan">Angkatan</label>
<input id="angkatan" name="angkatan" type="number" min="1" max="9999" step="1" inputmode="numeric" value="<?=krs_e($formValues['angkatan'])?>" required>
</div>
<div class="field semester">
<label for="semester">Semester</label>
<input id="semester" name="semester" type="number" min="1" max="14" step="1" inputmode="numeric" value="<?=krs_e($formValues['semester'])?>" required>
</div>
<div class="field program">
<label for="id_prodi">Program Studi</label>
<select id="id_prodi" name="id_prodi" required <?=(!$programs ? 'disabled' : '')?>>
<option value="">-- Pilih Program Studi --</option>
<?php foreach ($programs as $program): ?>
<option value="<?=krs_e((string)$program['id_prodi'])?>" <?=($formValues['id_prodi'] === (string)$program['id_prodi'] ? 'selected' : '')?>><?=krs_e((string)$program['nama_prodi'])?></option>
<?php endforeach; ?>
</select>
</div>
<label class="show-password" for="show_password">
<input id="show_password" type="checkbox" onchange="const type=this.checked?'text':'password';document.getElementById('password').type=type;document.getElementById('confirm_password').type=type">
<span class="sr-only">Tampilkan password</span>
</label>
<button class="submit" type="submit" <?=(!$programs ? 'disabled' : '')?>>Sign Up</button>
<a class="login" href="index.php">Login</a>
</form>
</section>
<p class="note">Dosen PA akan ditetapkan oleh Admin. Setelah penetapan, Anda dapat mengajukan KRS sesuai sesi yang dibuka.</p>
</main>
</body>
</html>
