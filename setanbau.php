<?php
/**
 * Simple File Manager + Terminal - single file
 * Fitur: upload (multi), buat folder, buat file, edit/simpan, download,
 *        rename, chmod, hapus file & folder (rekursif), breadcrumb klik-langsung,
 *        serta terminal perintah shell.
 * Kompatibel: PHP 7.0+ dan PHP 8.x
 */

/* ===================== KONFIGURASI ===================== */
$FM_CONFIG = array(
    // Judul halaman
    'title'          => 'File Manager & Terminal',

    // Hasil password_hash(). Kosongkan = tool terkunci (hanya mode setup).
    'password_hash'  => '$2a$12$XxmyVlcBFAsIeC/Ntd0A8uJUC2M4guvNYIP0ScFOJOvY1kDbVtcjK',

    // Folder awal saat pertama kali dibuka. null = folder tempat file ini berada.
    'root'           => null,

    // Kosong = semua IP boleh. Contoh: array('103.28.14.7', '127.0.0.1')
    'allow_ips'      => array(),

    // Batas ukuran per file upload (MB). Tetap tunduk pada upload_max_filesize/post_max_size PHP.
    'max_upload_mb'  => 64,

    // Nama session (biar tidak tabrakan dengan session aplikasi lain).
    'session_name'   => 'fmsid',

    // Tampilkan file/folder berawalan titik.
    'show_dotfiles'  => true,
);
/* ======================================================= */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
ini_set('display_errors', '0');

/* ------------------------- util ------------------------- */
function fm_h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

function fm_norm($p)
{
    $p = str_replace('\\', '/', (string) $p);
    $p = preg_replace('#/+#', '/', $p);
    if ($p !== '/') {
        $p = rtrim($p, '/');
    }
    return $p === '' ? '/' : $p;
}

function fm_initial_dir()
{
    global $FM_CONFIG;
    $r  = $FM_CONFIG['root'] === null ? __DIR__ : $FM_CONFIG['root'];
    $rp = @realpath($r);
    return fm_norm($rp !== false ? $rp : $r);
}

/**
 * Resolusi path absolut atau relatif terhadap $baseDir.
 * Mendukung navigasi naik/turun direktori di sistem file.
 */
function fm_resolve_dir($target, $baseDir = null)
{
    $base = $baseDir === null ? fm_initial_dir() : fm_norm($baseDir);
    $raw  = trim((string) $target);
    if ($raw === '' || $raw === '.') {
        $cand = $base;
    } elseif ($raw === '~') {
        $home = getenv('HOME');
        $cand = ($home !== false && $home !== '') ? $home : $base;
    } elseif (strpos($raw, '~/') === 0) {
        $home = getenv('HOME');
        $cand = (($home !== false && $home !== '') ? $home : $base) . '/' . substr($raw, 2);
    } elseif (strpos($raw, '/') === 0 || preg_match('#^[A-Za-z]:[/\\\\]#', $raw)) {
        $cand = $raw;
    } else {
        $cand = $base . '/' . $raw;
    }

    $real = @realpath($cand);
    if ($real !== false) {
        return fm_norm($real);
    }

    // Normalisasi manual jika path belum ada
    $isWinDrive = preg_match('#^([A-Za-z]:)(/.*)?$#', fm_norm($cand), $m);
    $prefix = $isWinDrive ? $m[1] : '';
    $rest   = $isWinDrive ? (isset($m[2]) ? $m[2] : '') : fm_norm($cand);

    $parts = array();
    foreach (explode('/', $rest) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $seg;
    }
    $out = ($prefix !== '' ? $prefix : '') . '/' . implode('/', $parts);
    return fm_norm($out);
}

function fm_child_path($dirAbs, $name)
{
    $clean = fm_clean_name($name);
    if ($clean === '') return null;
    $dir = fm_norm($dirAbs);
    return fm_norm(($dir === '/' ? '' : $dir) . '/' . $clean);
}

function fm_size($bytes)
{
    $u = array('B', 'KB', 'MB', 'GB', 'TB');
    $i = 0;
    $b = (float) max(0, $bytes);
    while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; }
    return ($i === 0 ? (string) (int) $b : number_format($b, 1)) . ' ' . $u[$i];
}

function fm_perm($abs)
{
    $p = @fileperms($abs);
    if ($p === false) return '????';
    return substr(sprintf('%o', $p), -4);
}

function fm_flash($msg, $type = 'ok')
{
    $_SESSION['fm_flash'] = array($type, $msg);
}

function fm_take_flash()
{
    if (empty($_SESSION['fm_flash'])) return null;
    $f = $_SESSION['fm_flash'];
    unset($_SESSION['fm_flash']);
    return $f;
}

function fm_clean_name($name)
{
    $name = basename(str_replace('\\', '/', (string) $name));
    $name = str_replace(array("\0", '/', '\\'), '', $name);
    $name = trim($name);
    if ($name === '' || $name === '.' || $name === '..') return '';
    return $name;
}

function fm_rmdir($abs)
{
    if (is_link($abs) || is_file($abs)) return @unlink($abs);
    if (!is_dir($abs)) return true;
    $ok = true;
    foreach ((array) @scandir($abs) as $e) {
        if ($e === '.' || $e === '..' || $e === '') continue;
        $ok = fm_rmdir($abs . '/' . $e) && $ok;
    }
    return @rmdir($abs) && $ok;
}

function fm_client_ip()
{
    return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
}

