<?php
/**
 * Einrichtung der neuen Projektseite auf dem Netcup-Webspace (per SSH ausführen)
 *
 *   curl -fsSL https://raw.githubusercontent.com/burnersen/burnersen.de-dist/main/_server/install.php -o /install-site.php && php /install-site.php
 *
 * Was passiert:
 *  1. Serverordner /burnersen-site anlegen (außerhalb vom Webordner, nicht öffentlich)
 *  2. Impressum-Daten abfragen (Vorschlag aus der alten WordPress-Seite, falls vorhanden)
 *  3. WordPress sichern: Datenbank als SQL-Datei, Dateien komplett nach /backups/ verschieben (nichts wird gelöscht)
 *  4. Neue Seite zum ersten Mal ausspielen und prüfen
 *
 * Zurück zu WordPress:  php /install-site.php --restore
 * Nur Skripte aktualisieren (Config und Impressum bleiben): einfach noch mal ausführen
 */

if (PHP_SAPI !== 'cli') exit;
error_reporting(E_ALL);
date_default_timezone_set('Europe/Berlin');

const SRC = 'https://raw.githubusercontent.com/burnersen/burnersen.de-dist/main/_server/';
const BASE = '/burnersen-site';
const BACKUPS = '/backups';
const SITE_URL = 'https://tech.burnersen.de';

function say($s = '') { echo $s, "\n"; }
function ok($s) { say("  [ok] $s"); }
function warn($s) { say("  [!!] $s"); }
function stop($s) { say("\nABBRUCH: $s"); exit(1); }
function ask($q, $def = '') {
    echo $q . ($def !== '' ? " [$def]" : '') . ': ';
    $a = trim((string)fgets(STDIN));
    return $a === '' ? $def : $a;
}
function yes($q) { return in_array(strtolower(ask("$q (j/n)", 'n')), ['j', 'ja', 'y', 'yes'], true); }
function get($url) {
    $ctx = stream_context_create(['http' => ['timeout' => 60, 'user_agent' => 'burnersen-install', 'ignore_errors' => true]]);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'burnersen-install', CURLOPT_HEADER => false]);
        $d = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return $c === 200 ? $d : null;
    }
    $d = @file_get_contents($url, false, $ctx);
    return $d === false ? null : $d;
}
function head($url) {
    if (!function_exists('curl_init')) return [0, []];
    $h = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'burnersen-install',
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$h) { $p = explode(':', $l, 2); if (count($p) === 2) $h[strtolower(trim($p[0]))] = trim($p[1]); return strlen($l); }]);
    curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$c, $h];
}

say("== Neue Projektseite einrichten ==\n");

// ---------- Zurück zu WordPress ----------
if (in_array('--restore', $argv, true)) {
    $cands = glob(BACKUPS . '/wordpress-*', GLOB_ONLYDIR) ?: [];
    if (!$cands) stop('Keine WordPress-Sicherung in ' . BACKUPS . ' gefunden.');
    rsort($cands);
    $bk = ask('Welche Sicherung zurückholen?', $cands[0]);
    $cfg = is_file(BASE . '/config.php') ? require BASE . '/config.php' : null;
    $doc = ask('Webordner', $cfg['docroot'] ?? '/tech.burnersen.de/httpdocs');
    if (!is_dir("$bk/httpdocs") || !is_dir($doc)) stop('Pfade stimmen nicht.');
    if (!yes("Neue Seite aus $doc wegschieben und WordPress aus $bk zurückholen?")) stop('Nichts geändert.');
    touch(BASE . '/DISABLED');   // Cron spielt dann nichts mehr aus
    $away = BACKUPS . '/neue-seite-' . date('Y-m-d-His');
    mkdir($away, 0750, true);
    foreach (scandir($doc) as $e) if (!in_array($e, ['.', '..', '.well-known'], true)) rename("$doc/$e", "$away/$e");
    foreach (scandir("$bk/httpdocs") as $e) if (!in_array($e, ['.', '..', '.well-known'], true)) rename("$bk/httpdocs/$e", "$doc/$e");
    ok("WordPress ist zurück. Neue Seite liegt in $away, automatische Updates sind aus (" . BASE . "/DISABLED).");
    say("   Die Datenbank wurde nie gelöscht, WordPress läuft sofort wieder.");
    exit(0);
}

