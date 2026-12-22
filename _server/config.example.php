<?php
// Kopieren nach config.php und ausfüllen. config.php liegt nur auf dem Server, nie bei GitHub.
return [
    'repo'          => 'burnersen/burnersen.de-dist',
    'branch'        => 'main',
    'docroot'       => '/tech.burnersen.de/httpdocs',   // Webordner der Domain (so wie ihn die SSH-Shell sieht)
    'min_projects'  => 3,                               // weniger Projekte = Build sieht kaputt aus, wird abgelehnt
    'keep_releases' => 5,                               // so viele alte Stände bleiben für Rollback liegen
    'mail_to'       => 'DEINE-ADRESSE@example.org',     // hier kommen die Nachrichten aus dem Kontaktformular an
    'mail_from'     => 'kontakt@burnersen.de',          // Absender, muss ein Postfach auf diesem Hosting sein (SPF)
    'secret'        => 'HIER-ZUFALLSWERT',              // wird bei der Einrichtung per openssl rand -hex 32 erzeugt
];
