<?php
/**
 * Lien de téléchargement donné à un client (PluginPrintgestionInstalllink), joué sur la base simulée :
 *   - création et annulation : refus motivés, clés dérivées, rien en clair en base ni dans l'historique ;
 *   - page du client : chaque état, une ouverture sans effet, rien d'interne montré, tout échappé ;
 *   - code par mail : délais, essais, demandes simultanées, envoi raté, déblocage ;
 *   - fichier : jamais sans code, liste blanche des systèmes, trente au plus, installation par un seul PC.
 *
 * Usage : php test_installlink.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeinstall.php';

$FAILURES = 0;
$check    = fake_check();
$L        = 'PluginPrintgestionInstalllink';
$T        = 'PluginPrintgestionAgenttoken';
$D        = 'PluginPrintgestionAgentdeploy';
$N        = 'PluginPrintgestionNotify';
$LINKS    = SchemaDB::LINKS;

$entity = static function (int $id = 5): Entity { $entity = new Entity(); $entity->getFromDB($id); return $entity; };
/** Crée un lien et rend sa clé, lue dans l'adresse montrée à son créateur. */
$create = static function (string $ips = '') use ($L, $entity): string {
    $L::createFor($entity(), 'contact@example.org', $ips);
    return substr((string) strrchr((string) end($_SESSION[$L::SESSION_KEY]), '='), 1);
};
$open = static fn(string $token): string => $L::respond($token, false, [])['html'] ?? '';
$post = static fn(string $token, array $fields): array => $L::respond($token, true, $fields);
/** Le code du dernier mail parti. */
$code   = static fn(): string => (string) end(PluginPrintgestionNotify::$sent)['code'];
$link   = static fn(string $field) => $GLOBALS['DB']->tables[SchemaDB::LINKS][0][$field] ?? null;
$unlock = static fn(string $html): string => preg_match("/name='unlock' value='([a-f0-9]{48})'/", $html, $m) === 1 ? $m[1] : '';
/** Une minute a passé depuis le dernier envoi. */
$wait = static fn() => fake_set(SchemaDB::LINKS, ['code_last' => time() - 60]);
/** Lien débloqué par un bon code : [clé, jeton de déblocage]. */
$unlocked = static function (string $ips = '') use ($create, $post, $code, $unlock): array {
    $token = $create($ips);
    $post($token, ['do' => 'code']);
    return [$token, $unlock($post($token, ['do' => 'verify', 'code' => $code()])['html'])];
};

// ── Création ──────────────────────────────────────────────────────────────────
fake_install_reset();
$token = $create("192.0.2.20-22,\n 192.0.2.30");
$rows  = $DB->tables[SchemaDB::KEYS];
$check('neuf clés dérivées, un seul lot, même fin que le lien', [
    count($rows), array_unique(array_column($rows, 'bundle')), array_unique(array_column($rows, 'expires_at')), array_unique(array_column($rows, 'installlinks_id')),
    array_diff(array_column($rows, 'key_hash'), array_map(static fn(array $row) => hash('sha256', $L::deriveKey($token, $row['key_usage'], $row['platform'])), $rows)),
], [9, ['L1'], [$link('expires_at')], [1], []]);
$check('les neuf clés sont différentes, au format des autres', [count(array_unique(array_column($rows, 'key_hash'))), $T::isWellFormed($L::deriveKey($token, 'pull', 'windows'))], [9, true]);
$known = $L::deriveKey($token, 'pull', 'windows');
GLPIKey::$key = 'un-autre-serveur';
$check('le lien seul ne donne pas les clés du fichier : il y faut le secret du serveur', $L::deriveKey($token, 'pull', 'windows') === $known, false);
GLPIKey::$key = 'cle-du-serveur-de-test';
$check('la clé du lien : ni en base, ni dans l\'historique', [str_contains(json_encode($DB->tables), $token), str_contains(implode(Log::$lines), $token), count(Log::$lines)], [false, false, 1]);
$check('adresses rangées une par ligne, TAG gardé', [$link('ips'), $link('tag'), $link('email')], ["192.0.2.20-22\n192.0.2.30", 'CABINETDEMO', 'contact@example.org']);
$check('le lien compte dans les fichiers en cours de l\'entité', $T::countActive(5), 1);

