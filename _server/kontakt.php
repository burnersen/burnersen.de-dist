<?php
/**
 * Kontaktformular für tech.burnersen.de
 * Einzige PHP-Datei im Webordner. Schickt nur eine E-Mail, speichert keine Nachrichten,
 * setzt keine Cookies, lädt nichts von außen. Spamschutz ohne Captcha:
 * Fallenfeld, signierter Zeitstempel (5 s bis 1 Tag), Bremse je Verbindung (nur als Hash, max. 24 h).
 * deploy.php setzt Mail-Adressen und Geheimnis aus config.php ein (die Datei wird ausgeführt, nie als Text ausgeliefert).
 */
declare(strict_types=1);

// Beide Werte setzt deploy.php beim Ausspielen ein (Plesk erlaubt PHP nur den Webordner und den tmp-Ordner des Webspace)
$CFG = '__CFG__';
$state = '__STATE__';
$en = (($_GET['lang'] ?? $_POST['lang'] ?? '') === 'en');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$T = $en ? [
    'title' => 'Contact', 'intro' => 'Write me a message. I will answer by e-mail.',
    'name' => 'Name (optional)', 'email' => 'Your e-mail address', 'msg' => 'Message', 'send' => 'Send',
    'ok' => 'Thanks! Your message is on its way. I will get back to you soon.',
    'err_email' => 'Please enter a valid e-mail address.', 'err_msg' => 'Please write a message (at least 10 characters).',
    'err_time' => 'The form was sent too fast or is too old. Please try again.', 'err_limit' => 'Too many messages. Please try again later.',
    'err_mail' => 'Sending failed. Please try again later.',
    'privacy' => 'Your details are only used to answer you and are sent to me by e-mail only, nothing is stored on this website. Details in the',
    'privacyLink' => 'privacy policy', 'back' => 'Back to the tools', 'home' => '/en/', 'imprint' => 'Legal notice', 'priv' => 'Privacy',
] : [
    'title' => 'Kontakt', 'intro' => 'Schreib mir einfach eine Nachricht. Ich antworte per E-Mail.',
    'name' => 'Name (freiwillig)', 'email' => 'Deine E-Mail-Adresse', 'msg' => 'Nachricht', 'send' => 'Absenden',
    'ok' => 'Danke! Deine Nachricht ist unterwegs. Ich melde mich bald.',
    'err_email' => 'Bitte gib eine gültige E-Mail-Adresse an.', 'err_msg' => 'Bitte schreib eine Nachricht (mindestens 10 Zeichen).',
    'err_time' => 'Das Formular wurde zu schnell abgeschickt oder ist zu alt. Bitte noch mal versuchen.', 'err_limit' => 'Zu viele Nachrichten. Bitte später noch mal versuchen.',
    'err_mail' => 'Senden hat nicht geklappt. Bitte später noch mal versuchen.',
    'privacy' => 'Deine Angaben nutze ich nur, um dir zu antworten. Sie werden nur per E-Mail an mich geschickt und nicht auf der Website gespeichert. Mehr dazu in der',
    'privacyLink' => 'Datenschutzerklärung', 'back' => 'Zurück zu den Tools', 'home' => '/', 'imprint' => 'Impressum', 'priv' => 'Datenschutz',
];

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$sign = fn($t) => hash_hmac('sha256', 'kontakt|' . $t, $CFG['secret']);
if (!is_dir($state)) @mkdir($state, 0750, true);

// Bremse: Zähler je Verbindung (IPv6 als /64-Netz), nur als gesalzener Hash, Dateien werden nach 24 h gelöscht
function bremse(string $dir, string $key, int $limit, bool $count): bool {
    $f = $dir . '/' . $key;
    $now = time();
    $hits = is_file($f) ? array_filter(array_map('intval', explode(',', (string)file_get_contents($f))), fn($t) => $t > $now - 3600) : [];
    if (count($hits) >= $limit) return false;
    if ($count) { $hits[] = $now; file_put_contents($f, implode(',', $hits), LOCK_EX); }
    return true;
}
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (str_contains($ip, ':')) { $bin = @inet_pton($ip); $ip = $bin ? bin2hex(substr($bin, 0, 8)) : $ip; }
$connKey = 'c' . substr(hash_hmac('sha256', $ip, $CFG['secret']), 0, 32);

