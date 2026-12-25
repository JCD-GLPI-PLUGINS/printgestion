<?php
/**
 * Règles sans base de données de la beta5, sans GLPI :
 *   - envoi programmé des compteurs (PluginPrintgestionBillingschedule) : période d'un envoi, trimestre civil reconnu,
 *     date de l'envoi suivant (rattrapage, fin de mois), adresses saisies, identifiants, nom du fichier ;
 *   - relevé demandé au client (PluginPrintgestionReadingrequest) : forme et empreinte de la clé, quand écrire ;
 *   - raccordement sans saisie (PluginPrintgestionRaccordement) : réseau retenu pour le PC d'une sonde.
 *
 * Usage : php test_schedule.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('MINUTE_TIMESTAMP', 60);
define('HOUR_TIMESTAMP', 3600);
define('DAY_TIMESTAMP', 86400);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
class Html { static function convDate($d) { return implode('/', array_reverse(explode('-', (string) $d))); } }
class CommonDBTM {}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/period.class.php';
require $inc . '/billingschedule.class.php';
require $inc . '/readingrequest.class.php';
require $inc . '/raccordement.class.php';
require $inc . '/userpref.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};

// ── Envoi programmé des compteurs ────────────────────────────────────────────────────────────────
$S = 'PluginPrintgestionBillingschedule';
$check('envoi mensuel du 1er décembre : novembre entier', $S::periodFor(1, '2026-12-01'), ['start' => '2026-11-01', 'end' => '2026-11-30']);
$check('le jour de l\'envoi ne change pas la période (le 15 : toujours novembre)', $S::periodFor(1, '2026-12-15'), ['start' => '2026-11-01', 'end' => '2026-11-30']);
$check('tous les 3 mois, le 1er janvier : le quatrième trimestre', $S::periodFor(3, '2027-01-01'), ['start' => '2026-10-01', 'end' => '2026-12-31']);
$check('tous les 3 mois, le 5 décembre : septembre à novembre', $S::periodFor(3, '2026-12-05'), ['start' => '2026-09-01', 'end' => '2026-11-30']);
$check('tous les ans, en janvier : l\'année d\'avant', $S::periodFor(12, '2027-01-10'), ['start' => '2026-01-01', 'end' => '2026-12-31']);
$check('passage d\'année et février', [$S::periodFor(1, '2027-01-01'), $S::periodFor(1, '2026-03-31')], [
    ['start' => '2026-12-01', 'end' => '2026-12-31'], ['start' => '2026-02-01', 'end' => '2026-02-28'],
]);
$check('imprimantes d\'un rapport : une seule fois celle qui a deux lignes', [$S::countPrinters([['printers_id' => 5], ['printers_id' => '5'], ['printers_id' => 6]]), $S::countPrinters([])], [2, 0]);
$check('cadence inconnue : un mois', [$S::normalizeMonths(7), $S::normalizeMonths('3'), $S::periodFor(7, '2026-12-01')], [1, 3, ['start' => '2026-11-01', 'end' => '2026-11-30']]);
$check('trimestre civil reconnu, et lui seul', [
    $S::periodKey('2026-10-01', '2026-12-31'), $S::periodKey('2026-01-01', '2026-03-31'),
    $S::periodKey('2026-09-01', '2026-11-30'), $S::periodKey('2026-10-01', '2026-10-31'),
], ['q2026-4', 'q2026-1', 'custom', 'custom']);
$check('libellé de la période d\'un trimestre', PluginPrintgestionPeriod::exportLabel($S::periodKey('2026-07-01', '2026-09-30'), '2026-07-01', '2026-09-30'), 'Période du 01/07/2026 au 30/09/2026 (T3 2026)');
$check('envoi suivant : un mois plus tard', $S::nextDate('2026-12-01', 1, '2026-12-01'), '2027-01-01');
$check('envoi suivant : le 31 ramené à la fin de février', $S::nextDate('2026-01-31', 1, '2026-01-31'), '2026-02-28');
$check('envoi resté en attente quatre mois : une seule date, après aujourd\'hui', $S::nextDate('2026-08-01', 1, '2026-12-03'), '2027-01-01');
$check('envoi suivant : trimestre et année', [$S::nextDate('2026-10-01', 3, '2026-10-01'), $S::nextDate('2026-12-15', 12, '2026-12-15')], ['2027-01-01', '2027-12-15']);
$check('envoi suivant toujours après aujourd\'hui, même parti en avance', $S::nextDate('2026-12-01', 1, '2026-11-20'), '2027-01-01');
$check('envoi suivant : le 31 gardé d\'un mois à l\'autre (31/01 → 31/03 après février)', $S::nextDate('2026-01-31', 1, '2026-03-01'), '2026-03-31');
// Jour de la série gardé en base : après le 28/02 enregistré, le passage suivant revient au 31 (pas au 28).
$check('série du 31 : après le 28/02 enregistré, le 31/03', [$S::nextDate('2026-02-28', 1, '2026-02-28', 31), $S::missedDates('2026-02-28', 1, '2026-04-02', 12, 31)],
    ['2026-03-31', ['2026-02-28', '2026-03-31']]);
$check('jour de la série : colonne, sinon la date prévue', [$S::anchorDay(['anchor_day' => 31, 'date_next' => '2026-02-28']), $S::anchorDay(['anchor_day' => 0, 'date_next' => '2026-02-28']),
    $S::anchorDay(['date_next' => '2026-05-15'])], [31, 28, 15]);
// Rattrapage : chaque échéance manquée envoie sa propre période.
$check('tâche arrêtée trois mois : octobre, novembre et décembre, du plus ancien au plus récent', array_map(
    static fn(string $d) => $S::periodFor(1, $d)['start'],
    $S::missedDates('2026-11-01', 1, '2027-01-05', 12)
), ['2026-10-01', '2026-11-01', '2026-12-01']);
$check('rattrapage borné par passage', count($S::missedDates('2024-01-01', 1, '2027-01-05', 12)), 12);
$check('rien de manqué : seulement l\'échéance du jour ; trimestriel', [$S::missedDates('2027-01-01', 1, '2027-01-01', 12), $S::missedDates('2026-07-01', 3, '2027-01-02', 12)], [
    ['2027-01-01'], ['2026-07-01', '2026-10-01', '2027-01-01'],
]);
$check('rattrapage d\'un envoi du 31 : échéances et dates suivantes gardent le 31 après février', array_map(
    static fn(string $d) => [$d, $S::stepDate($d, 1, 31)],
    $S::missedDates('2026-01-31', 1, '2026-04-02', 12)
), [['2026-01-31', '2026-02-28'], ['2026-02-28', '2026-03-31'], ['2026-03-31', '2026-04-30']]);
$check('une échéance avancée d\'un cran (jour gardé)',[$S::stepDate('2026-01-31', 1), $S::stepDate('2026-02-28', 1, 31), $S::stepDate('2026-11-15', 3)], ['2026-02-28', '2026-03-31', '2027-02-15']);
$check('adresses : séparateurs mêlés, doublon retiré, refusée signalée', $S::parseEmails("a@exemple.fr, c@exemple.fr;  A@EXEMPLE.FR\npas-une-adresse"), [
    'valid' => ['a@exemple.fr', 'c@exemple.fr'], 'invalid' => ['pas-une-adresse'],
]);
$check('adresses : rien de saisi', $S::parseEmails('   '), ['valid' => [], 'invalid' => []]);
$check('identifiants : texte ou tableau, positifs, une fois chacun', [$S::parseIds('3, 5;5 x 0 -2'), $S::parseIds(['7', '7', 'a', 12])], [[3, 5], [7, 12]]);
$check('champ Destinataires : utilisateurs et adresses mêlés, doublons retirés, texte quelconque refusé', $S::splitRecipients(['12', 'achat@exemple.fr', '12', ' 7 ', 'ACHAT@exemple.fr', 'pas une adresse', '', ['x']]), [
    'users' => [12, 7], 'emails' => ['valid' => ['achat@exemple.fr'], 'invalid' => ['pas', 'une', 'adresse']],
]);
$check('champ Destinataires : rien de choisi', $S::splitRecipients(null), ['users' => [], 'emails' => ['valid' => [], 'invalid' => []]]);
$check('nom du fichier : client simple', $S::buildFilename('MAIRIEEXEMPLE', '2026-10-01', '2026-10-31'), 'Compteurs_MAIRIEEXEMPLE_2026-10-01_2026-10-31.xlsx');
$check('nom du fichier : accents, espaces et apostrophes retirés', $S::buildFilename("Mairie d'Exemple — Écoles", '2026-10-01', '2026-10-31'), 'Compteurs_Mairie-d-Exemple-Ecoles_2026-10-01_2026-10-31.xlsx');
$check('nom du fichier : client sans lettre', $S::buildFilename('—', '2026-10-01', '2026-10-31'), 'Compteurs_client_2026-10-01_2026-10-31.xlsx');
$check('résultat à regarder : rien parti, ou un destinataire sans rien ; ni un envoi normal, ni un client sans imprimante', array_map([$S, 'isProblem'], [
    'Non envoyé : échec d\'envoi.', 'Envoyé à 1 destinataire(s) sur 2, pas parti pour a@exemple.fr : 2 imprimante(s).', 'Envoyé à 2 destinataire(s) : 2 imprimante(s).', 'Rien envoyé : aucune imprimante sous contrat à compter.', '',
]), [true, true, false, false, false]);
$row = static fn(string $next, string $last, string $result): array => ['date_next' => $next, 'date_last' => $last . ' 08:00:00', 'last_result' => $result];
$check('manque d\'un passage d\'avant : gardé tant que le retard n\'est pas soldé, pas d\'un mois à l\'autre', [
    $S::unsettled($row('2026-12-03', '2026-12-25', 'Rattrapage de 12 périodes, pas parti pour a@exemple.fr : Octobre 2026.')),
    $S::unsettled($row('2026-12-25', '2026-12-25', 'Non envoyé : 550. Avant : pas parti pour a@exemple.fr : Octobre 2026.')),
    $S::unsettled($row('2027-01-03', '2026-12-03', 'Envoyé à 1 destinataire(s) sur 2, pas parti pour a@exemple.fr : 2 imprimante(s), Novembre 2026.')),
    $S::unsettled($row('2026-12-03', '2026-12-25', 'Non envoyé : 550.')),
    $S::unsettled(['date_next' => '2026-12-03', 'date_last' => null, 'last_result' => null]),
], ['pas parti pour a@exemple.fr : Octobre 2026.', 'pas parti pour a@exemple.fr : Octobre 2026.', '', '', '']);
// « Envoyer maintenant » : la fiche enregistrée seulement, et la dernière période entière de la série.
$saved = ['months' => 1, 'is_active' => 1, 'date_next' => '2027-01-03', 'date_last' => null, 'users' => '4,2', 'emails' => 'a@exemple.fr, b@exemple.fr', 'printers_excluded' => '12,99'];
$posted = ['months' => '1', 'is_active' => '1', 'date_next' => '2027-01-03', 'shown' => '2027-01-03|1|', 'recipients' => ['2', '4', 'B@exemple.fr', 'a@exemple.fr'], 'printers_listed' => '10,11,12', 'printers' => ['10', '11']];
$check('fiche pas touchée : rien à enregistrer, même si l\'envoi a avancé depuis', [$S::hasUnsavedChanges($posted, $saved), $S::hasUnsavedChanges($posted, ['date_next' => '2027-02-03'] + $saved), $S::hasUnsavedChanges(['id' => 3], $saved)], [false, false, false]);
$check('mis en pause par un collègue depuis l\'affichage : rien à enregistrer, c\'est la pause qui est dite', $S::hasUnsavedChanges($posted, ['is_active' => 0] + $saved), false);
$check('cadence, pause, date, destinataire ou imprimante changés à l\'écran : à enregistrer d\'abord', array_map(static fn(array $change): bool => $S::hasUnsavedChanges($change + $posted, $saved), [
    ['months' => '3'], ['is_active' => '0'], ['date_next' => '2027-01-15'], ['recipients' => ['2', '4', 'a@exemple.fr']], ['recipients' => ['2', '4', 'a@exemple.fr', 'c@exemple.fr']],
    ['recipients' => ['2', 'a@exemple.fr', 'b@exemple.fr']], ['printers' => ['10']], ['printers' => ['10', '11', '12']],
]), array_fill(0, 8, true));
$last = static fn(string $next, int $months, string $today): array => array_values($S::periodFor($months, $S::lastReference($next, $months, $today)));
$check('dernière période entière : tous les mois, le mois d\'avant', [$last('2027-01-03', 1, '2026-12-25'), $last('2027-01-03', 1, '2027-01-02'), $last('2027-06-01', 1, '2026-12-25')], [['2026-11-01', '2026-11-30'], ['2026-12-01', '2026-12-31'], ['2026-11-01', '2026-11-30']]);
$check('tous les trois mois ou plus : la période de la série, jamais à cheval sur deux', [$last('2027-01-01', 3, '2026-12-25'), $last('2027-01-15', 3, '2027-01-02'), $last('2027-02-28', 6, '2026-12-25'), $last('2026-03-31', 12, '2026-12-25'), $last('2026-06-01', 2, '2026-12-25')],
    [['2026-07-01', '2026-09-30'], ['2026-10-01', '2026-12-31'], ['2026-02-01', '2026-07-31'], ['2025-03-01', '2026-02-28'], ['2026-10-01', '2026-11-30']]);
$long = $S::joinResults(str_repeat('é', 400), 'Avant : pas parti pour a@exemple.fr : Octobre 2026.');
$check('résultat trop long : la première phrase se raccourcit, le manque reste lisible', [mb_strlen($long), str_ends_with($long, '… Avant : pas parti pour a@exemple.fr : Octobre 2026.'), $S::joinResults('Court.', 'Avant.')], [250, true, 'Court. Avant.']);
$shown = ['date_next' => '2026-12-03', 'is_active' => '1', 'date_last' => null];
$check('état affiché d\'un envoi : change avec sa date, sa pause et chaque passage', array_map([$S, 'shownState'], [$shown, ['is_active' => 0] + $shown, ['date_last' => '2026-12-03 08:00:00'] + $shown]),
    ['2026-12-03|1|', '2026-12-03|0|', '2026-12-03|1|2026-12-03 08:00:00']);
$check('cadences lisibles', [$S::cadenceLabel(1), $S::cadenceLabel(2), $S::cadenceLabel(3), $S::cadenceLabel(12)], ['Tous les mois', 'Tous les 2 mois', 'Tous les 3 mois (trimestre)', 'Tous les ans']);

// ── Relevé demandé au client ─────────────────────────────────────────────────────────────────────
$R     = 'PluginPrintgestionReadingrequest';
$token = bin2hex(random_bytes(24));
$now   = '2026-11-12 09:00:00';
$check('clé : 48 caractères hexadécimaux, rien d\'autre', [$R::isTokenShape($token), $R::isTokenShape('abc'), $R::isTokenShape(substr($token, 1)), $R::isTokenShape(strtoupper($token)), $R::isTokenShape($token . "\n")], [true, false, false, false, false]);
$check('empreinte : 64 caractères, stable, jamais la clé', [strlen($R::hashToken($token)), $R::hashToken($token) === $R::hashToken($token), $R::hashToken($token) === $token], [64, true, false]);
$check('jamais demandé, jamais relevé : on écrit', $R::isDue(null, null, 30, $now), true);
$check('demandé il y a 11 jours : on attend', $R::isDue('2026-11-01 09:00:00', null, 30, $now), false);
$check('demandé il y a plus de 30 jours, toujours rien : nouvelle demande', $R::isDue('2026-10-01 09:00:00', null, 30, $now), true);
$check('relevé saisi par un technicien il y a 7 jours : inutile d\'écrire', [$R::isDue(null, '2026-11-05 00:00:00', 30, $now), $R::isDue('2026-10-01 09:00:00', '2026-11-05 00:00:00', 30, $now)], [false, false]);
$check('demande et relevé tous deux anciens : on écrit', $R::isDue('2026-10-01 09:00:00', '2026-10-05 00:00:00', 30, $now), true);
$check('pile 30 jours : on écrit', $R::isDue('2026-10-13 09:00:00', null, 30, $now), true);
// Jour du mois fixé (le 25) : la demande part à partir du 25, une fois par échéance, même en retard.
$check('jour fixé : pas avant le 25, oui le 25, oui le lundi 27 après un week-end', [
    $R::isDueOnDay('2026-10-25 09:00:00', null, 30, 25, '2026-11-24 09:00:00'),
    $R::isDueOnDay('2026-10-25 09:00:00', null, 30, 25, '2026-11-25 09:00:00'),
    $R::isDueOnDay('2026-10-27 09:00:00', null, 30, 25, '2026-11-27 09:00:00'),
], [false, true, true]);
$check('jour fixé : une seule demande par échéance, relevé récent = inutile', [
    $R::isDueOnDay('2026-11-25 09:00:00', null, 30, 25, '2026-11-26 09:00:00'),
    $R::isDueOnDay('2026-10-25 09:00:00', '2026-11-20 00:00:00', 30, 25, '2026-11-25 09:00:00'),
], [false, false]);
$check('jour fixé, le 2 du mois : l\'échéance du 25 d\'avant est encore à servir', $R::isDueOnDay('2026-09-25 09:00:00', null, 30, 25, '2026-11-02 09:00:00'), true);
$check('jour fixé, tous les 90 jours : le 25, un trimestre sur trois mois', [
    $R::isDueOnDay('2026-08-25 09:00:00', null, 90, 25, '2026-10-25 09:00:00'),
    $R::isDueOnDay('2026-08-25 09:00:00', null, 90, 25, '2026-11-25 09:00:00'),
], [false, true]);
$check('jour 0 : la règle d\'avant', $R::isDueOnDay('2026-10-01 09:00:00', null, 30, 0, $now), $R::isDue('2026-10-01 09:00:00', null, 30, $now));
$check('contact d\'un mail : mêmes adresses, même clé (casse et ordre ignorés)', [
    $R::recipientsKey([['email' => 'B@exemple.fr'], ['email' => 'a@exemple.fr']]),
    $R::recipientsKey([['email' => 'a@exemple.fr'], ['email' => 'b@exemple.fr'], ['email' => '']]),
], ['a@exemple.fr;b@exemple.fr', 'a@exemple.fr;b@exemple.fr']);
$CFG_GLPI = ['url_base' => 'https://glpi.exemple.fr/'];
$check('adresse de la page de saisie', $R::getURL('abc'), 'https://glpi.exemple.fr/plugins/printgestion/front/clientreading.php?t=abc');

// ── Raccordement sans saisie ─────────────────────────────────────────────────────────────────────
$N = 'PluginPrintgestionRaccordement';
$check('une carte, une adresse privée : son /24', $N::pickSubnet([['ip' => '192.168.1.37', 'port' => 'Ethernet']]), '192.168.1.0/24');
$check('adresse publique seule : rien (jamais un réseau public balayé)', $N::pickSubnet([['ip' => '81.2.3.4', 'port' => 'Ethernet']]), '');
$check('adresse automatique 169.254 écartée, la privée retenue', $N::pickSubnet([['ip' => '169.254.3.4', 'port' => 'Ethernet 2'], ['ip' => '10.0.5.9', 'port' => 'Ethernet']]), '10.0.5.0/24');
$check('carte virtuelle avant la vraie : la vraie l\'emporte', $N::pickSubnet([['ip' => '172.22.48.1', 'port' => 'vEthernet (Default Switch)'], ['ip' => '192.168.10.25', 'port' => 'Wi-Fi']]), '192.168.10.0/24');
$check('seulement une carte virtuelle : elle, faute de mieux', $N::pickSubnet([['ip' => '172.22.48.1', 'port' => 'vEthernet (Default Switch)']]), '172.22.48.0/24');
$check('172.32 n\'est pas privé, 172.16 et 172.31 le sont', [$N::pickSubnet([['ip' => '172.32.0.5', 'port' => 'eth0']]), $N::pickSubnet([['ip' => '172.16.0.5', 'port' => 'eth0']]), $N::pickSubnet([['ip' => '172.31.9.5', 'port' => 'eth0']])], ['', '172.16.0.0/24', '172.31.9.0/24']);
$check('deux cartes réelles : la première', $N::pickSubnet([['ip' => '192.168.1.37', 'port' => 'Ethernet'], ['ip' => '192.168.50.2', 'port' => 'Wi-Fi']]), '192.168.1.0/24');
$check('IPv6, texte vide et adresse fausse ignorés', $N::pickSubnet([['ip' => 'fe80::1', 'port' => 'Ethernet'], ['ip' => '', 'port' => ''], ['ip' => '300.1.1.1', 'port' => 'x'], []]), '');
$check('le réseau retenu donne bien 254 adresses à balayer', count($N::parseIps($N::pickSubnet([['ip' => '192.168.1.37', 'port' => 'Ethernet']]))['ips']), 254);

// ── Préférences personnelles (beta6) ──────────────────────────────────────────────────────────────
$U = 'PluginPrintgestionUserpref';
$check('préférences : seuls les éléments proposés sont écrits ; décoché = masqué', $U::fromForm(['show' => ['alerts' => '1', 'demandes' => '0', 'ordertoday' => '1', 'autre' => '1']], ['alerts' => [], 'demandes' => []]), ['hide_alerts' => 0, 'hide_demandes' => 1]);
$check('préférences : case absente du formulaire = masqué, parmi les éléments proposés seulement', $U::fromForm([], ['ordertoday' => []]), ['hide_ordertoday' => 1]);
$check('préférences : rien de proposé, rien d\'écrit', $U::fromForm(['show' => ['alerts' => '1']], []), []);

echo $failures === 0 ? "Tout est bon.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