// ---------- 0. Voraussetzungen ----------
if (PHP_VERSION_ID < 80000) stop('PHP 8 oder neuer nötig, hier läuft ' . PHP_VERSION);
if (!class_exists('ZipArchive')) stop('PHP-Erweiterung zip fehlt.');
if (!function_exists('curl_init') && !ini_get('allow_url_fopen')) stop('Weder curl noch allow_url_fopen verfügbar.');
ok('PHP ' . PHP_VERSION . ', zip vorhanden');

// ---------- 1. Serverordner und Skripte ----------
foreach ([BASE, BASE . '/legal', BASE . '/state', BASE . '/logs', BASE . '/releases', BACKUPS] as $d) if (!is_dir($d)) mkdir($d, 0750, true);
$update = is_file(BASE . '/config.php');
if ($update) {
    $bk = BACKUPS . '/burnersen-site-skripte-' . date('Y-m-d-His');
    mkdir($bk, 0750, true);
    foreach (['deploy.php', 'kontakt.php', 'htaccess'] as $f) if (is_file(BASE . "/$f")) copy(BASE . "/$f", "$bk/$f");
    ok("Bestehende Einrichtung gefunden, alte Skripte gesichert nach $bk");
}
foreach (['deploy.php', 'kontakt.php', 'htaccess', 'config.example.php', 'legal/impressum.example.html'] as $f) {
    $d = get(SRC . $f);
    if ($d === null || strlen($d) < 50) stop("Konnte $f nicht von GitHub laden.");
    $t = BASE . "/$f.neu";
    file_put_contents($t, $d);
    if (str_ends_with($f, '.php')) {
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($t) . ' 2>&1', $o, $rc);
        if ($rc !== 0) { @unlink($t); stop("$f hat einen Syntaxfehler, nichts geändert."); }
    }
    rename($t, BASE . "/$f");
}
ok('Skripte liegen in ' . BASE);

if ($update) {
    say("\nNur die Skripte wurden aktualisiert. Neu ausspielen:");
    say('   php ' . BASE . '/deploy.php --force');
    exit(0);
}

// ---------- 2. Webordner und Impressum ----------
$doc = '/tech.burnersen.de/httpdocs';
if (!is_dir($doc)) {
    $list = array_filter(glob('/*/httpdocs', GLOB_ONLYDIR) ?: []);
    say('Gefundene Webordner: ' . implode(', ', $list));
    $doc = ask('Webordner von tech.burnersen.de');
}
if (!is_dir($doc)) stop("Webordner $doc gibt es nicht.");
ok("Webordner: $doc");