fake_install_reset();
GLPIKey::$key = null;
$check('clé de sécurité de GLPI absente : refusé, rien n\'est créé', [$L::createFor($entity(), 'contact@example.org', '')['ok'], count($DB->tables[$LINKS]), count($DB->tables[SchemaDB::KEYS])], [false, 0, 0]);
GLPIKey::$key = 'cle-du-serveur-de-test';

$refused = static function (string $email, string $ips = '', ?Closure $before = null) use ($L, $entity): array {
    fake_install_reset();
    if ($before !== null) {
        $before();
    }
    $result = $L::createFor($entity(), $email, $ips);
    return [$result['ok'], $result['message'] !== '', count($GLOBALS['DB']->tables[SchemaDB::LINKS]) + count($GLOBALS['DB']->tables[SchemaDB::KEYS])];
};
$cases = [
    'sans adresse mail'                    => $refused(''),
    'adresse mail incorrecte'              => $refused('contact@'),
    'retour à la ligne dans l\'adresse'    => $refused("contact@example.org\nBcc: autre@example.org"),
    'adresse d\'imprimante incorrecte'     => $refused('contact@example.org', '192.0.2.300'),
    'trop d\'adresses'                     => $refused('contact@example.org', str_repeat('192.0.2.1 ', 500)),
    // 3 999 caractères ici, 4 248 dans le fichier : le compte rendu du PC serait refusé.
    'trop d\'adresses une fois dans le fichier' => $refused('contact@example.org', implode("\n", array_map(static fn(int $i): string => sprintf('192.168.%d.%d', 100 + intdiv($i, 100), 100 + $i % 100), range(0, 249)))),
    'aucun système prêt'                   => $refused('contact@example.org', '', static function () use ($D): void { $D::$blocked = ['windows', 'linux', 'macos']; }),
    'entité sans TAG'                      => $refused('contact@example.org', '', static fn() => fake_set('glpi_entities', ['tag' => ''])),
    'notifications coupées'                => $refused('contact@example.org', '', static function (): void { $GLOBALS['CFG_GLPI']['use_notifications'] = 0; }),
    'envoi par mail coupé'                 => $refused('contact@example.org', '', static function (): void { $GLOBALS['CFG_GLPI']['notifications_mailing'] = 0; }),
    'notification du code inactive'        => $refused('contact@example.org', '', static function () use ($N): void { $N::$active = false; }),
    'clés non écrites (le lien est retiré)' => $refused('contact@example.org', '', static function (): void { $GLOBALS['DB']->cut_at = 4; }),
];
$check('créations refusées avec une raison, rien d\'écrit', array_filter($cases, static fn(array $got) => $got !== [false, true, 0]), []);
// Une par ligne, elles tiennent ; jointes par « , » comme dans le fichier, une adresse d'un caractère de plus dépasse.
$many = static fn(int $count, string $last): string => implode("\r\n", [...array_fill(0, $count, '1.2.3.4'), $last]);
$long = [strlen(str_replace("\r\n", ', ', $many(388, '1.2.3.10'))), strlen(str_replace("\r\n", ', ', $many(388, '10.2.3.10')))];
fake_install_reset();
$check('adresses : 3 500 caractères une fois jointes, pas un de plus', [
    $long, $L::createFor($entity(), 'contact@example.org', $many(388, '1.2.3.10'))['ok'], $L::createFor($entity(), 'contact@example.org', $many(388, '10.2.3.10'))['ok'],
], [[3500, 3501], true, false]);
fake_install_reset();
$D::$blocked = ['macos'];
$check('un seul système prêt suffit', $L::createFor($entity(), 'contact@example.org', '')['ok'], true);

