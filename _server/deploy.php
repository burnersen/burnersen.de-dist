<?php
/**
 * Pull-Deploy für tech.burnersen.de
 *
 * Läuft als Cronjob auf dem Netcup-Webspace. Holt den fertigen Build aus dem Branch "dist"
 * des öffentlichen Repos, prüft ihn streng und spielt ihn in den Webordner.
 * GitHub hat dadurch keinerlei Zugang zum Server.
 *
 * Ist GitHub nicht erreichbar oder der Build fehlerhaft, passiert NICHTS: Die Seite bleibt auf dem letzten Stand.
 *
 * Aufruf:
 *   php deploy.php              normaler Lauf (Cron)
 *   php deploy.php --force      auch ohne Änderung neu ausspielen
 *   php deploy.php --check      nur prüfen und anzeigen, nichts verändern
 *   php deploy.php --status     aktuellen Stand und vorhandene Releases anzeigen
 *   php deploy.php --rollback <id>   auf ein älteres Release zurück
 *   php deploy.php --first-run  erster Lauf, wenn im Webordner noch etwas anderes liegt (vorher sichern!)
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL);
ini_set('display_errors', '1');
date_default_timezone_set('Europe/Berlin');

const ALLOWED_EXT = ['html', 'css', 'js', 'json', 'xml', 'txt', 'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'woff2', 'webmanifest'];
const REQUIRED = ['index.html', 'en/index.html', 'impressum/index.html', 'datenschutz/index.html', '404.html', 'assets/style.css', 'build.json'];
const PRESERVE = ['.well-known'];   // im Webordner nie löschen (Let's Encrypt)
const MAX_DOWNLOAD = 300 * 1024 * 1024;

$BASE = __DIR__;
$cfgFile = $BASE . '/config.php';
if (!is_file($cfgFile)) fail("config.php fehlt. Vorlage: config.example.php kopieren und ausfüllen.");
$CFG = require $cfgFile;
foreach (['repo', 'branch', 'docroot', 'min_projects', 'keep_releases'] as $k) if (!isset($CFG[$k])) fail("config.php: '$k' fehlt");
$DOCROOT = rtrim($CFG['docroot'], '/');
$REL = $BASE . '/releases';
$STATE = $BASE . '/state';
$LOG = $BASE . '/logs/deploy.log';
foreach ([$REL, $STATE, dirname($LOG)] as $d) if (!is_dir($d) && !mkdir($d, 0750, true)) fail("Kann $d nicht anlegen");

$args = array_slice($argv, 1);
$opt = fn($n) => in_array($n, $args, true);

// nur ein Lauf gleichzeitig
$lock = fopen($STATE . '/deploy.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { out('Läuft schon, Abbruch.'); exit(0); }

$current = @trim((string)@file_get_contents($STATE . '/current'));
if (is_file($BASE . '/DISABLED') && !$opt('--status')) { out('Automatik ist aus (' . $BASE . '/DISABLED). Löschen, um wieder einzuschalten.'); exit(0); }

if ($opt('--status')) {
    out("Aktuell: " . ($current ?: 'noch nichts'));
    foreach (listReleases($REL) as $r) out("  Release: $r" . ($r === $current ? '  <- aktiv' : ''));
    exit(0);
}

if ($opt('--rollback')) {
    $id = $args[array_search('--rollback', $args, true) + 1] ?? '';
    if (!preg_match('/^[a-f0-9]{8,40}$/', $id) || !is_dir("$REL/$id")) fail("Release '$id' gibt es nicht. Siehe --status");
    syncToDocroot("$REL/$id", $DOCROOT);
    file_put_contents($STATE . '/current', $id);
    logMsg("Rollback auf $id");
    exit(0);
}

// 1. Steht ein neuer Build bereit?
$meta = httpGet("https://raw.githubusercontent.com/{$CFG['repo']}/{$CFG['branch']}/build.json?t=" . time(), 2 * 1024 * 1024);
if ($meta === null) { logMsg("GitHub nicht erreichbar, Seite bleibt auf Stand " . ($current ?: '-')); exit(0); }
$m = json_decode($meta, true);
if (!is_array($m) || !preg_match('/^[a-f0-9]{8,40}$/', $m['id'] ?? '')) { logMsg("build.json unlesbar, nichts geändert"); exit(1); }
$id = $m['id'];
if ($id === $current && !$opt('--force') && !$opt('--check') && is_file("$DOCROOT/index.html")) exit(0);  // nichts zu tun, kein Log-Spam

// Schutz beim ersten Mal: Liegt im Webordner noch WordPress o. Ä., nur mit --first-run weitermachen
if (!$current && !$opt('--first-run') && !$opt('--check')) {
    foreach (['wp-config.php', 'wp-login.php', 'index.php'] as $f) {
        if (file_exists("$DOCROOT/$f")) fail("Im Webordner liegt noch $f. Erst sichern und mit --first-run starten (siehe SERVER.md).");
    }
}

// 2. Herunterladen und entpacken
$tmp = "$REL/.tmp-$id-" . getmypid();
rrmdir($tmp);
mkdir($tmp, 0750, true);
$zipData = httpGet("https://codeload.github.com/{$CFG['repo']}/zip/refs/heads/{$CFG['branch']}", MAX_DOWNLOAD);
if ($zipData === null) { rrmdir($tmp); logMsg("Download fehlgeschlagen, Seite bleibt auf Stand " . ($current ?: '-')); exit(0); }
$zipFile = "$tmp.zip";
file_put_contents($zipFile, $zipData);
unset($zipData);
$src = extractZip($zipFile, $tmp);
@unlink($zipFile);

// 3. Streng prüfen: nur bekannte Dateien, nur erlaubte Typen, Prüfsummen müssen passen
try {
    $bj = json_decode((string)@file_get_contents("$src/build.json"), true);
    if (!is_array($bj) || !isset($bj['id'], $bj['files']) || !is_array($bj['files'])) throw new Exception('build.json im Paket fehlt oder ist kaputt');
    $id = $bj['id'];
    if (!preg_match('/^[a-f0-9]{8,40}$/', $id)) throw new Exception('Build-ID ungültig');
    if (($bj['projects'] ?? 0) < $CFG['min_projects']) throw new Exception("Zu wenige Projekte ({$bj['projects']}), sieht nach Fehler aus");
    $found = listFiles($src);
    foreach ($found as $f) {
        if ($f === 'build.json' || str_starts_with($f, '_server/')) continue;
        if (!array_key_exists($f, $bj['files'])) throw new Exception("Unbekannte Datei im Paket: $f");
    }
    foreach ($bj['files'] as $f => $hash) {
        checkPath($f);
        $p = "$src/$f";
        if (!is_file($p) || is_link($p)) throw new Exception("Datei fehlt: $f");
        if (hash_file('sha256', $p) !== $hash) throw new Exception("Prüfsumme falsch: $f");
    }
    foreach (REQUIRED as $f) if (!is_file("$src/$f")) throw new Exception("Pflichtdatei fehlt: $f");
    rrmdir("$src/_server");   // Serverskripte gehören nicht in den Webordner

    // 4. Impressum vom Server einsetzen (persönliche Daten liegen nur hier, nicht bei GitHub)
    $legal = (string)@file_get_contents($BASE . '/legal/impressum.html');
    if (strlen(trim($legal)) < 50) throw new Exception('legal/impressum.html fehlt oder ist leer, ohne Impressum geht nichts online');
    $imp = file_get_contents("$src/impressum/index.html");
    if (substr_count($imp, '<!--LEGAL:impressum-->') !== 1) throw new Exception('Impressum-Markierung nicht gefunden');
    file_put_contents("$src/impressum/index.html", str_replace('<!--LEGAL:impressum-->', $legal, $imp));

    // 5. Serverdateien dazu: .htaccess und Kontaktformular (kommen nie von GitHub)
    copyChecked($BASE . '/htaccess', "$src/.htaccess");
    // kontakt.php darf wegen open_basedir nur Webordner und Webspace-tmp lesen: Werte direkt einsetzen, Zähler in tmp
    $kf = (string)file_get_contents($BASE . '/kontakt.php');
    foreach (["'__CFG__'", "'__STATE__'"] as $ph) if (substr_count($kf, $ph) !== 1) throw new Exception("kontakt.php: Platzhalter $ph fehlt");
    foreach (['mail_to', 'mail_from', 'secret'] as $k) if (empty($CFG[$k])) throw new Exception("config.php: '$k' fehlt");
    $stateDir = rtrim(dirname($BASE), '/') . '/tmp/burnersen-kontakt';
    if (!is_dir($stateDir) && !mkdir($stateDir, 0750, true)) throw new Exception("Kann $stateDir nicht anlegen");
    $kf = str_replace("'__CFG__'", var_export(['mail_to' => $CFG['mail_to'], 'mail_from' => $CFG['mail_from'], 'secret' => $CFG['secret']], true), $kf);
    $kf = str_replace("'__STATE__'", "__DIR__ . '/" . addslashes(relPath($DOCROOT, $stateDir)) . "'", $kf);
    file_put_contents("$src/kontakt.php", $kf);
} catch (Exception $e) {
    rrmdir($tmp);
    logMsg("Build abgelehnt: " . $e->getMessage() . " (Seite bleibt auf Stand " . ($current ?: '-') . ")");
    exit(1);
}

if ($opt('--check')) {
    out("Prüfung ok: Build $id mit " . count($bj['files']) . " Dateien, {$bj['projects']} Projekten. Nichts verändert.");
    rrmdir($tmp);
    exit(0);
}

// 6. Als Release ablegen und in den Webordner spielen
$dest = "$REL/$id";
rrmdir($dest);
rename($src, $dest);
rrmdir($tmp);
syncToDocroot($dest, $DOCROOT);
file_put_contents($STATE . '/current', $id);
logMsg("Online: Build $id ({$bj['projects']} Projekte, " . count($bj['files']) . " Dateien)" . ($current ? ", vorher $current" : ''));

// alte Releases aufräumen
$all = listReleases($REL);
usort($all, fn($a, $b) => filemtime("$REL/$b") <=> filemtime("$REL/$a"));
foreach (array_slice($all, (int)$CFG['keep_releases']) as $old) if ($old !== $id) rrmdir("$REL/$old");
exit(0);

// ---------------------------------------------------------------------------------------------

function out($s) { fwrite(STDOUT, $s . "\n"); }
function fail($s) { fwrite(STDERR, "FEHLER: $s\n"); global $LOG; if ($LOG && is_dir(dirname($LOG))) logMsg("FEHLER: $s"); exit(1); }
function logMsg($s) {
    global $LOG;
    $line = date('Y-m-d H:i:s') . "  $s\n";
    fwrite(STDOUT, $line);
    if (is_file($LOG) && filesize($LOG) > 512 * 1024) rename($LOG, $LOG . '.1');
    file_put_contents($LOG, $line, FILE_APPEND);
}

function httpGet($url, $max) {
    for ($i = 0; $i < 3; $i++) {           // kurze Aussetzer abfangen
        $d = httpGetOnce($url, $max);
        if ($d !== null) return $d;
        sleep(5 * ($i + 1));
    }
    return null;
}

function httpGetOnce($url, $max) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $buf = '';
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 180,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_USERAGENT => 'burnersen-deploy',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => function ($ch, $d) use (&$buf, $max) { $buf .= $d; return strlen($buf) > $max ? 0 : strlen($d); },
        ]);
        $ok = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return ($ok && $code === 200) ? $buf : null;
    }
    $ctx = stream_context_create(['http' => ['timeout' => 120, 'user_agent' => 'burnersen-deploy', 'ignore_errors' => true], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $d = @file_get_contents($url, false, $ctx, 0, $max + 1);
    $code = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $mm) ? (int)$mm[1] : 0;
    return ($d !== false && $code === 200 && strlen($d) <= $max) ? $d : null;
}

function extractZip($zipFile, $dir) {
    if (!class_exists('ZipArchive')) fail('PHP-Erweiterung zip fehlt');
    $z = new ZipArchive();
    if ($z->open($zipFile) !== true) { logMsg('ZIP kaputt'); exit(1); }
    for ($i = 0; $i < $z->numFiles; $i++) {
        $n = $z->getNameIndex($i);
        if (str_contains($n, '..') || str_starts_with($n, '/') || str_contains($n, '\\')) { logMsg("ZIP enthält unsicheren Pfad: $n"); exit(1); }
        // Symlinks im ZIP ablehnen
        if ($z->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) { logMsg("ZIP enthält Symlink: $n"); exit(1); }
    }
    $z->extractTo($dir);
    $z->close();
    $top = array_values(array_filter(scandir($dir), fn($x) => $x !== '.' && $x !== '..'));
    if (count($top) !== 1 || !is_dir("$dir/{$top[0]}")) { logMsg('ZIP-Aufbau unerwartet'); exit(1); }
    return "$dir/{$top[0]}";
}

function checkPath($f) {
    if (!preg_match('#^[A-Za-z0-9_][A-Za-z0-9._/-]*$#', $f) || str_contains($f, '..') || str_contains($f, '/.')) throw new Exception("Ungültiger Pfad: $f");
    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
    if (!in_array($ext, ALLOWED_EXT, true)) throw new Exception("Dateityp nicht erlaubt: $f");
}

function listFiles($dir, $base = null) {
    $base ??= $dir;
    $out = [];
    foreach (scandir($dir) as $e) {
        if ($e === '.' || $e === '..') continue;
        $p = "$dir/$e";
        if (is_link($p)) throw new Exception("Symlink im Paket: $e");
        if (is_dir($p)) array_push($out, ...listFiles($p, $base));
        else $out[] = substr($p, strlen($base) + 1);
    }
    return $out;
}

function listReleases($rel) {
    return array_values(array_filter(scandir($rel), fn($x) => preg_match('/^[a-f0-9]{8,40}$/', $x) && is_dir("$rel/$x")));
}

function copyChecked($from, $to) {
    if (!is_file($from)) throw new Exception(basename($from) . ' fehlt im Serverordner');
    copy($from, $to);
}

// Webordner auf den Stand des Releases bringen: jede Datei atomar per rename, danach Überflüssiges entfernen
function syncToDocroot($src, $docroot) {
    if (!is_dir($docroot)) fail("Webordner $docroot gibt es nicht");
    $want = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $relp = substr($f->getPathname(), strlen($src) + 1);
        $want[$relp] = true;
        $dst = "$docroot/$relp";
        if ($f->isDir()) { if (!is_dir($dst)) mkdir($dst, 0755, true); continue; }
        if (is_file($dst) && filesize($dst) === $f->getSize() && hash_file('sha256', $dst) === hash_file('sha256', $f->getPathname())) continue;
        $t = dirname($dst) . '/.deploy-' . basename($dst) . '.' . getmypid();
        copy($f->getPathname(), $t);
        chmod($t, 0644);
        rename($t, $dst);
    }
    // Was nicht mehr zum Build gehört, entfernen (außer geschützte Einträge)
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($docroot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $relp = substr($f->getPathname(), strlen($docroot) + 1);
        $top = explode('/', $relp)[0];
        if (in_array($top, PRESERVE, true) || isset($want[$relp])) continue;
        if ($f->isDir() && !$f->isLink()) @rmdir($f->getPathname()); else @unlink($f->getPathname());
    }
}

function rrmdir($d) {
    if (!file_exists($d) && !is_link($d)) return;
    if (is_file($d) || is_link($d)) { @unlink($d); return; }
    foreach (scandir($d) as $e) if ($e !== '.' && $e !== '..') rrmdir("$d/$e");
    @rmdir($d);
}

function relPath($from, $to) {
    $a = explode('/', trim(realpath($from) ?: $from, '/'));
    $b = explode('/', trim(realpath($to) ?: $to, '/'));
    while ($a && $b && $a[0] === $b[0]) { array_shift($a); array_shift($b); }
    return str_repeat('../', count($a)) . implode('/', $b);
}