// Vorschlag aus dem alten Impressum-Plugin (Starterkit) holen
$pre = ['name' => '', 'z1' => '', 'z2' => '', 'mail' => ''];
foreach (glob("$doc/wp-content/mu-plugins/*.php") ?: [] as $f) {
    $c = (string)file_get_contents($f);
    if (!str_contains($c, 'bt_imp_daten')) continue;
    if (preg_match("/'name'\s*=>\s*'([^']+)'/", $c, $m)) $pre['name'] = $m[1];
    if (preg_match("/'anschrift'\s*=>\s*\[([^\]]+)\]/", $c, $m) && preg_match_all("/'([^']+)'/", $m[1], $mm)) {
        $z = array_values(array_filter($mm[1], fn($x) => $x !== $pre['name']));
        $pre['z1'] = $z[0] ?? ''; $pre['z2'] = $z[1] ?? '';
    }
    if (preg_match("/'an'\s*=>\s*'([^']+@[^']+)'/", $c, $m)) $pre['mail'] = $m[1];
    ok('Impressum-Daten aus der alten Seite gefunden (' . basename($f) . '), bitte prüfen:');
    break;
}
say("\nAngaben fürs Impressum (Enter übernimmt den Vorschlag in Klammern):");
$name = ask('  Vor- und Nachname', $pre['name']);
$z1 = ask('  Straße und Hausnummer', $pre['z1']);
$z2 = ask('  PLZ und Ort', $pre['z2']);
$mail = ask('  E-Mail im Impressum, hier kommen auch die Kontaktformular-Nachrichten an', $pre['mail']);
$from = ask('  Absender für Formular-Mails (Postfach auf diesem Hosting)', str_ends_with($mail, '@burnersen.de') ? $mail : 'kontakt@burnersen.de');
if (!$name || !$z1 || !$z2 || !filter_var($mail, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) stop('Angaben unvollständig, nichts geändert.');

$h = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
[$hn, $h1, $h2, $hm] = [$h($name), $h($z1), $h($z2), $h($mail)];
$imp = "<h2>Angaben gemäß § 5 DDG</h2>\n<p>$hn<br>\n$h1<br>\n$h2<br>\nDeutschland</p>\n\n"
     . "<h2>Kontakt</h2>\n<p>E-Mail: <a href=\"mailto:$hm\">$hm</a></p>\n\n"
     . "<h2>Verantwortlich für den Inhalt nach § 18 Abs. 2 MStV</h2>\n<p>$hn, Anschrift wie oben</p>\n";
file_put_contents(BASE . '/legal/impressum.html', $imp);
$cfg = "<?php\n// Nur auf dem Server, nie bei GitHub. Erstellt am " . date('d.m.Y H:i') . "\nreturn [\n"
     . "    'repo'          => 'burnersen/burnersen.de-dist',\n"
     . "    'branch'        => 'main',\n"
     . "    'docroot'       => " . var_export($doc, true) . ",\n"
     . "    'min_projects'  => 3,\n"
     . "    'keep_releases' => 2,\n"
     . "    'mail_to'       => " . var_export($mail, true) . ",\n"
     . "    'mail_from'     => " . var_export($from, true) . ",\n"
     . "    'secret'        => '" . bin2hex(random_bytes(32)) . "',\n];\n";
file_put_contents(BASE . '/config.php', $cfg);
chmod(BASE . '/config.php', 0600);
ok('config.php und Impressum angelegt');

// ---------- 3. WordPress sichern und wegschieben ----------
if (is_file("$doc/wp-config.php") || is_file("$doc/index.php")) {
    $bk = BACKUPS . '/wordpress-' . date('Y-m-d-His');
    mkdir("$bk/httpdocs", 0750, true);
    say("\nSichere WordPress nach $bk ...");
    $wpc = is_file("$doc/wp-config.php") ? (string)file_get_contents("$doc/wp-config.php") : '';
    $def = fn($k) => preg_match('/define\(\s*[\'"]' . preg_quote($k, '/') . '[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]/', $wpc, $m) ? $m[1] : null;
    if ($wpc && $def('DB_NAME')) {
        [$host, $port] = array_pad(explode(':', $def('DB_HOST') ?: 'localhost', 2), 2, null);
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = @new mysqli($host, $def('DB_USER'), $def('DB_PASSWORD'), $def('DB_NAME'), $port ? (int)$port : 3306);
        if ($db->connect_errno) stop('Keine Verbindung zur WordPress-Datenbank: ' . $db->connect_error . '. Nichts verschoben.');
        $db->set_charset('utf8mb4');
        $gz = gzopen("$bk/datenbank.sql.gz", 'wb6');
        gzwrite($gz, "-- WordPress-Datenbank " . $def('DB_NAME') . ", gesichert " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
        $tables = 0; $rows = 0;
        $res = $db->query('SHOW TABLES');
        while ($t = $res->fetch_row()) {
            $t = $t[0]; $tables++;
            $cr = $db->query("SHOW CREATE TABLE `$t`")->fetch_row()[1];
            gzwrite($gz, "DROP TABLE IF EXISTS `$t`;\n$cr;\n");
            $q = $db->query("SELECT * FROM `$t`", MYSQLI_USE_RESULT);
            while ($r = $q->fetch_row()) {
                $vals = array_map(fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string((string)$v) . "'", $r);
                gzwrite($gz, "INSERT INTO `$t` VALUES (" . implode(',', $vals) . ");\n");
                $rows++;
            }
            $q->free();
            gzwrite($gz, "\n");
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);
        ok("Datenbank gesichert: $tables Tabellen, $rows Zeilen ($bk/datenbank.sql.gz)");
    } else {
        warn('Keine WordPress-Datenbank gefunden, nur Dateien werden gesichert.');
    }
    $n = 0;
    foreach (scandir($doc) as $e) {
        if (in_array($e, ['.', '..', '.well-known'], true)) continue;
        if (!rename("$doc/$e", "$bk/httpdocs/$e")) stop("Konnte $e nicht verschieben. Bisher verschoben liegt in $bk/httpdocs. Zurück: php /install-site.php --restore");
        $n++;
    }
    file_put_contents("$bk/LIESMICH.txt", "Sicherung der alten WordPress-Seite vom " . date('d.m.Y H:i') . "\n\n"
        . "httpdocs/            alle Dateien aus $doc (verschoben, nicht kopiert)\n"
        . "datenbank.sql.gz     komplette Datenbank (die Datenbank selbst ist NICHT gelöscht)\n\n"
        . "Zurück zu WordPress:  php /install-site.php --restore\n");
    ok("$n Einträge aus dem Webordner nach $bk/httpdocs verschoben");
}

// ---------- 4. Erstes Ausspielen ----------
say("\nHole die neue Seite von GitHub ...");
for ($try = 1; $try <= 3; $try++) {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE . '/deploy.php') . ' --first-run', $rc);
    if ($rc === 0 && is_file(BASE . '/state/current') && is_file("$doc/index.html")) break;
    if ($try === 3) stop('Ausspielen hat nicht geklappt (siehe oben). Der Webordner ist gerade leer!' . "\n" . '   Noch mal versuchen: php ' . BASE . '/deploy.php --first-run' . "\n" . '   Oder zurück zu WordPress: php /install-site.php --restore');
    say("Noch mal in 20 Sekunden ...");
    sleep(20);
}