// ── Écran du technicien ───────────────────────────────────────────────────────
fake_install_reset();
$check('aucun lien : rien d\'affiché', $L::getListHtml($entity()), '');
$token = $create();
$html  = $L::getListHtml($entity());
$check('lien créé : adresse complète, « Copier », « Préparer un mail », « Annuler »', array_filter([$token, 'Copier le lien', 'mailto:contact@example.org', "name='cancel'", 'En attente'], static fn(string $part) => !str_contains($html, $part)), []);
unset($_SESSION[$L::SESSION_KEY]);
$html = $L::getListHtml($entity());
$check('autre session : l\'état et « Annuler », plus le lien', [str_contains($html, "name='cancel'"), str_contains($html, 'Copier le lien'), str_contains($html, 'mailto:')], [true, false, false]);
$states = [
    'Téléchargé le 2026-12-22 10:00:00' => ['date_download' => '2026-12-22 10:00:00'],
    'Expiré le'                         => ['expires_at' => time() - 1],
    'Installé sur PC-&lt;ACCUEIL&gt;'   => ['date_installed' => '2026-12-22 10:00:00', 'computer' => 'PC-<ACCUEIL>'],
    'Annulé le 2026-12-22 11:00:00'     => ['date_cancel' => '2026-12-22 11:00:00'],
];
foreach ($states as $label => $fields) {
    fake_set($LINKS, $fields);
    $states[$label] = str_contains($L::getListHtml($entity()), $label);
}
$check('états de la liste', array_unique(array_values($states)), [true]);
fake_set($LINKS, ['date_cancel' => null, 'date_installed' => null, 'expires_at' => time() + 60, 'tag' => 'ANCIEN']);
$check('TAG changé : à refaire, encore annulable', [str_contains($L::getListHtml($entity()), 'À refaire'), str_contains($L::getListHtml($entity()), "name='cancel'")], [true, true]);
$button = $L::getShareButton(5, true);
$N::$active = false;
$check('bouton : ouvert, ou grisé avec la raison', [str_contains($button, "name='email'"), str_contains($L::getShareButton(5, true), 'disabled') && str_contains($L::getShareButton(5, true), 'notification'), str_contains($L::getShareButton(5, false), 'disabled')], [true, true, true]);

$mailto = $L::getMailto('contact@example.org', $L::getURL($token), 'Maison « Médicale » & Cie', 1000);
parse_str((string) parse_url($mailto, PHP_URL_QUERY), $parts);
$check('mail préparé : le lien en tête, retours à la ligne et accents encodés, jamais de « + »', [str_starts_with($parts['body'], $L::getURL($token) . "\r\n"), str_contains($parts['body'], 'Maison « Médicale » & Cie'), str_contains($mailto, '+')], [true, true, false]);
$check('mail préparé : borné, même avec un nom ou une adresse très longs', array_filter([
    strlen($L::getMailto('contact@example.org', $L::getURL($token), str_repeat('é', 300), 1000)),
    strlen($L::getMailto(str_repeat('a', 60) . '@example.org', 'https://' . str_repeat('glpi.', 40) . 'test/?t=' . $token, str_repeat('é', 300), 1000)),
], static fn(int $length) => $length > $L::MAILTO_MAX), []);