$msg = ''; $cls = ''; $done = false;
$v = ['name' => '', 'email' => '', 'nachricht' => ''];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // Aufräumen: alte Zählerdateien weg
    foreach (glob($state . '/c*') ?: [] as $f) if (filemtime($f) < time() - 86400) @unlink($f);

    $v['name'] = trim(preg_replace('/[\r\n\t]+/', ' ', mb_substr((string)($_POST['name'] ?? ''), 0, 100)));
    $v['email'] = trim(mb_substr((string)($_POST['email'] ?? ''), 0, 200));
    $v['nachricht'] = trim(mb_substr((string)($_POST['nachricht'] ?? ''), 0, 5000));
    $ts = (string)($_POST['ts'] ?? '');
    [$t, $sig] = array_pad(explode('.', $ts, 2), 2, '');
    $age = time() - (int)$t;

    if (($_POST['website'] ?? '') !== '') { $done = true; $msg = $T['ok']; $cls = 'ok'; }   // Bot: so tun, als ob
    elseif (!ctype_digit($t) || !hash_equals($sign($t), $sig) || $age < 5 || $age > 86400) { $msg = $T['err_time']; $cls = 'fehler'; }
    elseif (!filter_var($v['email'], FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $v['email'])) { $msg = $T['err_email']; $cls = 'fehler'; }
    elseif (mb_strlen($v['nachricht']) < 10) { $msg = $T['err_msg']; $cls = 'fehler'; }
    elseif (!bremse($state, $connKey, 5, false) || !bremse($state, 'cgesamt', 30, false)) { $msg = $T['err_limit']; $cls = 'fehler'; }
    else {
        bremse($state, $connKey, 5, true);
        bremse($state, 'cgesamt', 30, true);
        $subject = '=?UTF-8?B?' . base64_encode('[tech.burnersen.de] Nachricht' . ($v['name'] !== '' ? ' von ' . $v['name'] : '')) . '?=';
        $body = "Neue Nachricht über das Kontaktformular auf tech.burnersen.de\n\n"
              . "Name:   " . ($v['name'] !== '' ? $v['name'] : '-') . "\n"
              . "E-Mail: " . $v['email'] . "\n"
              . "Sprache: " . ($en ? 'en' : 'de') . "\n\n"
              . $v['nachricht'] . "\n";
        $headers = "From: tech.burnersen.de <{$CFG['mail_from']}>\r\n"
                 . "Reply-To: {$v['email']}\r\n"
                 . "Content-Type: text/plain; charset=UTF-8\r\n"
                 . "Content-Transfer-Encoding: 8bit\r\nMIME-Version: 1.0";
        if (@mail($CFG['mail_to'], $subject, $body, $headers, '-f' . $CFG['mail_from'])) {
            $done = true; $msg = $T['ok']; $cls = 'ok';
        } else { $msg = $T['err_mail']; $cls = 'fehler'; }
    }
}

$now = (string)time();
$lang = $en ? 'en' : 'de';
?><!doctype html>
<html lang="<?= $lang ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $h($T['title']) ?> · burnersen@tech</title>
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="/assets/style.css">
</head>
<body>
<header class="top"><div class="wrap">
<a class="logo" href="<?= $T['home'] ?>"><span class="u">burnersen</span><span class="at">@</span><span class="h">tech</span><span class="p">:~$</span></a>
<nav aria-label="Navigation"><a href="<?= $T['home'] ?>#tools">./tools</a><a href="/kontakt.php<?= $en ? '' : '?lang=en' ?>" class="lang"><?= $en ? 'DE' : 'EN' ?></a></nav>
</div></header>
<main id="main">
<section class="legal kontakt"><div class="wrap">
<h1><?= $h($T['title']) ?></h1>
<?php if ($msg): ?><p class="<?= $cls ?>" role="status"><?= $h($msg) ?></p><?php endif; ?>
<?php if ($done): ?>
<p><a class="btn" href="<?= $T['home'] ?>#tools"><?= $h($T['back']) ?></a></p>
<?php else: ?>
<p><?= $h($T['intro']) ?></p>
<form method="post" action="/kontakt.php<?= $en ? '?lang=en' : '' ?>" accept-charset="UTF-8">
<input type="hidden" name="ts" value="<?= $now . '.' . $sign($now) ?>">
<input type="hidden" name="lang" value="<?= $lang ?>">
<div class="falle" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
<div><label for="kf-name"><?= $h($T['name']) ?></label><input id="kf-name" type="text" name="name" maxlength="100" autocomplete="name" value="<?= $h($v['name']) ?>"></div>
<div><label for="kf-email"><?= $h($T['email']) ?></label><input id="kf-email" type="email" name="email" maxlength="200" required autocomplete="email" value="<?= $h($v['email']) ?>"></div>
<div><label for="kf-msg"><?= $h($T['msg']) ?></label><textarea id="kf-msg" name="nachricht" maxlength="5000" required><?= $h($v['nachricht']) ?></textarea></div>
<p class="muted"><?= $h($T['privacy']) ?> <a href="/datenschutz/"><?= $h($T['privacyLink']) ?></a>.</p>
<button type="submit"><?= $h($T['send']) ?></button>
</form>
<?php endif; ?>
</div></section>
</main>
<footer class="foot"><div class="wrap"><p><a href="/impressum/"><?= $h($T['imprint']) ?></a> · <a href="/datenschutz/"><?= $h($T['priv']) ?></a></p></div></footer>
</body>
</html>