// ---------- 5. Prüfen ----------
say("\nPrüfe die Seite von außen ...");
$checks = [
    ['/', 200, 'Startseite'], ['/en/', 200, 'Englisch'], ['/impressum/', 200, 'Impressum'], ['/datenschutz/', 200, 'Datenschutz'],
    ['/kontakt.php', 200, 'Kontaktformular'], ['/build.json', 403, 'build.json gesperrt'], ['/wp-login.php', 403, 'WordPress-Login gesperrt'],
];
$hdrOk = true;
foreach ($checks as [$p, $want, $label]) {
    [$code, $hd] = head(SITE_URL . $p);
    $code === $want ? ok("$label ($code)") : warn("$label: erwartet $want, bekommen $code");
    if ($p === '/' && empty($hd['content-security-policy'])) $hdrOk = false;
}
$impHtml = get(SITE_URL . '/impressum/') ?? '';
str_contains($impHtml, $h($name)) ? ok('Impressum enthält deinen Namen') : warn('Impressum ohne Namen? Bitte im Browser ansehen.');
if (!$hdrOk) {
    warn('Sicherheits-Header fehlen bei den HTML-Seiten. Grund: nginx liefert statische Dateien direkt aus.');
    say('       Plesk > tech.burnersen.de > Apache & nginx: "Intelligente Verarbeitung statischer Dateien" und');
    say('       "Statische Dateien direkt über nginx bereitstellen" ausschalten, dann: php ' . BASE . '/deploy.php --force');
} else ok('Sicherheits-Header sind aktiv');

say("\n== Fertig ==");
say("Letzter Schritt in Plesk: Geplante Aufgaben > Aufgabe hinzufügen");
say("   Art: Befehl ausführen    Befehl: php " . BASE . "/deploy.php    Ausführen: Benutzerdefiniert, */15 * * * *");
say("   Benachrichtigung: nur bei Fehlern");
say("Zurück zu WordPress, falls nötig: php /install-site.php --restore");