// ── Page du client : états et contenu ─────────────────────────────────────────
fake_install_reset();
$token = $create('192.0.2.20');
$html  = $open($token);
$check('page ouverte : client, fin, adresse masquée, un bouton', [
    str_contains($html, 'CABINETDEMO</p>'), str_contains($html, date('d/m/Y', $link('expires_at'))), str_contains($html, 'c•••••t@example.org'), substr_count($html, '<button'),
], [true, true, true, 1]);
$check('page ouverte : ni arborescence, ni adresse mail, ni adresse d\'imprimante, ni script', array_filter(['Racine', 'Clients', 'contact@example.org', '192.0.2.20', '<script'], static fn(string $part) => str_contains($html, $part)), []);
$before = json_encode($DB->tables);
for ($i = 0; $i < 5; $i++) {
    $open($token);
}
$L::respond($token, false, ['do' => 'code']);
$check('ouvrir la page (robots des messageries) : aucun effet, aucun mail', [json_encode($DB->tables) === $before, $N::$sent], [true, []]);
$check('lien inconnu ou tronqué : 404', [$L::respond(str_repeat('b', 48), false, [])['status'], $L::respond(substr($token, 0, 20), false, [])['status'], $L::respond('', true, ['do' => 'code'])['status']], [404, 404, 404]);
fake_set('glpi_entities', ['name' => '<b>"Client" l\'été</b>'], ['id' => 5]);
$check('nom du client échappé', [str_contains($open($token), '&lt;b&gt;&quot;Client&quot; l&#039;été&lt;/b&gt;'), str_contains($open($token), '<b>')], [true, false]);
foreach (['Android 14; Mobile', 'iPhone; CPU iPhone OS 18', 'iPad; CPU OS 18'] as $agent) {
    $_SERVER['HTTP_USER_AGENT'] = "Mozilla/5.0 ($agent) Safari/537.36";
    $mobile[] = [str_contains($open($token), '<button'), str_contains($open($token), 'Ouvrez ce lien sur le PC')];
}
unset($_SERVER['HTTP_USER_AGENT']);
$check('téléphone ou tablette : pas de bouton', array_unique($mobile, SORT_REGULAR), [[false, true]]);
$views = [];
foreach ([
    'annulé'                  => ['date_cancel' => '2026-12-22 10:00:00'],
    'a été faite le 22/12/2026 à 10:00' => ['date_cancel' => null, 'date_installed' => '2026-12-22 10:00:00'],
    'a expiré le 20/12/2026 à 09:05'    => ['date_installed' => null, 'expires_at' => strtotime('2026-12-20 09:05:00')],
    'plus à jour'             => ['expires_at' => time() + 60, 'tag' => 'ANCIEN'],
] as $text => $fields) {
    fake_set($LINKS, $fields);
    $html    = $post($token, ['do' => 'code'])['html'];
    $views[] = [str_contains(html_entity_decode($html, ENT_QUOTES), $text), str_contains($html, '<button')];
}
$check('annulé, installé, expiré, TAG changé : la raison, aucun bouton, aucun mail', [array_unique($views, SORT_REGULAR), $N::$sent], [[[true, false]], []]);
fake_set($LINKS, ['tag' => 'cabinetdemo']);
$check('seule la casse du TAG a changé : le lien sert toujours', str_contains(html_entity_decode($open($token), ENT_QUOTES), 'n\'est plus à jour'), false);
fake_set($LINKS, ['tag' => 'CABINETDEMO']);
$D::$blocked = ['windows', 'linux', 'macos'];
$check('déploiement bloqué : plus à jour', str_contains(html_entity_decode($open($token), ENT_QUOTES), 'n\'est plus à jour'), true);

// Sonde de l'entité déplacée depuis : le lien et son fichier déjà téléchargé ne servent plus, le journal le dit.
fake_install_reset();
$token = $create('192.0.2.20');
fake_set($LINKS, ['downloads' => 1]);
fake_departure(5, 9, 'CABINETDEMO', time());
fake_set('glpi_entities', ['tag' => ''], ['id' => 5]);
$html = html_entity_decode($open($token), ENT_QUOTES);
$check('lien d\'avant un déplacement : page et fichier refusés, une ligne au journal, sans la clé', [
    str_contains($html, 'n\'est plus à jour'), str_contains($html, '<button'), $T::status($L::deriveKey($token, 'pull', 'windows'), 'PC-ACCUEIL', 'windows', '1.20'),
    count(preg_grep('/^info installlink Lien d\'installation 1 ouvert, rien n\'est rendu/', PluginPrintgestionLogger::$lines)), str_contains(implode(PluginPrintgestionLogger::$lines), $token),
], [true, false, 'PGCLE REFAIRE', 1, false]);