function fm_url($params = array())
{
    $self = basename(__FILE__);
    if (!$params) return $self;
    $qs = array();
    foreach ($params as $k => $v) {
        if ($v === null || $v === '') continue;
        $qs[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
    }
    return $self . ($qs ? '?' . implode('&', $qs) : '');
}

function fm_run_shell($cmd, $cwd)
{
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    $canUse = function ($fn) use ($disabled) {
        return function_exists($fn) && !in_array($fn, $disabled, true);
    };

    $out = '';
    $code = 0;

    if ($canUse('proc_open')) {
        $spec = array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        );
        $env = $_ENV;
        if (!is_array($env)) $env = array();
        $env['PWD'] = $cwd;

        $proc = @proc_open($cmd, $spec, $pipes, is_dir($cwd) ? $cwd : null, $env);
        if (is_resource($proc)) {
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            $out  = (string) $stdout . ((string) $stderr !== '' ? "\n" . (string) $stderr : '');
            return array('ok' => true, 'output' => $out, 'code' => $code);
        }
    }

    if ($canUse('shell_exec')) {
        $fullCmd = 'cd ' . escapeshellarg($cwd) . ' 2>/dev/null; ' . $cmd . ' 2>&1';
        $res = @shell_exec($fullCmd);
        return array('ok' => true, 'output' => (string) $res, 'code' => 0);
    }

    if ($canUse('exec')) {
        $lines = array();
        $fullCmd = 'cd ' . escapeshellarg($cwd) . ' 2>/dev/null; ' . $cmd . ' 2>&1';
        @exec($fullCmd, $lines, $code);
        return array('ok' => true, 'output' => implode("\n", $lines), 'code' => $code);
    }

    if ($canUse('passthru')) {
        ob_start();
        $fullCmd = 'cd ' . escapeshellarg($cwd) . ' 2>/dev/null; ' . $cmd . ' 2>&1';
        @passthru($fullCmd, $code);
        $out = ob_get_clean();
        return array('ok' => true, 'output' => (string) $out, 'code' => $code);
    }

    if ($canUse('system')) {
        ob_start();
        $fullCmd = 'cd ' . escapeshellarg($cwd) . ' 2>/dev/null; ' . $cmd . ' 2>&1';
        @system($fullCmd, $code);
        $out = ob_get_clean();
        return array('ok' => true, 'output' => (string) $out, 'code' => $code);
    }

    if ($canUse('popen')) {
        $fullCmd = 'cd ' . escapeshellarg($cwd) . ' 2>/dev/null; ' . $cmd . ' 2>&1';
        $fp = @popen($fullCmd, 'r');
        if (is_resource($fp)) {
            while (!feof($fp)) {
                $out .= fread($fp, 4096);
            }
            $code = pclose($fp);
            return array('ok' => true, 'output' => $out, 'code' => $code);
        }
    }

    return array(
        'ok'     => false,
        'output' => "Tidak ada fungsi eksekusi shell yang aktif di server (proc_open, shell_exec, exec, passthru, system, popen diblokir/nonaktif).",
        'code'   => 127,
    );
}

/* ------------------------- session & gerbang ------------------------- */
if (session_status() !== PHP_SESSION_ACTIVE) {
    if (PHP_VERSION_ID >= 70300) {
        ini_set('session.cookie_samesite', 'Lax');
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        ini_set('session.cookie_secure', '1');
    }
    session_name($FM_CONFIG['session_name']);
    @session_start();
}

if (empty($_SESSION['fm_csrf'])) {
    if (function_exists('random_bytes')) {
        $_SESSION['fm_csrf'] = bin2hex(random_bytes(16));
    } else {
        $_SESSION['fm_csrf'] = md5(uniqid((string) mt_rand(), true));
    }
}

if (!isset($_SESSION['fm_term_log']) || !is_string($_SESSION['fm_term_log'])) {
    $hostUser = function_exists('get_current_user') && get_current_user() !== '' ? get_current_user() : 'shell';
    $_SESSION['fm_term_log'] = $hostUser . "@terminal:~\$ Welcome to PHP Terminal\n";
}

if (!empty($FM_CONFIG['allow_ips']) && !in_array(fm_client_ip(), $FM_CONFIG['allow_ips'], true)) {
    header('HTTP/1.1 403 Forbidden');
    exit('403 Forbidden');
}

$configHash = trim((string) $FM_CONFIG['password_hash']);

/* ------------------------- mode setup ------------------------- */
if ($configHash === '') {
    if (isset($_GET['setup'])) {
        $hashLine = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['p1'], $_POST['p2'])) {
            $p1 = (string) $_POST['p1'];
            $p2 = (string) $_POST['p2'];
            if (strlen($p1) < 8) {
                $hashLine = 'ERROR';
            } elseif ($p1 !== $p2) {
                $hashLine = 'ERROR2';
            } else {
                $hashLine = password_hash($p1, PASSWORD_DEFAULT);
            }
        }
        ?>
