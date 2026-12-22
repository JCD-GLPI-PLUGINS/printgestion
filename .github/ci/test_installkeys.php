<?php
/**
 * Clés des fichiers d'installation (PluginPrintgestionAgenttoken), jouées sur la base simulée :
 *   - un lot par fichier, réservé par le premier PC, relançable par lui seul jusqu'au compte rendu ;
 *   - réponse « PGCLE … » à l'ouverture du fichier, pour chaque cas, sans rien consommer ;
 *   - un même PC reconnu d'un geste à l'autre, deux noms voisins jamais confondus ; dates dans un seul fuseau ;
 *   - sonde déplacée depuis : fichiers d'avant refusés, 1.0.4 comprise, et une ligne au journal ;
 *   - délai de grâce, enregistrement du script de sonde, décompte par entité ;
 *   - clés de la 1.0.4 reprises une fois, sans ressusciter une clé servie ; purge.
 *
 * Usage : php test_installkeys.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeinstall.php';

$FAILURES = 0;
$check    = fake_check();
$T        = 'PluginPrintgestionAgenttoken';
$D        = 'PluginPrintgestionAgentdeploy';
$K        = SchemaDB::KEYS;
$bundle   = static fn(string $platform = 'windows'): array => $T::createBundle(5, 'CABINETDEMO', $platform, array_map(
    static fn(string $asset) => $D::getCachedInstaller(true, $asset),
    array_combine($D::PLATFORM_ASSETS[$platform], $D::PLATFORM_ASSETS[$platform])
));
$status   = static fn(string $pull, string $pc = 'PC-ACCUEIL', string $asset = 'windows', string $version = '1.20'): string => $T::status($pull, $pc, $asset, $version);
$day      = static fn(int $time): string => date('d/m/Y H:i', $time);

// ── Règle pure ────────────────────────────────────────────────────────────────
$entry = static fn(array $fields): array => $fields + ['usage' => 'pull', 'computer' => '', 'uses' => 0, 'max_uses' => 10, 'expires' => 1000, 'date_used' => null, 'date_cancel' => null];
$check('état d\'une clé : chaque cas, le premier vrai l\'emporte', [
    $T::judge(null, null, 500),
    $T::judge($entry([]), null, 500),
    $T::judge($entry([]), '', 999),
    $T::judge($entry([]), 'PC-ACCUEIL', 1000),
    $T::judge($entry(['uses' => 10]), null, 500),
    $T::judge($entry(['uses' => 10, 'computer' => 'PC-ACCUEIL']), 'PC-COMPTA', 1000),
    $T::judge($entry(['uses' => 10, 'date_used' => '2026-12-22 10:00:00']), null, 5000),
    $T::judge($entry(['date_cancel' => '2026-12-22 10:00:00', 'date_used' => '2026-12-22 10:00:00']), null, 500),
], ['INCONNUE', 'OK', 'OK', 'EXPIREE', 'EPUISEE', 'EXPIREE', 'UTILISEE', 'ANNULEE']);
$check('lot réservé : son PC, avec ou sans domaine ; pas un autre, ni un PC sans nom', [
    $T::judge($entry(['computer' => 'PC-ACCUEIL']), 'pc-accueil.cabinetdemo.lan', 500),
    $T::judge($entry(['computer' => 'PC-ACCUEIL']), 'PC-COMPTA', 500),
    $T::judge($entry(['computer' => 'PC-ACCUEIL']), '', 500),
], ['OK', 'AUTRE', 'AUTRE']);
$same = static fn(string $reserved, string $pc): string => $T::judge($entry(['computer' => $reserved]), $pc, 500);
$check('même PC : casse, domaine, guillemets, barres inverses et retours à la ligne ne comptent pas', array_unique([
    $same('PC-ACCUEIL', 'pc-accueil'), $same('PC-ACCUEIL.cabinetdemo.lan', 'PC-ACCUEIL'), $same('MacBook Pro de Zoé', '"MacBook Pro" de\\ ZOÉ' . "\n"), $same('  PC-ACCUEIL', 'PC-ACCUEIL '),
]), ['OK']);
// Le script de sonde d'un Mac rend des octets UTF-8, que JSON::PP encode encore une fois.
$twice = static fn(string $name): string => mb_convert_encoding($name, 'UTF-8', 'ISO-8859-1');
$macs  = ['MacBook Pro de Zoé', 'iMac de Hélène', 'MacBook Air d’Émilie', 'PC-ACCUEIL'];
$check('Mac au nom accentué, accents encodés deux fois par le script de sonde : le même PC, et le nom remis à l\'endroit', [
    $twice('Zoé'), array_map(static fn(string $mac): string => $same($mac, $twice($mac)), $macs), array_map(static fn(string $mac): string => PluginPrintgestionProbekey::normalizeComputer($twice($mac)), $macs),
], ['ZoÃ©', ['OK', 'OK', 'OK', 'OK'], $macs]);
$check('nom déjà lisible : jamais touché', array_map([PluginPrintgestionProbekey::class, 'normalizeComputer'], [...$macs, 'PC-ÉTÉ', 'POSTE ß÷']), [...$macs, 'PC-ÉTÉ', 'POSTE ß÷']);
$check('deux PC qui se ressemblent : jamais confondus', array_unique([
    $same('MacBook Pro de Zoé', 'MacBook Pro de Paul'), $same('POSTE-ACCUEIL-MAIRIEEXEMPLE-1', 'POSTE-ACCUEIL-MAIRIEEXEMPLE-2'), $same('MacBook Pro 14.5 de Zoé', 'MacBook Pro 14.6 de Zoé'), $same('PC-ACCUEIL', '"\\'),
]), ['AUTRE']);
$late = 1000 + $T::GRACE;
$check('après la fin : compte rendu et enregistrement seulement, si le lot est réservé, deux heures', [
    $T::judge($entry(['usage' => 'report', 'computer' => 'PC-ACCUEIL']), 'PC-ACCUEIL', $late - 1),
    $T::judge($entry(['usage' => 'enroll', 'computer' => 'PC-ACCUEIL']), 'PC-ACCUEIL', $late - 1),
    $T::judge($entry(['usage' => 'report', 'computer' => 'PC-ACCUEIL']), 'PC-ACCUEIL', $late),
    $T::judge($entry(['usage' => 'report']), 'PC-ACCUEIL', 1000),
    $T::judge($entry(['usage' => 'pull', 'computer' => 'PC-ACCUEIL']), 'PC-ACCUEIL', 1000),
], ['OK', 'OK', 'EXPIREE', 'EXPIREE', 'EXPIREE']);

// ── Un fichier : trois clés, jamais en clair en base ──────────────────────────
fake_install_reset();
$keys = $bundle();
$rows = $DB->tables[$K];
$check('un lot de trois clés de 48 caractères, même lot, même fin', [
    array_keys($keys), array_column($rows, 'key_usage'), count(array_unique(array_column($rows, 'bundle'))), $rows[0]['bundle'][0],
    array_unique(array_column($rows, 'expires_at')), array_column($rows, 'max_uses'), strlen($keys['pull']) + strlen($keys['report']) + strlen($keys['enroll']),
], [['pull', 'report', 'enroll', 'expires'], ['pull', 'report', 'enroll'], 1, 'F', [$keys['expires']], [10, 1, 1], 144]);
$check('aucune clé en clair en base', array_filter([$keys['pull'], $keys['report'], $keys['enroll']], static fn(string $key) => str_contains(json_encode($DB->tables), $key)), []);
$check('adresse de vérification', $T::getCheckURL('abc', 'macos-arm64', '1.20'), 'https://glpi.exemple.test/plugins/printgestion/front/agentpull.php?t=abc&q=1&a=macos-arm64&v=1.20');
$check('adresse de récupération', $T::getPullURL('abc', 'linux'), 'https://glpi.exemple.test/plugins/printgestion/front/agentpull.php?t=abc&a=linux');
$check('sans installeur : pas de clé', [$T::createBundle(5, 'CABINETDEMO', 'windows', []), $T::create(5, [])], [null, null]);
fake_install_reset();
$DB->cut_at = 2;
$check('une clé non écrite : aucune ne reste, l\'erreur est au journal', [$T::createBundle(5, 'CABINETDEMO', 'windows', ['windows' => $D::getCachedInstaller()]), $DB->tables[$K], count(PluginPrintgestionLogger::$errors)], [null, [], 1]);

// ── Vie normale : vérifié, récupéré, relancé, installé ────────────────────────
fake_install_reset();
$keys = $bundle();
$check('vérification répétée : OK, rien de consommé ni de réservé', [$status($keys['pull']), $status($keys['pull'], 'PC-COMPTA'), array_column($DB->tables[$K], 'computer'), array_sum(array_column($DB->tables[$K], 'uses'))], ['PGCLE OK', 'PGCLE OK', [null, null, null], 0]);
$check('récupération : le premier PC réserve les trois clés', [$T::consume($keys['pull'], 'pull', 'PC-ACCUEIL')['entities_id'] ?? null, array_column($DB->tables[$K], 'computer')], [5, ['PC-ACCUEIL', 'PC-ACCUEIL', 'PC-ACCUEIL']]);
$check('un autre PC : refusé partout, la réservation ne bouge pas', [
    $T::consume($keys['pull'], 'pull', 'PC-COMPTA'), $T::consume($keys['report'], 'report', 'PC-COMPTA'), $T::reserve($T::peek($keys['enroll'], 'enroll'), 'PC-COMPTA'),
    $status($keys['pull'], 'PC-COMPTA'), array_unique(array_column($DB->tables[$K], 'computer')),
], [null, null, false, 'PGCLE AUTRE', ['PC-ACCUEIL']]);
$again = 0;
while ($T::consume($keys['pull'], 'pull', 'pc-accueil') !== null) {
    $again++;
}
$check('le même PC recommence : dix récupérations en tout, puis « relancé trop de fois », jamais « installation faite »', [$again, $status($keys['pull']), $status($keys['pull'], 'PC-COMPTA')], [9, 'PGCLE EPUISEE', 'PGCLE EPUISEE']);
$entry10 = $T::peek($keys['enroll'], 'enroll');
$check('la dixième récupération va au bout : enregistrement et compte rendu acceptés, puis « déjà servi »', [
    $T::reserve($entry10, 'pc-accueil'), $T::consume($keys['report'], 'report', 'PC-ACCUEIL')['tag'] ?? null, $status($keys['pull']),
], [true, 'CABINETDEMO', 'PGCLE UTILISEE ' . $day(time())]);
fake_install_reset();
$keys = $bundle('macos');
$check('Mac au nom entre guillemets : le même à la récupération, à l\'enregistrement et au compte rendu', [
    $T::consume($keys['pull'], 'pull', 'Mac "Accueil" \\ Zoé') !== null, array_unique(array_column($DB->tables[$K], 'computer')),
    $T::reserve($T::peek($keys['enroll'], 'enroll'), 'Mac Accueil  Zoé'), $T::consume($keys['report'], 'report', 'Mac "Accueil" \\ Zoé')['tag'] ?? null,
], [true, ['Mac Accueil  Zoé'], true, 'CABINETDEMO']);
fake_install_reset();
$keys = $bundle('macos');
$T::consume($keys['pull'], 'pull', 'MacBook Pro de Zoé');
$check('Mac au nom accentué : le script de sonde du même Mac s\'enregistre, celui d\'un autre non', [
    $T::reserve($T::peek($keys['enroll'], 'enroll'), $twice('MacBook Pro de Zoé')), $T::reserve($T::peek($keys['enroll'], 'enroll'), $twice('MacBook Pro de Chloé')),
], [true, false]);
fake_install_reset();
$keys = $bundle();
$T::consume($keys['pull'], 'pull', 'PC-ACCUEIL');
$check('une clé ne sert jamais à autre chose', [$T::consume($keys['pull'], 'report', 'PC-ACCUEIL'), $T::consume($keys['report'], 'pull', 'PC-ACCUEIL'), $T::peek($keys['report'], 'enroll')], [null, null, null]);
$check('compte rendu : une fois', [$T::consume($keys['report'], 'report', 'PC-ACCUEIL')['tag'] ?? null, $T::consume($keys['report'], 'report', 'PC-ACCUEIL')], ['CABINETDEMO', null]);
fake_set($K, ['date_used' => '2026-12-22 16:30:00'], ['key_usage' => 'pull']);
$check('fichier relancé après l\'installation : refusé, avec sa date', [$status($keys['pull']), $T::consume($keys['pull'], 'pull', 'PC-ACCUEIL')], ['PGCLE UTILISEE 22/12/2026 16:30', null]);
$entry = $T::peek($keys['enroll'], 'enroll');
$check('enregistrement encore possible après le compte rendu, sur ce PC', [$entry['agents_id'], $T::reserve($entry, 'PC-ACCUEIL')], [0, true]);
$T::close($entry);
$check('enregistrement réussi : la clé est fermée', $T::peek($keys['enroll'], 'enroll'), null);

// ── Deux demandes au même moment ──────────────────────────────────────────────
fake_install_reset();
$keys     = $bundle();
$DB->race = static fn() => fake_set($K, ['computer' => 'PC-COMPTA']);
$check('deux PC en même temps : un seul est servi', [$T::consume($keys['pull'], 'pull', 'PC-ACCUEIL'), $T::consume($keys['pull'], 'pull', 'PC-COMPTA')['entities_id'] ?? null], [null, 5]);

$DB->race = static fn() => $T::consume($keys['pull'], 'pull', 'PC-COMPTA');
$T::consume($keys['pull'], 'pull', 'PC-COMPTA');
$check('le même PC, deux récupérations en même temps : les deux sont comptées', $DB->tables[$K][0]['uses'], 3);
$both     = [];
$DB->race = static function () use ($T, $keys, &$both): void { $both[] = $T::consume($keys['report'], 'report', 'PC-COMPTA')['tag'] ?? null; };
$both[]   = $T::consume($keys['report'], 'report', 'PC-COMPTA')['tag'] ?? null;
$check('deux comptes rendus en même temps : un seul est pris', $both, ['CABINETDEMO', null]);
fake_install_reset();
$keys = $bundle();
fake_set($K, ['installlinks_id' => 1, 'computer' => 'PC-ACCUEIL']);
$DB->tables[SchemaDB::LINKS] = [['id' => 1, 'downloads' => 1]];
$DB->race = static fn() => $T::cancelLink(1);
$check('lien annulé pendant la récupération : rien n\'est servi', $T::consume($keys['pull'], 'pull', 'PC-ACCUEIL'), null);

// ── Réponse à l'ouverture du fichier ──────────────────────────────────────────
fake_install_reset();
$keys = $bundle();
$check('clé mal formée ou inconnue', [$status(''), $status('../etc'), $status($keys['pull'] . "\n"), $status(str_repeat('a', 48)), $status($keys['report'])], array_fill(0, 5, 'PGCLE INCONNUE'));
$check('fichier d\'une autre version, ou système que la clé n\'ouvre pas : à refaire', [$status($keys['pull'], 'PC-ACCUEIL', 'windows', '1.19'), $status($keys['pull'], 'PC-ACCUEIL', 'linux')], ['PGCLE REFAIRE', 'PGCLE REFAIRE']);
$cases = [
    'version de l\'agent changée' => static function () use ($D): void { $D::$version = '1.21'; },
    'TAG de l\'entité changé'     => static fn() => fake_set('glpi_entities', ['tag' => 'CABINETDEMO-2'], ['id' => 5]),
    'TAG de l\'entité vidé'       => static fn() => fake_set('glpi_entities', ['tag' => ''], ['id' => 5]),
    'entité disparue'             => static function () { global $DB; $DB->tables['glpi_entities'] = []; },
    'déploiement bloqué'          => static function () use ($D): void { $D::$blocked = ['windows']; },
];
foreach ($cases as $what => $change) {
    fake_install_reset();
    $keys = $bundle();
    $change();
    $check("$what : à refaire", $status($keys['pull']), 'PGCLE REFAIRE');
}
fake_install_reset();
$keys = $bundle();
$end  = strtotime('2026-12-20 09:05:00');
fake_set($K, ['expires_at' => $end]);
$check('huit jours après : expiré, avec sa date', $status($keys['pull']), 'PGCLE EXPIREE 20/12/2026 09:05');
$mac = (static function () use ($bundle): array { fake_install_reset(); return $bundle('macos'); })();
$check('macOS : la clé ouvre ses deux paquets', [$status($mac['pull'], 'MAC', 'macos-arm64'), $status($mac['pull'], 'MAC', 'macos-x86_64'), $status($mac['pull'], 'MAC', '')], ['PGCLE OK', 'PGCLE OK', 'PGCLE REFAIRE']);

// ── Un seul fuseau : le fichier est fait pendant une session, la page répond sans elle ────────────────────────────
$utc  = gmmktime(23, 30, 0, 12, 20, 2026);
$zone = date_default_timezone_get();
$date = static function (string $php, ?string $session, ?string $glpi) use ($T, $utc): string {
    date_default_timezone_set($php);
    $GLOBALS['CFG_GLPI']['timezone'] = $glpi;
    $_SESSION['glpitimezone']        = $session;
    return $T::localDate($utc);
};
$server = ini_get('date.timezone') ?: 'UTC';
$plain  = $date($server, null, null);
$check('fuseau de GLPI réglé : le même pour le fichier (session de Tokyo) et pour la page (serveur en UTC)',
    [$date('Asia/Tokyo', 'Asia/Tokyo', 'Europe/Paris'), $date('UTC', null, 'Europe/Paris')], ['21/12/2026 00:30', '21/12/2026 00:30']);
$check('sans fuseau dans GLPI, ou illisible : celui du serveur des deux côtés', array_unique([
    $date('Asia/Tokyo', 'Asia/Tokyo', null), $date('Asia/Tokyo', 'Asia/Tokyo', '0'), $date($server, null, 'Lune/Cratere'), $date($server, '0', 'NULL'),
]), [$plain]);
$check('aucun fuseau choisi (« 0 »), fuseau posé dans la configuration du serveur : le même avec et sans session',
    [$date('Europe/Paris', '0', '0'), $date('Europe/Paris', null, '0')], ['21/12/2026 00:30', '21/12/2026 00:30']);
fake_install_reset();
$keys = $bundle();
fake_set($K, ['expires_at' => $utc]);
$date('UTC', null, 'Europe/Paris');
$check('« PGCLE EXPIREE » dans ce fuseau', $status($keys['pull']), 'PGCLE EXPIREE 21/12/2026 00:30');
date_default_timezone_set($zone);
unset($_SESSION['glpitimezone']);

// ── Sonde déplacée : les fichiers d'avant ne servent plus ─────────────────────
fake_install_reset();
$keys = $bundle();
fake_departure(5, 9, 'CABINETDEMO', time());
fake_set('glpi_entities', ['tag' => ''], ['id' => 5]);
$check('fichier d\'avant le déplacement : à refaire à l\'ouverture, rien n\'est servi, une ligne au journal pour chacun, sans la clé', [
    fake_page('agentpull.php', ['t' => $keys['pull'], 'q' => '1', 'a' => 'windows', 'v' => '1.20', 'pc' => 'PC-ACCUEIL'])->content,
    fake_page('agentpull.php', ['t' => $keys['pull'], 'a' => 'windows', 'pc' => 'PC-ACCUEIL']),
    array_map(static fn(string $line): string => strtok($line, ':'), PluginPrintgestionLogger::$lines),
    str_contains(implode(PluginPrintgestionLogger::$lines), $keys['pull']), array_sum(array_column($DB->tables[$K], 'uses')),
], ["PGCLE REFAIRE\n", null, ['info agentpull Fichier d\'installation ouvert depuis 192.0.2.10 ', 'warning agentpull Récupération refusée à 192.0.2.10 '], false, 0]);
fake_set('glpi_entities', ['tag' => 'CABINETDEMO-2'], ['id' => 5]);
$check('entité réutilisée avec un autre TAG : le fichier d\'avant reste refusé, un neuf marche', [
    $status($keys['pull']), $status($T::createBundle(5, 'CABINETDEMO-2', 'windows', ['windows' => $D::getCachedInstaller(true)])['pull']),
], ['PGCLE REFAIRE', 'PGCLE OK']);

// ── La page elle-même ─────────────────────────────────────────────────────────
fake_install_reset();
$keys = $bundle();
$page = fake_page('agentpull.php', ['t' => $keys['pull'], 'q' => '1', 'a' => 'windows', 'v' => '1.20', 'pc' => 'PC-ACCUEIL']);
$check('page, vérification : 200 en texte, une ligne', [$page->status, $page->content, $page->headers['Content-Type'], $page->headers['Cache-Control']], [200, "PGCLE OK\n", 'text/plain; charset=UTF-8', 'no-store']);
$check('page, vérification sans clé ou avec un tableau : 200, inconnue', [fake_page('agentpull.php', ['q' => '1'])->content, fake_page('agentpull.php', ['q' => '1', 't' => ['x']])->content], ["PGCLE INCONNUE\n", "PGCLE INCONNUE\n"]);
$D::$altered = true;
$check('page, installeur modifié sur le disque : rien servi, rien compté', [fake_page('agentpull.php', ['t' => $keys['pull'], 'pc' => 'PC-ACCUEIL']), array_sum(array_column($DB->tables[$K], 'uses'))], [null, 0]);
$D::$altered = false;
$page = fake_page('agentpull.php', ['t' => $keys['pull'], 'pc' => 'PC-ACCUEIL', 'a' => 'windows']);
$check('page, récupération : installeur servi, compté, tracé', [$page::class, $page->status, array_sum(array_column($DB->tables[$K], 'uses')), count(Log::$lines)], ['Symfony\Component\HttpFoundation\StreamedResponse', 200, 1, 1]);
$check('page, autre PC ou autre système : 404', [fake_page('agentpull.php', ['t' => $keys['pull'], 'pc' => 'PC-COMPTA']), fake_page('agentpull.php', ['t' => $keys['pull'], 'pc' => 'PC-ACCUEIL', 'a' => 'linux'])], [null, null]);

// ── Décompte ──────────────────────────────────────────────────────────────────
fake_install_reset();
$first = $bundle();
$bundle('macos');
$T::createReport(5, 'CABINETDEMO', 'windows', true);
$T::createEnroll(5, 'windows', 12, true);
$T::createBundle(9, 'MAIRIEEXEMPLE', 'linux', ['linux' => $D::getCachedInstaller(false, 'linux')]);
$check('fichiers en cours : un par lot, les clés isolées ne comptent pas', [$T::countActive(5), $T::countActive(9), $T::countActive()], [2, 1, 3]);
$T::consume($first['report'], 'report', 'PC-ACCUEIL');
$check('un fichier installé ne compte plus', $T::countActive(5), 1);
fake_set($K, ['expires_at' => time() - 1]);
$check('un fichier expiré non plus', $T::countActive(), 0);

// ── Fichier de retrait, consigne, suivi : comme avant ─────────────────────────
fake_install_reset();
$report = $T::createReport(5, 'CABINETDEMO', 'windows', true);
$check('retrait : la question ne consomme rien, le droit de supprimer voyage avec la clé', [$T::peek($report, 'report')['purge'], $T::peek($report, 'report')['purge'], $T::consume($report, 'report', 'PC-ACCUEIL')['purge'], $T::peek($report, 'report')], [true, true, true, null]);
$enroll = $T::createEnroll(5, 'linux', 12, true);
$entry  = $T::peek($enroll, 'enroll');
$check('consigne d\'une sonde : sa sonde et la mise à jour demandée', [$entry['agents_id'], $entry['now'], $entry['platform'], $entry['users_id']], [12, true, 'linux', 7]);
$progress = $T::createProgress(5, 'PC-ACCUEIL', '192.0.2.20', true);
$entry    = $T::peek($progress, 'progress');
$check('suivi : relu autant qu\'il faut, un quart d\'heure', [$entry['pc'], $entry['ips'], $entry['local'], $T::peek($progress, 'progress') !== null, $entry['expires'] - $entry['created_at']], ['PC-ACCUEIL', '192.0.2.20', true, true, 900]);

// ── Clés de la 1.0.4 ──────────────────────────────────────────────────────────
fake_install_reset();
$old    = [str_repeat('1', 48), str_repeat('2', 48), str_repeat('3', 48)];
$base   = ['entities_id' => 5, 'expires' => time() + 3600, 'created_at' => time() - 3600, 'users_id' => 7];
$legacy = base64_encode(json_encode([
    // Sans usage : les toutes premières clés servaient à la récupération.
    $base + ['hash' => hash('sha256', $old[0]), 'assets' => ['windows' => ['version' => '1.20', 'sha256' => hash('sha256', 'windows1.20')]], 'version' => '1.20'],
    $base + ['hash' => hash('sha256', $old[1]), 'usage' => 'report', 'tag' => 'CABINETDEMO', 'platform' => 'windows', 'purge' => false],
    ['expires' => time() - 5] + $base + ['hash' => hash('sha256', $old[2]), 'usage' => 'pull'],
]));
unset($DB->tables[$K]);
Config::$values = [$T::KEY => $legacy];
$check('table absente : créée au premier usage, clés encore bonnes reprises, liste supprimée', [$T::peek($old[0], 'pull')['entities_id'] ?? null, count($DB->tables[$K]), Config::$values], [5, 2, []]);
$check('fichier de la 1.0.4 : servi une fois, sans nom de PC', [fake_page('agentpull.php', ['t' => $old[0], 'a' => 'windows'])->status ?? null, fake_page('agentpull.php', ['t' => $old[0], 'a' => 'windows'])], [200, null]);
Config::$values = [$T::KEY => $legacy];
$check('reprise rejouée : rien de repris, la clé servie ne revient pas', [$T::importLegacy(), $T::peek($old[0], 'pull'), Config::$values], [0, null, []]);
$check('compte rendu de la 1.0.4 : accepté', $T::consume($old[1], 'report', 'PC-ACCUEIL')['tag'] ?? null, 'CABINETDEMO');
fake_install_reset();
Config::$values = [$T::KEY => $legacy];
$DB->cut_at     = 2;
$check('reprise coupée : l\'ancienne liste est gardée, l\'usage suivant la finit', [$T::importLegacy(), Config::$values !== [], $T::peek($old[1], 'report')['entities_id'] ?? null, Config::$values], [1, true, 5, []]);

// Une clé de récupération de la 1.0.4 ne dit pas son TAG : le départ d'une sonde de son entité, depuis, la rend douteuse.
$legacy_after = static function (?int $left, string $with = 'CABINETDEMO', string $now = 'CABINETDEMO-2') use ($T, $legacy, $old): array {
    fake_install_reset();
    Config::$values = [$T::KEY => $legacy];
    if ($left !== null) {
        fake_departure(5, 9, $with, $left, 12, $with === 'CABINETDEMO');
        fake_set('glpi_entities', ['tag' => $now], ['id' => 5]);
    }
    return [$T::status($old[0], '', 'windows', '1.20'), fake_page('agentpull.php', ['t' => $old[0], 'a' => 'windows']) !== null];
};
$check('fichier de la 1.0.4, entité réutilisée après un déplacement : refusé ; départ d\'avant le fichier, ou d\'une autre entité : servi', [
    $legacy_after(time() - 60), $legacy_after(time() - 7200), $legacy_after(null),
], [['PGCLE REFAIRE', false], ['PGCLE OK', true], ['PGCLE OK', true]]);
$check('fichier de la 1.0.4, l\'entité a gardé ou retrouvé son TAG (sonde mal rangée renvoyée chez elle, sonde revenue) : servi', [
    $legacy_after(time() - 60, 'MAIRIEEXEMPLE', 'CABINETDEMO'), $legacy_after(time() - 60, 'CABINETDEMO', 'CABINETDEMO'),
], [['PGCLE OK', true], ['PGCLE OK', true]]);
// Entité renommée depuis (1.0.5) : son ancien TAG, que ce fichier pose, y mène encore ; repris par une autre entité, il n'y mène plus.
$legacy_renamed = static function (int $when, string $other) use ($T, $legacy, $old): array {
    fake_install_reset();
    Config::$values = [$T::KEY => $legacy];
    $GLOBALS['DB']->insert('glpi_plugin_printgestion_tagrenames', ['entities_id' => 5, 'agents_id' => 0, 'old_tag' => 'CABINETDEMO', 'new_tag' => 'CABINETDEMO-2', 'date_creation' => date('Y-m-d H:i:s', $when)]);
    fake_set('glpi_entities', ['tag' => 'CABINETDEMO-2'], ['id' => 5]);
    fake_set('glpi_entities', ['tag' => $other], ['id' => 9]);
    return [$T::status($old[0], '', 'windows', '1.20'), fake_page('agentpull.php', ['t' => $old[0], 'a' => 'windows']) !== null];
};
$check('fichier de la 1.0.4, entité renommée depuis : servi, sauf si une autre entité a repris son ancien TAG', [
    $legacy_renamed(time() - 60, 'MAIRIEEXEMPLE'), $legacy_renamed(time() - 60, 'cabinetdemo'), $legacy_renamed(time() - 7200, 'CABINETDEMO'),
], [['PGCLE OK', true], ['PGCLE REFAIRE', false], ['PGCLE OK', true]]);

// ── Purge ─────────────────────────────────────────────────────────────────────
fake_install_reset();
$bundle();
fake_set($K, ['expires_at' => time() - 91 * 86400]);
$kept = $bundle();
fake_set($K, ['expires_at' => time() - 89 * 86400], ['expires_at' => $kept['expires']]);
$check('purge : finies depuis plus de 90 jours seulement', [$T::purge(), count($DB->tables[$K])], [3, 3]);

echo $FAILURES === 0 ? "Tout est bon.\n" : "$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