// ── Code par mail ─────────────────────────────────────────────────────────────
fake_install_reset();
$token = $create();
$html  = $post($token, ['do' => 'code'])['html'];
$check('code envoyé à l\'adresse du lien, 6 chiffres, champ de saisie montré', [
    $N::$sent[0]['event'], $N::$sent[0]['recipients'][0]['email'], preg_match('/^\d{6}$/', $code()), str_contains($html, "autocomplete='one-time-code'"), $link('codes_sent'),
], ['installlink_code', 'contact@example.org', 1, true, 1]);
$check('le code : ni dans la page, ni en base, ni dans l\'historique', array_filter([$html, json_encode($DB->tables[$LINKS]), implode(Log::$lines)], static fn(string $text) => str_contains($text, $code())), []);
$check('quinze minutes', $link('code_expires') - $link('code_last'), 900);
$check('rouvrir la page : le champ de saisie est toujours là', str_contains($open($token), "name='code'"), true);
$html = $post($token, ['do' => 'code'])['html'];
$check('second envoi trop tôt : refusé, le premier code reste bon', [count($N::$sent), str_contains($html, 'attendez'), $unlock($post($token, ['do' => 'verify', 'code' => ' ' . substr($code(), 0, 3) . ' ' . substr($code(), 3)])['html']) !== ''], [1, true, true]);

fake_install_reset();
$token = $create();
$post($token, ['do' => 'code']);
$first = $code();
$wrong = static fn(): string => sprintf('%06d', ((int) $code() + 1) % 1000000);
$check('saisie qui n\'est pas un code : aucun essai compté', [str_contains($post($token, ['do' => 'verify', 'code' => '12ab'])['html'], '6 chiffres'), str_contains($post($token, ['do' => 'verify', 'code' => ['1']])['html'], '6 chiffres'), $link('code_tries')], [true, true, 0]);
$left = [];
for ($i = 0; $i < 5; $i++) {
    $html   = $post($token, ['do' => 'verify', 'code' => $wrong()])['html'];
    $left[] = preg_match('/Il reste (\d)/', $html, $m) === 1 ? (int) $m[1] : (str_contains($html, 'Trop d&#039;essais') ? 0 : -1);
}
$check('cinq codes faux : essais restants dits, puis trop d\'essais', $left, [4, 3, 2, 1, 0]);
$check('après cinq essais, même le bon code est refusé', $unlock($post($token, ['do' => 'verify', 'code' => $first])['html']), '');
$wait();
$post($token, ['do' => 'code']);
$check('nouveau code : l\'ancien ne vaut plus rien, les essais repartent', [
    $code() === $first ? '' : $unlock($post($token, ['do' => 'verify', 'code' => $first])['html']), $unlock($post($token, ['do' => 'verify', 'code' => $code()])['html']) !== '',
], ['', true]);

// Double-clic sur « Valider », ou page rechargée : le navigateur ne montre que la dernière réponse, qui doit débloquer.
fake_install_reset();
$token = $create();
$post($token, ['do' => 'code']);
$verify = static fn(string $typed): string => $unlock($post($token, ['do' => 'verify', 'code' => $typed])['html']);
$file   = static fn(string $key): bool => isset($post($token, ['do' => 'file', 'os' => 'windows', 'unlock' => $key])['file']);
$verify($code());
$check('double-clic sur « Valider » : la seconde réponse débloque le fichier', $file($verify($code())), true);
$last = '';
// La seconde demande passe entre l'essai compté et le déblocage de la première.
$DB->race = static function () use ($verify, $code, &$last): void {
    $GLOBALS['DB']->race = static function () use ($verify, $code, &$last): void { $last = $verify($code()); };
};
$verify($code());
$check('les deux au même moment : la dernière garde son déblocage', [$last !== '', $file($last)], [true, true]);
$check('un code accepté ne rend pas d\'essais : cinq en tout, bons ou faux', [$link('code_tries'), $verify($wrong()), $verify($code())], [4, '', '']);

fake_install_reset();
$token = $create();
$post($token, ['do' => 'code']);
fake_set($LINKS, ['code_expires' => time()]);
$check('code de plus de quinze minutes : refusé', [$unlock($post($token, ['do' => 'verify', 'code' => $code()])['html']), str_contains($open($token), "name='code'")], ['', false]);
for ($i = 0; $i < 12; $i++) {
    $wait();
    $html = $post($token, ['do' => 'code'])['html'];
}
$check('dix codes par lien, pas un de plus', [count($N::$sent), str_contains($html, 'Trop de codes')], [10, true]);