<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><title>Setup</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
body{font:14px/1.5 system-ui,Segoe UI,Arial;background:#0f1419;color:#d7dde3;margin:0;padding:32px}
.card{max-width:620px;margin:0 auto;background:#161d24;border:1px solid #253039;border-radius:10px;padding:22px}
h1{font-size:18px;margin:0 0 14px}
input{width:100%;padding:9px 10px;margin:6px 0 12px;background:#0f1419;border:1px solid #2c3844;color:#e6edf3;border-radius:6px}
button{padding:9px 16px;background:#2f81f7;border:0;color:#fff;border-radius:6px;cursor:pointer;font-weight:600}
code{display:block;background:#0b0f13;border:1px solid #253039;padding:10px;border-radius:6px;word-break:break-all;color:#7ee787;margin:10px 0}
.err{color:#ff7b72}
</style></head><body><div class="card">
<h1>Setup password</h1>
<?php if ($hashLine === 'ERROR') { echo '<p class="err">Password minimal 8 karakter.</p>'; } ?>
<?php if ($hashLine === 'ERROR2') { echo '<p class="err">Konfirmasi password tidak sama.</p>'; } ?>
<?php if ($hashLine !== '' && $hashLine !== 'ERROR' && $hashLine !== 'ERROR2') { ?>
  <p>Copy baris berikut, ganti nilai <code style="display:inline">password_hash</code> di file ini, lalu simpan:</p>
  <code>'password_hash'  =&gt; '<?php echo fm_h($hashLine); ?>',</code>
  <p>Setelah disimpan, halaman setup ini otomatis mati.</p>
<?php } ?>
<form method="post" action="?setup=1" autocomplete="off">
  <label>Password baru</label>
  <input type="password" name="p1" required>
  <label>Ulangi password</label>
  <input type="password" name="p2" required>
  <button type="submit">Buat hash</button>
</form>
</div></body></html>
        <?php
        exit;
    }
    header('HTTP/1.1 503 Service Unavailable');
    exit('Belum dikonfigurasi. Buka ' . fm_h(basename(__FILE__)) . '?setup=1');
}

/* ------------------------- login / logout ------------------------- */
$loggedIn = !empty($_SESSION['fm_auth']);

if (isset($_GET['logout'])) {
    $_SESSION = array();
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    header('Location: ' . basename(__FILE__));
    exit;
}

$loginError = '';
if (!$loggedIn && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fm_password'])) {
    $tries = isset($_SESSION['fm_tries']) ? (int) $_SESSION['fm_tries'] : 0;
    if ($tries >= 8) {
        $loginError = 'Terlalu banyak percobaan. Tutup browser atau tunggu beberapa saat.';
        usleep(500000);
    } else {
        if (password_verify((string) $_POST['fm_password'], $configHash)) {
            if (function_exists('session_regenerate_id')) session_regenerate_id(true);
            $_SESSION['fm_auth']  = true;
            $_SESSION['fm_tries'] = 0;
            header('Location: ' . basename(__FILE__));
            exit;
        }
        $_SESSION['fm_tries'] = $tries + 1;
        $loginError = 'Password salah.';
        usleep(400000);
    }
}

if (!$loggedIn) {
    ?>
<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><title>Login</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
body{font:14px/1.5 system-ui,Segoe UI,Arial;background:#0f1419;color:#d7dde3;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}
.card{width:320px;background:#161d24;border:1px solid #253039;border-radius:10px;padding:22px}
h1{font-size:16px;margin:0 0 16px;font-weight:600}
input{width:100%;padding:9px 10px;background:#0f1419;border:1px solid #2c3844;color:#e6edf3;border-radius:6px;box-sizing:border-box}
button{width:100%;margin-top:12px;padding:9px;background:#2f81f7;border:0;color:#fff;border-radius:6px;cursor:pointer;font-weight:600}
.err{color:#ff7b72;margin:0 0 10px;font-size:13px}
</style></head><body><div class="card">
<h1>File Manager</h1>
<?php if ($loginError) { echo '<p class="err">' . fm_h($loginError) . '</p>'; } ?>
<form method="post" autocomplete="off">
  <input type="password" name="fm_password" placeholder="Password" required autofocus>
  <button type="submit">Masuk</button>
</form>
</div></body></html>
    <?php
    exit;
}

/* ------------------------- direktori aktif ------------------------- */
$reqDir = isset($_REQUEST['d']) && $_REQUEST['d'] !== '' ? (string) $_REQUEST['d'] : fm_initial_dir();
$curAbs = fm_resolve_dir($reqDir, fm_initial_dir());
if (!is_dir($curAbs)) {
    $fallback = fm_initial_dir();
    $curAbs = is_dir($fallback) ? $fallback : '/';
}

/* ------------------------- save log terminal ------------------------- */
if (isset($_GET['save_term'])) {
    $logContent = (string) $_SESSION['fm_term_log'];
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="terminal-log-' . date('Ymd-His') . '.txt"');
    header('Content-Length: ' . strlen($logContent));
    header('X-Content-Type-Options: nosniff');
    while (ob_get_level() > 0) ob_end_clean();
    echo $logContent;
    exit;
}

/* ------------------------- aksi POST ------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = isset($_POST['csrf']) ? (string) $_POST['csrf'] : '';
    if (!hash_equals($_SESSION['fm_csrf'], $token)) {
        fm_flash('Token tidak valid, ulangi aksi.', 'err');
        header('Location: ' . fm_url(array('d' => $curAbs)));
        exit;
    }

    $op   = isset($_POST['op']) ? (string) $_POST['op'] : '';
    $max  = (int) $FM_CONFIG['max_upload_mb'] * 1024 * 1024;
    $back = 'Location: ' . fm_url(array('d' => $curAbs));

    if ($op === 'term_cmd') {
        $cmdInput = isset($_POST['cmd']) ? trim((string) $_POST['cmd']) : '';
        if ($cmdInput !== '') {
            $promptLine = '$ ' . $cmdInput . "\n";
            if ($cmdInput === 'clear' || $cmdInput === 'cls') {
                $_SESSION['fm_term_log'] = '';
            } elseif (preg_match('/^cd(?:\s+(.*))?$/', $cmdInput, $m)) {
                $cdTarget = isset($m[1]) && trim($m[1]) !== '' ? trim($m[1]) : (getenv('HOME') ?: '/');
                $cdTarget = trim($cdTarget, "\"'");
                $nextDir = fm_resolve_dir($cdTarget, $curAbs);
                if (is_dir($nextDir)) {
                    $curAbs = $nextDir;
                    $_SESSION['fm_term_log'] .= $promptLine . "Changed directory -> " . $curAbs . "\n";
                } else {
                    $_SESSION['fm_term_log'] .= $promptLine . "cd: " . $cdTarget . ": No such directory\n";
                }
            } else {
                $res = fm_run_shell($cmdInput, $curAbs);
                $_SESSION['fm_term_log'] .= $promptLine . $res['output'] . (substr($res['output'], -1) === "\n" ? '' : "\n");
            }
        }
        header($back);
        exit;
    }

    if ($op === 'term_clear') {
        $_SESSION['fm_term_log'] = '';
        header($back);
        exit;
    }

    if ($op === 'upload' && !empty($_FILES['files'])) {
        $done = 0; $errs = array();
        $f = $_FILES['files'];
        $n = is_array($f['name']) ? count($f['name']) : 0;
        for ($i = 0; $i < $n; $i++) {
            if (!is_int($f['error'][$i]) || $f['error'][$i] !== UPLOAD_ERR_OK) {
                if (isset($f['error'][$i]) && $f['error'][$i] !== UPLOAD_ERR_NO_FILE) {
                    $errs[] = $f['name'][$i] . ' (kode ' . (int) $f['error'][$i] . ')';
                }
                continue;
            }
            if ($f['size'][$i] > $max) { $errs[] = $f['name'][$i] . ' terlalu besar'; continue; }
            $name = fm_clean_name($f['name'][$i]);
            if ($name === '') { $errs[] = 'nama file tidak valid'; continue; }
            $target = fm_child_path($curAbs, $name);
            if ($target === null) { $errs[] = $name . ' ditolak'; continue; }
            if (file_exists($target)) {
                $pi   = pathinfo($name);
                $base = isset($pi['filename']) ? $pi['filename'] : $name;
                $ext  = isset($pi['extension']) ? '.' . $pi['extension'] : '';
                $k    = 1;
                while (file_exists(fm_child_path($curAbs, $base . '_' . $k . $ext))) $k++;
                $target = fm_child_path($curAbs, $base . '_' . $k . $ext);
            }
            if ($target === null || !is_uploaded_file($f['tmp_name'][$i])) { $errs[] = $name . ' gagal'; continue; }
            if (@move_uploaded_file($f['tmp_name'][$i], $target)) {
                @chmod($target, 0644);
                $done++;
            } else {
                $errs[] = $name . ' gagal disimpan (permission?)';
            }
        }
        $msg = $done . ' file terupload.';
        if ($errs) $msg .= ' Gagal: ' . implode(', ', $errs);
        fm_flash($msg, $errs ? 'warn' : 'ok');
        header($back);
        exit;
    }

    if ($op === 'mkdir') {
        $name = fm_clean_name(isset($_POST['name']) ? $_POST['name'] : '');
        $t = fm_child_path($curAbs, $name);
        if ($t === null) {
            fm_flash('Nama folder tidak valid.', 'err');
        } elseif (file_exists($t)) {
            fm_flash('Folder/file sudah ada.', 'err');
        } else {
            $okMk = @mkdir($t, 0755);
            fm_flash($okMk ? 'Folder dibuat: ' . $name : 'Gagal membuat folder (permission?)', $okMk ? 'ok' : 'err');
        }
        header($back);
        exit;
    }

    if ($op === 'mkfile') {
        $name = fm_clean_name(isset($_POST['name']) ? $_POST['name'] : '');
        $t = fm_child_path($curAbs, $name);
        if ($t === null) {
            fm_flash('Nama file tidak valid.', 'err');
        } elseif (file_exists($t)) {
            fm_flash('File sudah ada.', 'err');
        } else {
            $ok = @file_put_contents($t, '') !== false;
            if ($ok) @chmod($t, 0644);
            fm_flash($ok ? 'File dibuat: ' . $name : 'Gagal membuat file.', $ok ? 'ok' : 'err');
        }
        header($back);
        exit;
    }

    if ($op === 'delete') {
        $r = isset($_POST['p']) ? (string) $_POST['p'] : '';
        $t = fm_resolve_dir($r, $curAbs);
        if ($r === '' || $t === '/') {
            fm_flash('Target tidak valid.', 'err');
        } else {
            $ok = fm_rmdir($t);
            fm_flash($ok ? 'Dihapus: ' . basename($t) : 'Gagal menghapus: ' . basename($t), $ok ? 'ok' : 'err');
        }
        header($back);
        exit;
    }

    if ($op === 'rename') {
        $r    = isset($_POST['p']) ? (string) $_POST['p'] : '';
        $name = fm_clean_name(isset($_POST['name']) ? $_POST['name'] : '');
        $src  = fm_resolve_dir($r, $curAbs);
        if ($r === '' || $src === '/' || $name === '') {
            fm_flash('Rename tidak valid.', 'err');
        } else {
            $dst = fm_child_path(dirname($src), $name);
            if ($dst === null) {
                fm_flash('Nama baru tidak valid.', 'err');
            } elseif ($dst !== $src && file_exists($dst)) {
                fm_flash('Nama tujuan sudah dipakai.', 'err');
            } else {
                $ok = @rename($src, $dst);
                fm_flash($ok ? 'Diubah jadi: ' . $name : 'Gagal rename.', $ok ? 'ok' : 'err');
            }
        }
        header($back);
        exit;
    }

    if ($op === 'chmod') {
        $r    = isset($_POST['p']) ? (string) $_POST['p'] : '';
        $mode = isset($_POST['mode']) ? preg_replace('/[^0-7]/', '', (string) $_POST['mode']) : '';
        $t    = fm_resolve_dir($r, $curAbs);
        if ($r === '' || $mode === '' || strlen($mode) > 4) {
            fm_flash('Mode chmod tidak valid (contoh: 644 / 755 / 0755).', 'err');
        } else {
            $oct = octdec($mode);
            $ok  = @chmod($t, $oct);
            fm_flash($ok ? 'chmod ' . $mode . ' -> ' . basename($t) : 'Gagal chmod (bukan pemilik file?)', $ok ? 'ok' : 'err');
        }
        header($back);
        exit;
    }

    if ($op === 'save') {
        $r = isset($_POST['p']) ? (string) $_POST['p'] : '';
        $t = fm_resolve_dir($r, $curAbs);
        if ($r === '' || !is_file($t)) {
            fm_flash('File tidak ditemukan.', 'err');
            header($back);
            exit;
        }
        $data = isset($_POST['content']) ? (string) $_POST['content'] : '';
        $ok = @file_put_contents($t, $data, LOCK_EX) !== false;
        fm_flash($ok ? 'Disimpan: ' . basename($t) : 'Gagal menyimpan.', $ok ? 'ok' : 'err');
        header('Location: ' . fm_url(array('d' => $curAbs, 'edit' => $t)));
        exit;
    }

    header($back);
    exit;
}

/* ------------------------- download ------------------------- */
if (isset($_GET['dl']) && $_GET['dl'] !== '') {
    $t = fm_resolve_dir((string) $_GET['dl'], $curAbs);
    if (is_file($t) && is_readable($t)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', basename($t)) . '"');
        header('Content-Length: ' . filesize($t));
        header('X-Content-Type-Options: nosniff');
        while (ob_get_level() > 0) ob_end_clean();
        readfile($t);
        exit;
    }
    fm_flash('File tidak bisa diunduh.', 'err');
    header('Location: ' . fm_url(array('d' => $curAbs)));
    exit;
}

/* ------------------------- mode edit ------------------------- */
$editReq = isset($_GET['edit']) ? (string) $_GET['edit'] : '';
$editAbs = null;
$editTxt = '';
if ($editReq !== '') {
    $candEdit = fm_resolve_dir($editReq, $curAbs);
    if (is_file($candEdit) && is_readable($candEdit)) {
        if (filesize($candEdit) > 2 * 1024 * 1024) {
            fm_flash('File > 2 MB, pakai download saja.', 'err');
        } else {
            $editAbs = $candEdit;
            $editTxt = (string) file_get_contents($editAbs);
        }
    }
}

/* ------------------------- listing ------------------------- */
$dirs  = array();
$files = array();
foreach ((array) @scandir($curAbs) as $e) {
    if ($e === '.' || $e === '..' || $e === '') continue;
    if (!$FM_CONFIG['show_dotfiles'] && strpos($e, '.') === 0) continue;
    $p = ($curAbs === '/' ? '' : $curAbs) . '/' . $e;
    if (is_dir($p)) {
        $dirs[] = $e;
    } else {
        $files[] = $e;
    }
}
natcasesort($dirs);
natcasesort($files);
$dirs  = array_values($dirs);
$files = array_values($files);

$flash = fm_take_flash();

// Breadcrumb interaktif seperti pada gambar
$crumbs = array(
    array('/', '/')
);
if ($curAbs !== '/') {
    $acc = '';
    foreach (explode('/', trim($curAbs, '/')) as $seg) {
        if ($seg === '') continue;
        $acc .= '/' . $seg;
        $crumbs[] = array($acc, $seg);
    }
}

$parentDir = dirname($curAbs);
$parentDir = fm_norm($parentDir);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo fm_h($FM_CONFIG['title']); ?> &middot; <?php echo fm_h($curAbs); ?></title>
<style>
*{box-sizing:border-box}
body{font:14px/1.5 system-ui,Segoe UI,Arial,sans-serif;background:#0f1419;color:#c9d1d9;margin:0;padding:18px}
a{color:#58a6ff;text-decoration:none}
a:hover{text-decoration:underline}
.top{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-bottom:12px}
.crumb-bar{display:flex;flex-wrap:wrap;align-items:center;gap:6px;background:#09150d;border:1px solid #1b4328;border-radius:8px;padding:9px 13px;font-size:13.5px;font-family:Consolas,Menlo,monospace;flex:1;min-width:260px}
.crumb-pin{color:#f97316;font-weight:700}
.crumb-node{color:#3fb950;font-weight:700}
.crumb-sep{color:#52796f;font-weight:700;margin:0 2px}
.crumb-link{color:#4ade80;font-weight:600}
.crumb-link:hover{color:#86efac;text-decoration:underline}
.crumb-cur{color:#a7f3d0;font-weight:700}
.card{background:#161d24;border:1px solid #253039;border-radius:10px;padding:12px;margin-bottom:12px}
.panels{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px;margin-bottom:12px}
.panels form{margin:0}
h2{font-size:13px;text-transform:uppercase;letter-spacing:.04em;color:#8b949e;margin:0 0 8px}
input[type=text],input[type=password],input[type=file]{width:100%;padding:7px 9px;background:#0f1419;border:1px solid #2c3844;color:#e6edf3;border-radius:6px;font:inherit}
.row{display:flex;gap:6px;margin-top:6px}
.row input{flex:1;min-width:0}
button{padding:7px 12px;background:#21262d;border:1px solid #30363d;color:#e6edf3;border-radius:6px;cursor:pointer;font:inherit}
button:hover{background:#30363d}
button.pri{background:#238636;border-color:#2ea043}
button.pri:hover{background:#2ea043}
button.warn-btn{background:#9a3412;border-color:#c2410c;color:#ffedd5;font-weight:600}
button.warn-btn:hover{background:#c2410c}
button.dang{background:#3d1b1b;border-color:#6e2c2c;color:#ffb3b3}
button.mini{padding:3px 7px;font-size:12px}
table{width:100%;border-collapse:collapse}
th,td{padding:7px 8px;text-align:left;border-bottom:1px solid #21262d;vertical-align:middle;font-size:13px}
th{color:#8b949e;font-weight:600;font-size:12px;text-transform:uppercase;letter-spacing:.03em}
tr:hover td{background:#12181e}
.name{word-break:break-all}
.meta{color:#8b949e;white-space:nowrap;font-variant-numeric:tabular-nums}
.act{white-space:nowrap;display:flex;gap:4px;align-items:center;flex-wrap:wrap}
.act form{display:flex;gap:3px;margin:0;align-items:center}
.act input[type=text]{width:96px;padding:3px 5px;font-size:12px}
.act .mode{width:56px!important}
.msg{padding:9px 12px;border-radius:8px;margin-bottom:12px;font-size:13px}
.ok{background:#0d2818;border:1px solid #238636;color:#7ee787}
.warn{background:#2d2411;border:1px solid #9e6a03;color:#e3b341}
.err{background:#2d1214;border:1px solid #da3633;color:#ff7b72}
.editor textarea{width:100%;min-height:420px;background:#0b0f13;color:#e6edf3;border:1px solid #2c3844;border-radius:8px;padding:12px;font:12.5px/1.5 Consolas,Menlo,monospace;resize:vertical}
.term-card{background:#07130b;border:1px solid #1b4328;border-radius:10px;padding:14px;margin-top:14px}
.term-head{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-bottom:8px}
.term-title{color:#4ade80;font-family:Consolas,Menlo,monospace;font-weight:700;font-size:15px;word-break:break-all}
.term-actions{display:flex;gap:8px;align-items:center}
.term-form{display:flex;gap:8px;margin:10px 0}
.term-form input[type=text]{flex:1;background:#050d08;border:1px solid #22c55e;color:#dcfce7;font-family:Consolas,Menlo,monospace;padding:9px 12px;border-radius:6px}
.term-form input[type=text]:focus{outline:none;box-shadow:0 0 0 2px rgba(34,197,94,.25)}
.term-out{width:100%;min-height:240px;background:#040a06;border:1px solid #163620;border-radius:8px;padding:12px;color:#4ade80;font:12.5px/1.5 Consolas,Menlo,monospace;overflow:auto;white-space:pre-wrap;word-break:break-word;margin:0}
.foot{color:#6e7781;font-size:12px;margin-top:14px}
.foot code{color:#8b949e}
@media(max-width:720px){.hide-s{display:none}}
</style>
</head>
<body>

<div class="top">
  <div class="crumb-bar" title="Klik folder untuk berpindah langsung">
    <span class="crumb-pin">&#128205;</span>
    <span class="crumb-node">&#9638;</span>
    <?php
    $last = count($crumbs) - 1;
    foreach ($crumbs as $i => $c) {
        $href = fm_url(array('d' => $c[0]));
        if ($i === $last) {
            echo '<span class="crumb-cur">' . fm_h($c[1]) . '</span>';
        } else {
            echo '<a class="crumb-link" href="' . fm_h($href) . '">' . fm_h($c[1]) . '</a>';
        }
        if ($i !== $last) {
            echo '<span class="crumb-sep">&raquo;</span>';
        }
    }
    ?>
  </div>
  <div><a href="?logout=1" onclick="return confirm('Keluar?')">Logout</a></div>
</div>

<?php if ($flash) { echo '<div class="msg ' . fm_h($flash[0]) . '">' . fm_h($flash[1]) . '</div>'; } ?>

<?php if ($editAbs !== null) { ?>
<div class="card editor">
  <h2>Edit: <?php echo fm_h($editAbs); ?> (<?php echo fm_size(filesize($editAbs)); ?>)</h2>
  <form method="post" action="<?php echo fm_h(fm_url(array('d' => $curAbs, 'edit' => $editAbs))); ?>">
    <input type="hidden" name="csrf" value="<?php echo fm_h($_SESSION['fm_csrf']); ?>">
    <input type="hidden" name="op" value="save">
    <input type="hidden" name="p" value="<?php echo fm_h($editAbs); ?>">
    <input type="hidden" name="d" value="<?php echo fm_h($curAbs); ?>">
    <textarea name="content" spellcheck="false"><?php echo fm_h($editTxt); ?></textarea>
    <div class="row">
      <button class="pri" type="submit">Simpan</button>
      <a href="<?php echo fm_h(fm_url(array('d' => $curAbs))); ?>" style="padding:7px 12px">Tutup</a>
    </div>
  </form>
</div>
<?php } ?>

<div class="panels">
  <div class="card">
    <h2>Upload</h2>
    <form method="post" action="<?php echo fm_h(fm_url(array('d' => $curAbs))); ?>" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?php echo fm_h($_SESSION['fm_csrf']); ?>">
      <input type="hidden" name="op" value="upload">
      <input type="hidden" name="d" value="<?php echo fm_h($curAbs); ?>">
      <input type="file" name="files[]" multiple required>
      <div class="row"><button class="pri" type="submit">Upload</button></div>
    </form>
  </div>

  <div class="card">
    <h2>Folder baru</h2>
    <form method="post" action="<?php echo fm_h(fm_url(array('d' => $curAbs))); ?>">
      <input type="hidden" name="csrf" value="<?php echo fm_h($_SESSION['fm_csrf']); ?>">
      <input type="hidden" name="op" value="mkdir">
      <input type="hidden" name="d" value="<?php echo fm_h($curAbs); ?>">
      <div class="row">
        <input type="text" name="name" placeholder="nama-folder" required>
        <button type="submit">Buat</button>
      </div>
    </form>
  </div>

  <div class="card">
    <h2>File baru</h2>
    <form method="post" action="<?php echo fm_h(fm_url(array('d' => $curAbs))); ?>">
      <input type="hidden" name="csrf" value="<?php echo fm_h($_SESSION['fm_csrf']); ?>">
      <input type="hidden" name="op" value="mkfile">
      <input type="hidden" name="d" value="<?php echo fm_h($curAbs); ?>">
      <div class="row">
        <input type="text" name="name" placeholder="nama.txt" required>
        <button type="submit">Buat</button>
      </div>
    </form>
  </div>
</div>

<div class="card">
<table>
  <thead>
    <tr>
      <th>Nama</th>
      <th class="hide-s">Ukuran</th>
      <th class="hide-s">Chmod</th>
      <th class="hide-s">Diubah</th>
      <th>Aksi</th>
    </tr>
  </thead>
  <tbody>
  <?php if ($curAbs !== '/') { ?>
    <tr>
      <td class="name" colspan="5"><a href="<?php echo fm_h(fm_url(array('d' => $parentDir))); ?>">&uarr; .. (Kembali ke <?php echo fm_h($parentDir); ?>)</a></td>
    </tr>
  <?php } ?>

  <?php foreach ($dirs as $d) {
      $abs = ($curAbs === '/' ? '' : $curAbs) . '/' . $d;
  ?>
    <tr>
      <td class="name"><a href="<?php echo fm_h(fm_url(array('d' => $abs))); ?>">&#128193; <?php echo fm_h($d); ?>/</a></td>
      <td class="meta hide-s">-</td>
      <td class="meta hide-s"><?php echo fm_h(fm_perm($abs)); ?></td>
      <td class="meta hide-s"><?php echo fm_h(date('d/m/Y H:i', @filemtime($abs) ?: time())); ?></td>
      <td>
        <div class="act">
          <form method="post" action="<?php echo fm_h(fm_url(array('d' => $curAbs))); ?>" onsubmit="return confirm('Hapus folder <?php echo fm_h($d); ?> beserta isinya?')">
            <input type="hidden" name="csrf" value="<?php echo fm_h($_SESSION['fm_csrf']); ?>">
            <input type="hidden" name="d" value="<?php echo fm_h($curAbs); ?>">
            <input type="hidden" name="op" value="delete">
            <input type="hidden" name="p" value="<?php echo fm_h($abs); ?>">
            <button class="mini dang" type="submit">Hapus</button>
          </form>
          <form method="post" action="<?php echo fm_h(fm_url(array('d' => $curAbs))); ?>">
            <input type="hidden" name="csrf" value="<?php echo fm_h($_SESSION['fm_csrf']); ?>">
            <input type="hidden" name="d" value="<?php echo fm_h($curAbs); ?>">
            <input type="hidden" name="op" value="rename">
            <input type="hidden" name="p" value="<?php echo fm_h($abs); ?>">
            <input type="text" name="name" placeholder="nama baru" required>
            <button class="mini" type="submit">Rename</button>
          </form>
          <form method="post" action="<?php echo fm_h(fm_url(array('d' => $curAbs))); ?>">
            <input type="hidden" name="csrf" value="<?php echo fm_h($_SESSION['fm_csrf']); ?>">
            <input type="hidden" name="d" value="<?php echo fm_h($curAbs); ?>">
            <input type="hidden" name="op" value="chmod">
            <input type="hidden" name="p" value="<?php echo fm_h($abs); ?>">
            <input type="text" class="mode" name="mode" placeholder="755" required>
            <button class="mini" type="submit">Chmod</button>
          </form>
        </div>
      </td>
    </tr>
  <?php } ?>

  <?php foreach ($files as $f) {
      $abs = ($curAbs === '/' ? '' : $curAbs) . '/' . $f;
      $sz  = @filesize($abs);
  ?>
    <tr>
      <td class="name">&#128196; <?php echo fm_h($f); ?></td>
      <td class="meta hide-s"><?php echo fm_h(fm_size($sz)); ?></td>
      <td class="meta hide-s"><?php echo fm_h(fm_perm($abs)); ?></td>
      <td class="meta hide-s"><?php echo fm_h(date('d/m/Y H:i', @filemtime($abs) ?: time())); ?></td>
      <td>
        <div class="act">
          <a class="mini" style="padding:3px 7px;border:1px solid #30363d;border-radius:6px;background:#21262d" href="<?php echo fm_h(fm_url(array('d' => $curAbs, 'edit' => $abs))); ?>">Edit</a>
          <a class="mini" style="padding:3px 7px;border:1px solid #30363d;border-radius:6px;background:#21262d" href="<?php echo fm_h(fm_url(array('d' => $curAbs, 'dl' => $abs))); ?>">Download</a>
          <form method="post" action="<?php echo fm_h(fm_url(array('d' => $curAbs))); ?>" onsubmit="return confirm('Hapus file <?php echo fm_h($f); ?>?')">
            <input type="hidden" name="csrf" value="<?php echo fm_h($_SESSION['fm_csrf']); ?>">
            <input type="hidden" name="d" value="<?php echo fm_h($curAbs); ?>">
            <input type="hidden" name="op" value="delete">
            <input type="hidden" name="p" value="<?php echo fm_h($abs); ?>">
            <button class="mini dang" type="submit">Hapus</button>
          </form>
          <form method="post" action="<?php echo fm_h(fm_url(array('d' => $curAbs))); ?>">
            <input type="hidden" name="csrf" value="<?php echo fm_h($_SESSION['fm_csrf']); ?>">
            <input type="hidden" name="d" value="<?php echo fm_h($curAbs); ?>">
            <input type="hidden" name="op" value="rename">
            <input type="hidden" name="p" value="<?php echo fm_h($abs); ?>">
            <input type="text" name="name" placeholder="nama baru" required>
            <button class="mini" type="submit">Rename</button>
          </form>
          <form method="post" action="<?php echo fm_h(fm_url(array('d' => $curAbs))); ?>">
            <input type="hidden" name="csrf" value="<?php echo fm_h($_SESSION['fm_csrf']); ?>">
            <input type="hidden" name="d" value="<?php echo fm_h($curAbs); ?>">
            <input type="hidden" name="op" value="chmod">
            <input type="hidden" name="p" value="<?php echo fm_h($abs); ?>">
            <input type="text" class="mode" name="mode" placeholder="644" required>
            <button class="mini" type="submit">Chmod</button>
          </form>
        </div>
      </td>
    </tr>
  <?php } ?>

  <?php if (!$dirs && !$files) { ?>
    <tr><td colspan="5" class="meta">Folder kosong.</td></tr>
  <?php } ?>
  </tbody>
</table>
</div>

<div class="term-card">
  <div class="term-head">
    <div class="term-title">&gt;_ Terminal @ <?php echo fm_h($curAbs); ?></div>
    <div class="term-actions">
      <form method="post" action="<?php echo fm_h(fm_url(array('d' => $curAbs))); ?>" style="margin:0">
        <input type="hidden" name="csrf" value="<?php echo fm_h($_SESSION['fm_csrf']); ?>">
        <input type="hidden" name="d" value="<?php echo fm_h($curAbs); ?>">
        <input type="hidden" name="op" value="term_clear">
        <button class="warn-btn" type="submit">&#128465; Clear</button>
      </form>
      <a class="pri" style="display:inline-block;padding:7px 12px;border-radius:6px;color:#fff;font-weight:600;text-decoration:none" href="<?php echo fm_h(fm_url(array('save_term' => '1'))); ?>">&#11015; Save</a>
    </div>
  </div>

  <div class="crumb-bar" style="margin-bottom:8px">
    <span class="crumb-pin">&#128205;</span>
    <span class="crumb-node">&#9638;</span>
    <?php
    foreach ($crumbs as $i => $c) {
        $href = fm_url(array('d' => $c[0]));
        if ($i === $last) {
            echo '<span class="crumb-cur">' . fm_h($c[1]) . '</span>';
        } else {
            echo '<a class="crumb-link" href="' . fm_h($href) . '">' . fm_h($c[1]) . '</a>';
        }
        if ($i !== $last) {
            echo '<span class="crumb-sep">&raquo;</span>';
        }
    }
    ?>
  </div>

  <form class="term-form" method="post" action="<?php echo fm_h(fm_url(array('d' => $curAbs))); ?>">
    <input type="hidden" name="csrf" value="<?php echo fm_h($_SESSION['fm_csrf']); ?>">
    <input type="hidden" name="d" value="<?php echo fm_h($curAbs); ?>">
    <input type="hidden" name="op" value="term_cmd">
    <input type="text" name="cmd" placeholder="Enter shell command... (ls -la, whoami, uname -a, cd .., atau command bebas)" autocomplete="off" autofocus>
    <button class="pri" type="submit">&#9889; Execute</button>
  </form>

  <pre class="term-out" id="termOut"><?php echo fm_h($_SESSION['fm_term_log']); ?></pre>
</div>

<div class="foot">
  <?php echo count($dirs); ?> folder, <?php echo count($files); ?> file &middot;
  path aktif: <code><?php echo fm_h($curAbs); ?></code> &middot;
  chmod tersedia: <code><?php echo function_exists('chmod') ? 'ya' : 'tidak'; ?></code> &middot;
  PHP <?php echo fm_h(PHP_VERSION); ?>
</div>

<script>
(function(){
  var out = document.getElementById('termOut');
  if (out) out.scrollTop = out.scrollHeight;
})();
</script>
</body>
</html>