fake_install_reset();
$token     = $create();
$N::$works = false;
$html      = $post($token, ['do' => 'code'])['html'];
$check('mail non parti : dit, code annulé', [str_contains($html, 'pas parti'), $link('code_hash'), str_contains($html, "name='code'")], [true, null, false]);
$N::$works = true;
$check('une nouvelle demande est possible tout de suite, l\'envoi raté n\'est pas compté', [str_contains($post($token, ['do' => 'code'])['html'], "name='code'"), $link('codes_sent')], [true, 1]);
fake_install_reset();
$token     = $create();
$N::$works = false;
for ($i = 0; $i < 15; $i++) {
    $post($token, ['do' => 'code']);
}
$N::$works = true;
$check('mail en panne pendant quinze demandes : les dix codes du lien sont intacts', [$link('codes_sent'), str_contains($post($token, ['do' => 'code'])['html'], "name='code'"), $link('codes_sent')], [0, true, 1]);

// Demandes au même moment : un seul mail, un seul essai par valeur du compteur.
fake_install_reset();
$token    = $create();
$DB->race = static fn() => fake_set(SchemaDB::LINKS, ['codes_sent' => 1, 'code_last' => time()]);
$post($token, ['do' => 'code']);
$check('deux demandes de code au même moment : la seconde n\'envoie rien', count($N::$sent), 0);
$wait();
$post($token, ['do' => 'code']);
$DB->race = static fn() => fake_set(SchemaDB::LINKS, ['code_tries' => 5]);
$check('essais au même moment : le cinquième pris par un autre, le bon code arrive trop tard', $unlock($post($token, ['do' => 'verify', 'code' => $code()])['html']), '');

// ── Fichier ───────────────────────────────────────────────────────────────────
fake_install_reset();
[$token, $key] = $unlocked('192.0.2.20');
$other = str_repeat('c', 48);
$check('jamais de fichier sans déblocage', [
    $post($token, ['do' => 'file', 'os' => 'windows'])['file'] ?? null, $post($token, ['do' => 'file', 'os' => 'windows', 'unlock' => $other])['file'] ?? null,
    $L::respond($token, false, ['do' => 'file', 'os' => 'windows', 'unlock' => $key])['file'] ?? null, $D::$built,
], [null, null, null, []]);
$check('liste blanche : ni retrait, ni archive, ni autre chose', array_filter(['windows-retrait', 'linux-targz', 'WINDOWS', '', 'macos '], static fn(string $os) => isset($post($token, ['do' => 'file', 'os' => $os, 'unlock' => $key])['file'])), []);
$file = $post($token, ['do' => 'file', 'os' => 'windows', 'unlock' => $key])['file'] ?? null;
$check('fichier rendu, avec les clés dérivées du lien, sa fin et ses adresses', [$file['content'] ?? null, $D::$built[0]], ['fichier windows', ['windows', [
    'expires' => $link('expires_at'), 'ips' => '192.0.2.20', 'pull' => $L::deriveKey($token, 'pull', 'windows'), 'report' => $L::deriveKey($token, 'report', 'windows'), 'enroll' => $L::deriveKey($token, 'enroll', 'windows'),
]]]);
$check('premier téléchargement daté et tracé, les suivants comptés', [isset($post($token, ['do' => 'file', 'os' => 'linux', 'unlock' => $key])['file']), $link('downloads'), $link('platform'), $link('date_download') !== null, count(Log::$lines)], [true, 2, 'linux', true, 2]);
fake_set($LINKS, ['downloads' => 29]);
$built = count($D::$built);
$check('trente fichiers au plus, rien n\'est fabriqué ensuite', [isset($post($token, ['do' => 'file', 'os' => 'windows', 'unlock' => $key])['file']), isset($post($token, ['do' => 'file', 'os' => 'windows', 'unlock' => $key])['file']), count($D::$built) - $built], [true, false, 1]);
$D::$blocked = ['macos'];
fake_set($LINKS, ['downloads' => 1]);
$check('système non prêt, demandé quand même : rien rendu', isset($post($token, ['do' => 'file', 'os' => 'macos', 'unlock' => $key])['file']), false);
$D::$blocked = [];
fake_set($LINKS, ['downloads' => 1, 'unlock_expires' => time()]);
$check('une heure après le code : à redemander', [isset($post($token, ['do' => 'file', 'os' => 'windows', 'unlock' => $key])['file']), str_contains($post($token, ['do' => 'file', 'os' => 'windows', 'unlock' => $key])['html'], 'nouveau code')], [false, true]);
fake_set($LINKS, ['unlock_expires' => time() + 60]);
fake_set('glpi_entities', ['tag' => 'CABINETDEMO-2'], ['id' => 5]);
$check('TAG changé entre le code et le téléchargement : rien rendu', isset($post($token, ['do' => 'file', 'os' => 'windows', 'unlock' => $key])['file']), false);

// ── Page débloquée ────────────────────────────────────────────────────────────
fake_install_reset();
$token = $create();
$steps = [];
foreach (['Edg' => 'Chrome/140 Safari/537.36 Edg/140', 'Chrome' => 'Chrome/140 Safari/537.36', 'Mac' => '(Macintosh; Intel Mac OS X) Safari/605'] as $name => $agent) {
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 ' . $agent;
    $wait();
    $post($token, ['do' => 'code']);
    $steps[$name] = str_replace("\u{A0}", ' ', html_entity_decode($post($token, ['do' => 'verify', 'code' => $code()])['html'], ENT_QUOTES));
}
unset($_SERVER['HTTP_USER_AGENT']);
$check('étapes du navigateur et du système détectés', [str_contains($steps['Edg'], 'Conserver quand même'), str_contains($steps['Chrome'], 'Chrome peut retenir'), strpos($steps['Mac'], 'Télécharger pour macOS') < strpos($steps['Mac'], 'Télécharger pour Windows'), str_contains($steps['Mac'], 'sudo sh')], [true, true, true, true]);
$check('étapes de Windows : les boutons de la fenêtre, dans leur ordre', preg_match('/« Suivant ».+« Installer »/u', $steps['Edg']), 1);
$check('« Windows bloque le fichier ? » : replié, jamais « désactivez »', [str_contains($steps['Edg'], '<details><summary>Windows bloque'), preg_match('/désactiv/iu', $steps['Edg']), str_contains($steps['Mac'], 'Windows bloque')], [true, 0, false]);
$D::$blocked = ['windows'];
$wait();
$post($token, ['do' => 'code']);
$html = $post($token, ['do' => 'verify', 'code' => $code()])['html'];
$check('système non prêt : pas de bouton pour lui, les autres repliés', [str_contains($html, 'Télécharger pour Windows'), substr_count($html, '<button')], [false, 2]);

// ── Le fichier du lien, sur le PC ─────────────────────────────────────────────
fake_install_reset();
$token  = $create('192.0.2.20');
$pull   = $L::deriveKey($token, 'pull', 'windows');
$report = $L::deriveKey($token, 'report', 'windows');
$enroll = $L::deriveKey($token, 'enroll', 'windows');
$check('lien connu mais aucun code vérifié : ses clés calculées n\'ouvrent rien', [
    $T::status($pull, 'PC-INTRUS', 'windows', '1.20'), $T::consume($pull, 'pull', 'PC-INTRUS'), $T::consume($report, 'report', 'PC-INTRUS'), $T::peek($enroll, 'enroll'),
    array_filter(array_column($DB->tables[SchemaDB::KEYS], 'computer')), $link('date_installed'),
], ['PGCLE INCONNUE', null, null, null, [], null]);
fake_set($LINKS, ['downloads' => 1]);
$check('un fichier rendu : la clé d\'enregistrement vaut aussi', $T::peek($enroll, 'enroll')['entities_id'] ?? null, 5);
$check('ouverture : OK, sans version figée', [$T::status($pull, 'PC-ACCUEIL', 'windows', '1.20'), $T::status($pull, 'PC-ACCUEIL', 'windows', '1.19')], ['PGCLE OK', 'PGCLE REFAIRE']);
$D::$version = '1.21';
$check('version de l\'agent changée : le fichier retéléchargé marche, l\'ancien est à refaire', [$T::status($pull, 'PC-ACCUEIL', 'windows', '1.21'), $T::status($pull, 'PC-ACCUEIL', 'windows', '1.20')], ['PGCLE OK', 'PGCLE REFAIRE']);
$check('trois systèmes, un seul PC', [$T::consume($pull, 'pull', 'PC-ACCUEIL') !== null, $T::consume($L::deriveKey($token, 'pull', 'linux'), 'pull', 'PC-LINUX'), $T::status($L::deriveKey($token, 'pull', 'linux'), 'PC-LINUX', 'linux', '1.21')], [true, null, 'PGCLE AUTRE']);
$check('compte rendu : les adresses du lien, le lien installé et le PC noté', [$T::consume($report, 'report', 'PC-ACCUEIL')['ips'] ?? null, $link('computer'), $link('date_installed') !== null, str_contains((string) end(Log::$lines), 'PC-ACCUEIL')], ['192.0.2.20', 'PC-ACCUEIL', true, true]);
$check('installé : la page le dit, plus aucun fichier en cours, plus rien à annuler', [str_contains($open($token), 'a été faite'), $T::countActive(5), $L::cancel(1)['ok']], [true, 0, false]);

// ── Annulation ────────────────────────────────────────────────────────────────
fake_install_reset();
[$token, $key] = $unlocked();
$post($token, ['do' => 'file', 'os' => 'windows', 'unlock' => $key]);
$pull   = $L::deriveKey($token, 'pull', 'windows');
$cancel = $L::cancel(1);
$check('annulé : la page, les fichiers déjà téléchargés et le déblocage ne valent plus rien', [
    $cancel['ok'], $cancel['entities_id'], $T::status($pull, 'PC-ACCUEIL', 'windows', '1.20'), isset($post($token, ['do' => 'file', 'os' => 'windows', 'unlock' => $key])['file']),
    $link('users_id_cancel'), isset($_SESSION[$L::SESSION_KEY][1]), $L::cancel(1)['ok'],
], [true, 5, 'PGCLE ANNULEE', false, 7, false, false]);
fake_install_reset();
$create();
fake_set($LINKS, ['entities_id' => 99]);
$check('lien d\'une entité hors de portée, ou inconnu : refusé sans rien changer', [$L::cancel(1)['entities_id'], $L::cancel(42)['entities_id'], $link('date_cancel')], [null, null, null]);

// ── La page elle-même ─────────────────────────────────────────────────────────
fake_install_reset();
[$token, $key] = $unlocked();
$page = fake_page('installlink.php', ['t' => $token]);
$check('en-têtes : ni cache, ni moteur de recherche, ni clé envoyée ailleurs', [$page->status, $page->headers['Cache-Control'], $page->headers['X-Robots-Tag'], $page->headers['Referrer-Policy'], $page->headers['Content-Type']], [200, 'private, no-store', 'noindex, nofollow', 'same-origin', 'text/html; charset=UTF-8']);
$page = fake_page('installlink.php', ['t' => $token], ['do' => 'file', 'os' => 'macos', 'unlock' => $key], 'POST');
$check('fichier rendu en pièce jointe', [$page->content, $page->headers['Content-Disposition'], $page->headers['Cache-Control']], ['fichier macos', 'attachment; filename="installer-macos"', 'private, no-store']);
$DB->cut_at = $DB->writes + 1;
$wait();
$page = fake_page('installlink.php', ['t' => $token], ['do' => 'code'], 'POST');
$check('erreur du serveur : une phrase, le détail au journal', [$page->status, str_contains($page->content, 'Réessayez dans quelques minutes'), count(PluginPrintgestionLogger::$errors)], [503, true, 1]);
$check('lien inconnu : 404 avec la page du plugin', [fake_page('installlink.php', ['t' => ['x']])->status, fake_page('installlink.php', [])->status], [404, 404]);

fake_set($LINKS, ['expires_at' => time() - 91 * 86400]);
$check('purge du lien fini depuis plus de 90 jours', [$L::purge(), $DB->tables[$LINKS]], [1, []]);

echo $FAILURES === 0 ? "Tout est bon.\n" : "$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
