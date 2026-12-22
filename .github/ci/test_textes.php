<?php
/**
 * 1.0.4, textes et raccordement, sans GLPI ni base :
 *   - version de GLPI Inventory : bloquante sous la minimale, note « pas encore confirmée » au-dessus de la validée
 *     tant qu'aucun relevé ne l'a confirmée, rien pour une version validée ; confirmée seulement par un relevé de
 *     niveaux d'une tâche Print Gestion fait après sa première détection (base simulée en mémoire) ;
 *   - vérification d'un raccordement : une adresse n'est réécrite que si son résultat change ;
 *   - « Découverte lancée » terminée quand plus rien n'attend la sonde ;
 *   - « Ramener ici » : jamais vers une entité sœur, ni quand un contrat, un lieu ou des cartouches resteraient
 *     derrière, ni sans les droits ; fiches d'avant le raccordement (jamais, sauf la corbeille) et fiches arrivées
 *     depuis ; entité mère à la corbeille : restaurée sur place ;
 *   - ni « Restaurer » ni « Ramener ici » (ni restauration par « Remonter à nouveau ») pour une fiche dont le numéro
 *     de série est porté par une autre fiche hors corbeille : ce serait un doublon ; un numéro générique n'en fait
 *     jamais un ;
 *   - bandeau orange : boutons promis seulement si toutes les fiches les ont, corbeille d'une entité mère à part,
 *     « Déplacer la sonde vers … » jamais quand la sonde perdrait des imprimantes qu'elle relève déjà ;
 *   - ligne « Collecte » : rouge seulement quand rien ne peut remonter, orange avec les nombres sinon.
 *
 * Usage : php test_textes.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('MINUTE_TIMESTAMP', 60);
define('HOUR_TIMESTAMP', 3600);
define('DAY_TIMESTAMP', 86400);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
class Html { static function convDate($d) { return (string) $d; } static function convDateTime($d) { return (string) $d; } }
class Agent { public array $fields = []; }
eval('namespace Glpi\\Inventory; class Conf { public $inventory_frequency = 24; }');
class CommonDBTM {}
class CommonGLPI {}

// Confirmation d'une version de GLPI Inventory : glpi_configs, heure et tables de GLPI Inventory en mémoire.
class Config {
    public static array $values = [];
    static function getConfigurationValue(string $context, string $name) { return self::$values[$context][$name] ?? null; }
    static function setConfigurationValues($context, array $values = []) { self::$values[$context] = $values + (self::$values[$context] ?? []); }
}
class Session { public static string $now = '2026-12-21 10:00:00'; static function getCurrentTime() { return self::$now; } }
class PluginPrintgestionSchema { const CONFIG_CONTEXT = 'plugin:printgestion'; }
class PluginPrintgestionLogger { static function info($channel, $message) {} static function error($channel, $message, $e = null) {} }
class PluginGlpiinventoryTask { static function getTable() { return 'glpi_plugin_glpiinventory_tasks'; } }
class PluginGlpiinventoryTaskjob { static function getTable() { return 'glpi_plugin_glpiinventory_taskjobs'; } }
class PluginGlpiinventoryTaskjobstate { static function getTable() { return 'glpi_plugin_glpiinventory_taskjobstates'; } }
class PluginGlpiinventoryTaskjoblog { const TASK_OK = 2; const TASK_ERROR = 4; static function getTable() { return 'glpi_plugin_glpiinventory_taskjoblogs'; } }
function importArrayFromDB($s) { $a = json_decode((string) $s, true); return is_array($a) ? $a : []; }
function countElementsInTable($table, $where = []) {
    global $DB;
    return count(array_filter($DB->tables[$table] ?? [], static fn(array $r): bool => in_array($r['printers_id'], (array) $where['printers_id'])));
}
/** Base en mémoire : seulement les requêtes de confirmInventoryVersion() (dernier état de job, jobs, journaux joints). */
class VersionDB {
    public array $tables = [];
    public array $requests = [];
    public function request(array $c): ArrayIterator {
        $this->requests[] = $c;
        $from = (string) $c['FROM'];
        if ($from === 'glpi_plugin_glpiinventory_taskjobstates') {
            $ids = array_column($this->tables['states'] ?? [], 'id');
            return new class ($ids === [] ? [] : [['id' => max($ids)]]) extends ArrayIterator { public function current(): mixed { return $this->getArrayCopy()[0] ?? null; } };
        }
        if (str_starts_with($from, 'glpi_plugin_glpiinventory_taskjobs ')) {
            return new ArrayIterator($this->tables['jobs'] ?? []);
        }
        $rows = [];
        foreach ($this->tables['logs'] ?? [] as $l) {
            foreach ($this->tables['states'] ?? [] as $s) {
                if ($s['id'] !== $l['plugin_glpiinventory_taskjobstates_id']) {
                    continue;
                }
                $ok = true;
                foreach ($c['WHERE'] as $key => $value) {
                    [$alias, $field] = explode('.', $key);
                    $actual = ($alias === 's' ? $s : $l)[$field];
                    $ok = $ok && (is_array($value) && in_array($value[0] ?? null, ['>', '>='], true) && count($value) === 2
                        ? ($value[0] === '>' ? $actual > $value[1] : $actual >= $value[1])
                        : (is_array($value) ? in_array($actual, $value, true) : $actual === $value));
                }
                if ($ok) {
                    $rows[$s['items_id']] = ['items_id' => $s['items_id']];
                }
            }
        }
        return new ArrayIterator(array_slice(array_values($rows), 0, (int) ($c['LIMIT'] ?? 1000)));
    }
}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/collectsetup.class.php';
require $inc . '/raccordement.class.php';
require $inc . '/collect.class.php';
require $inc . '/raccordementdetail.class.php';
require $inc . '/printerexclusion.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};

// ── Version de GLPI Inventory ───────────────────────────────────────────────────────────────────
$C = 'PluginPrintgestionCollectsetup';
$check('bornes de la branche GLPI 11 : validée 1.6.12, série suivante 1.7.0', [$C::GLPIINVENTORY_TESTED_VERSION, $C::GLPIINVENTORY_MAX_VERSION], ['1.6.12', '1.7.0']);
$old = $C::checkVersion('1.5.3');
$check('trop ancienne : bloquante, sans note', [count($old['blocking']), $old['unverified']], [1, '']);
$check('version validée : ni blocage ni note', $C::checkVersion('1.6.12'), ['blocking' => [], 'unverified' => '']);
$check('plus ancienne que la validée mais prise en charge : rien', $C::checkVersion('1.6.10'), ['blocking' => [], 'unverified' => '']);
$newer = $C::checkVersion('1.6.13');
$check('plus récente, pas encore confirmée : une note, jamais bloquante', [$newer['blocking'], $newer['unverified'] !== '', str_contains($newer['unverified'], '1.6.13')], [[], true, true]);
$check('plus récente mais confirmée par un relevé : plus rien', $C::checkVersion('1.6.13', ['1.6.12', '1.6.13']), ['blocking' => [], 'unverified' => '']);
$check('la note revient avec la version suivante', $C::checkVersion('1.6.14', ['1.6.12', '1.6.13'])['unverified'] !== '', true);
$check('nouvelle série : dite comme telle', str_contains($C::checkVersion('1.7.0')['unverified'], 'nouvelle série'), true);

// Confirmation : par un relevé de niveaux d'une tâche Print Gestion, fait après la première détection de la version.
$mark = $C::versionMark(null, '1.6.13', '2026-12-21 10:00:00', 900);
$check('repère absent : noté maintenant, après le dernier état de job', $mark, [['version' => '1.6.13', 'date' => '2026-12-21 10:00:00', 'after' => 900], true]);
$check('repère de la même version : gardé, pas réécrit', $C::versionMark(json_encode($mark[0]), '1.6.13', '2026-12-22 09:00:00', 950), [$mark[0], false]);
$check('repère d\'une autre version : remplacé', $C::versionMark(json_encode($mark[0]), '1.6.14', '2026-12-22 09:00:00', 950)[0], ['version' => '1.6.14', 'date' => '2026-12-22 09:00:00', 'after' => 950]);
$check('repère illisible : remplacé', $C::versionMark('{"version":"1.6.13","date":"hier"}', '1.6.13', '2026-12-22 09:00:00', 950)[1], true);
// Vérification d'un raccordement : seules les imprimantes relevées avec succès après la détection prouvent la version.
$found12   = ['result' => 'found', 'itemtype' => 'Printer', 'items_id' => 12, 'items_entities_id' => 3];
$found13   = ['items_id' => 13] + $found12;
$inventory = [
    'done'     => ['Printer::12' => true, 'Printer::13' => false],
    'ok_dates' => ['Printer::12' => '2026-12-20 08:00:00'],
];
$check('« Vérifier de nouveau » : relevé d\'avant la mise à jour, aucune preuve', $C::countVersionProofs([$found12], $inventory, '2026-12-21 10:00:00'), 0);
$check('dernier relevé en erreur malgré des niveaux anciens : aucune preuve', $C::countVersionProofs([$found13], $inventory, '2026-12-01 00:00:00'), 0);
$inventory['ok_dates']['Printer::12'] = '2026-12-21 12:00:00';
$check('relevé réussi après la détection : une preuve', $C::countVersionProofs([$found12, $found13], $inventory, '2026-12-21 10:00:00'), 1);
$check('date de détection inconnue : aucune preuve', $C::countVersionProofs([$found12], $inventory, ''), 0);
$check('ligne pas relevée (niveaux absents) : aucune preuve', $C::countVersionProofs([['result' => 'no_levels'] + $found12], $inventory, '2026-12-21 10:00:00'), 0);

$DB = new VersionDB();
$DB->tables['jobs'] = [
    ['id' => 31, 'plugin_glpiinventory_tasks_id' => 21, 'targets' => '[]', 'actors' => '[{"Agent":"57"}]', 'task_name' => 'Print Gestion · MAIRIEEXEMPLE', 'is_active' => 1],
    ['id' => 32, 'plugin_glpiinventory_tasks_id' => 22, 'targets' => '[]', 'actors' => '[{"Agent":"57"}]', 'task_name' => 'Inventaire réseau du client', 'is_active' => 1],
];
// Avant la mise à jour : état 850, relevé réussi de l'imprimante 12 (qui a des niveaux).
$DB->tables['states'] = [['id' => 850, 'plugin_glpiinventory_taskjobs_id' => 31, 'itemtype' => 'Printer', 'items_id' => 12]];
$DB->tables['logs']   = [['plugin_glpiinventory_taskjobstates_id' => 850, 'state' => 2, 'date' => '2026-12-20 08:00:00']];
$DB->tables['glpi_printers_cartridgeinfos'] = [['printers_id' => 12, 'property' => 'tonerblack', 'value' => '40']];
Config::$values = [];
$check('première détection : notée, rien ne la confirme encore (relevé d\'avant la mise à jour)', [
    $C::confirmInventoryVersion('1.6.13', 'test'),
    json_decode((string) Config::getConfigurationValue('plugin:printgestion', $C::KEY_INVENTORY_SEEN), true),
], [false, ['version' => '1.6.13', 'date' => '2026-12-21 10:00:00', 'after' => 850]]);
// « Vérifier de nouveau » un ancien raccordement : l'ancien relevé ne compte toujours pas.
Session::$now = '2026-12-21 11:00:00';
$check('ancien relevé seulement : pas confirmée', $C::confirmInventoryVersion('1.6.13', 'test'), false);
// Après la mise à jour : tâche d'un autre que Print Gestion, relevé en erreur, imprimante sans niveaux.
$DB->tables['states'][] = ['id' => 901, 'plugin_glpiinventory_taskjobs_id' => 32, 'itemtype' => 'Printer', 'items_id' => 12];
$DB->tables['states'][] = ['id' => 902, 'plugin_glpiinventory_taskjobs_id' => 31, 'itemtype' => 'Printer', 'items_id' => 12];
$DB->tables['states'][] = ['id' => 903, 'plugin_glpiinventory_taskjobs_id' => 31, 'itemtype' => 'Printer', 'items_id' => 14];
$DB->tables['states'][] = ['id' => 904, 'plugin_glpiinventory_taskjobs_id' => 31, 'itemtype' => 'NetworkEquipment', 'items_id' => 12];
$DB->tables['logs'][]   = ['plugin_glpiinventory_taskjobstates_id' => 901, 'state' => 2, 'date' => '2026-12-21 12:00:00'];
$DB->tables['logs'][]   = ['plugin_glpiinventory_taskjobstates_id' => 902, 'state' => 4, 'date' => '2026-12-21 12:00:00'];
$DB->tables['logs'][]   = ['plugin_glpiinventory_taskjobstates_id' => 903, 'state' => 2, 'date' => '2026-12-21 12:00:00'];
$DB->tables['logs'][]   = ['plugin_glpiinventory_taskjobstates_id' => 904, 'state' => 2, 'date' => '2026-12-21 12:00:00'];
$check('autre tâche, relevé en erreur, imprimante sans niveaux, autre équipement : pas confirmée', [
    $C::confirmInventoryVersion('1.6.13', 'test'),
    $C::getValidatedInventoryVersions(),
], [false, ['1.6.12']]);
$last = end($DB->requests);
$check('requête bornée : états de job après le repère, journaux datés après lui, 20 imprimantes au plus', [
    $last['WHERE']['s.id'], $last['WHERE']['l.date'], $last['WHERE']['s.plugin_glpiinventory_taskjobs_id'], $last['LIMIT'],
], [['>', 850], ['>=', '2026-12-21 10:00:00'], [31], 20]);
// Relevé réussi de l'imprimante 12 par la tâche Print Gestion, après la mise à jour : confirmée, une seule fois.
$DB->tables['states'][] = ['id' => 905, 'plugin_glpiinventory_taskjobs_id' => 31, 'itemtype' => 'Printer', 'items_id' => 12];
$DB->tables['logs'][]   = ['plugin_glpiinventory_taskjobstates_id' => 905, 'state' => 2, 'date' => '2026-12-21 12:05:00'];
$check('relevé de niveaux sous la nouvelle version : confirmée, puis plus rien à faire', [
    $C::confirmInventoryVersion('1.6.13', 'test'),
    $C::getValidatedInventoryVersions(),
    $C::checkVersion('1.6.13', $C::getValidatedInventoryVersions())['unverified'],
    $C::confirmInventoryVersion('1.6.13', 'test'),
], [true, ['1.6.12', '1.6.13'], '', false]);
$check('version validée ou plus ancienne : jamais de requête', [$C::confirmInventoryVersion('1.6.12', 'test'), $C::confirmInventoryVersion('1.6.10', 'test')], [false, false]);

// ── Phrase « Rien à faire à distance » : juste pour « la découverte » comme pour « le relevé des niveaux » ───
$agent = new Agent();
$agent->fields['last_contact'] = '2026-12-21 08:00:00';
$check('relevé des niveaux : pas de « toute seule » (accord faux au masculin)', [
    $C::getPickupSentence($agent, 'le relevé des niveaux'),
    str_contains($C::getPickupSentence($agent, 'la découverte'), 'toute seule'),
], ['Rien à faire à distance : le relevé des niveaux partira au plus tard le 2026-12-22 08:00:00 — la sonde appelle GLPI au moins toutes les 24 h.', false]);

// ── Appel direct de la sonde : jamais plus de 8 secondes, même quand rien ne répond ──────────────
$run = static function (array $urls, array $answers) use ($C): array {
    $now   = 1000.0;
    $calls = [];
    $got   = $C::callWithin($urls, static function (string $url, float $connect, float $total) use (&$now, &$calls, $answers): array {
        $calls[] = [$url, $connect, $total];
        [$seconds, $code, $body] = $answers[$url] ?? [$connect, 0, ''];
        $now += min($seconds, $total);
        return [$code, $body];
    }, static function () use (&$now): float { return $now; });
    return [$got, count($calls), $now - 1000.0, $calls];
};
$six = ['http://pc', 'http://10.0.0.1', 'http://[fe80::1]', 'http://pc.exemple', 'https://pc', 'https://10.0.0.1'];
$check('aucune adresse ne répond : quatre essais de 2 s, puis on arrête (jamais 30 s)', array_slice($run($six, []), 0, 3), [null, 4, 8.0]);
$check('adresses refusées tout de suite : toutes essayées', array_slice($run($six, array_fill_keys($six, [0.0, 0, ''])), 0, 3), [null, 6, 0.0]);
$check('la deuxième répond : on s\'arrête là, réponse gardée', array_slice($run($six, ['http://10.0.0.1' => [0.5, 200, 'status: waiting']]), 0, 3), ['status: waiting', 2, 2.5]);
$check('réponse vide mais bonne : réveillée quand même', $run($six, ['http://pc' => [0.1, 200, '']])[0], '');
$check('la sonde refuse ce serveur : dit tout de suite', array_slice($run($six, ['http://pc' => [0.1, 403, 'Access denied']]), 0, 2), ['Not allowed', 1]);
$slow = $run($six, ['http://pc' => [0.5, 500, '']]);
$check('erreur du PC : adresse suivante, avec le temps qui reste', [$slow[3][1][1], $slow[3][1][2]], [2.0, 7.5]);
$check('connecté mais muet : coupé à 8 s en tout', array_slice($run($six, ['http://pc' => [60.0, 0, '']]), 0, 3), [null, 1, 8.0]);
$check('aucune adresse connue : rien n\'est tenté', array_slice($run([], []), 0, 2), [null, 0]);

// ── Vérification : seules les lignes qui changent sont écrites ─────────────────────────────────
$row = ['result' => 'found', 'itemtype' => 'Printer', 'items_id' => '12', 'items_entities_id' => '3', 'date_check' => '2026-12-21 10:00:00'];
$same = ['result' => 'found', 'itemtype' => 'Printer', 'items_id' => 12, 'items_entities_id' => 3];
$check('même résultat, mêmes valeurs (chaînes de la base contre entiers) : pas d\'écriture', $C::ipRowChanged($row, $same), false);
$check('résultat changé : écriture', $C::ipRowChanged($row, ['result' => 'wrong_entity'] + $same), true);
$check('entité de la fiche changée : écriture', $C::ipRowChanged($row, ['items_entities_id' => 4] + $same), true);
$check('équipement changé : écriture', $C::ipRowChanged($row, ['items_id' => 13] + $same), true);
$check('jamais vérifiée : écriture', $C::ipRowChanged(['date_check' => null] + $row, $same), true);
$waiting = ['result' => 'waiting_discovery', 'itemtype' => null, 'items_id' => '0', 'items_entities_id' => null, 'date_check' => '2026-12-21 10:00:00'];
$check('toujours en attente, rien de nouveau : pas d\'écriture', $C::ipRowChanged($waiting, ['result' => 'waiting_discovery', 'itemtype' => null, 'items_id' => 0, 'items_entities_id' => null]), false);
$check('entité inconnue puis connue (null → 0) : écriture', $C::ipRowChanged($waiting, ['result' => 'waiting_discovery', 'itemtype' => null, 'items_id' => 0, 'items_entities_id' => 0]), true);

// ── « Découverte lancée » terminée quand plus rien n'attend ────────────────────────────────────
$R = 'PluginPrintgestionRaccordement';
$check('adresses en attente de découverte ou de niveaux : pas fini', [$R::hasWaiting(['found' => 2, 'waiting_inventory' => 1]), $R::hasWaiting(['waiting_discovery' => 3]), $R::hasWaiting(['pending' => 1])], [true, true, true]);
$check('tout a un résultat, autre entité comprise : fini', $R::hasWaiting(['found' => 2, 'no_snmp' => 5, 'wrong_entity' => 3, 'no_levels' => 1, 'not_printer' => 1]), false);

// ── Fiches d'avant le raccordement, fiches arrivées depuis ─────────────────────────────────────
$check('fiche créée avant la configuration : d\'avant', $R::existedBefore('2026-11-02 08:00:00', '2026-12-21 09:00:00'), true);
$check('fiche créée après : arrivée avec le raccordement', $R::existedBefore('2026-12-21 09:05:00', '2026-12-21 09:00:00'), false);
$check('date inconnue : réputée d\'avant (prudent)', [$R::existedBefore(null, '2026-12-21 09:00:00'), $R::existedBefore('2026-12-21 09:05:00', '')], [true, true]);

// ── « Ramener ici » ────────────────────────────────────────────────────────────────────────────
$rights = ['can_update' => true, 'can_restore' => true, 'can_transfer' => true];
$fresh  = ['in_trash' => false, 'created_after' => true, 'contract_elsewhere' => false, 'location_elsewhere' => false, 'has_cartridges' => false];
$check('entité sœur (MAIRIEEXEMPLE / CABINETDEMO du même client) : jamais, même fiche récente', $R::adoptRefusal(['relation' => 'sister'] + $fresh + $rights), 'sister');
$check('entité sœur, fiche d\'avant sous contrat : jamais', $R::adoptRefusal(['relation' => 'sister', 'created_after' => false, 'contract_elsewhere' => true] + $fresh + $rights), 'sister');
$check('fiche arrivée avec le raccordement dans une entité sans lien : proposé', $R::adoptRefusal(['relation' => 'other'] + $fresh + $rights), '');
$check('fiche d\'avant dans une entité sans lien : non', $R::adoptRefusal(['relation' => 'other', 'created_after' => false] + $fresh + $rights), 'other');
$check('entité fille, fiche d\'avant (sans doute à sa place, avec ses tickets) : non', $R::adoptRefusal(['relation' => 'descendant', 'created_after' => false] + $fresh + $rights), 'descendant');
$check('entité fille, fiche arrivée avec le raccordement, rien d\'attaché ailleurs : proposé', $R::adoptRefusal(['relation' => 'descendant'] + $fresh + $rights), '');
$check('entité mère, fiche d\'avant : non (relevée là où elle est)', $R::adoptRefusal(['relation' => 'ancestor', 'created_after' => false] + $fresh + $rights), 'ancestor');
$check('entité mère, fiche arrivée avec le raccordement (entité par défaut) : proposé', $R::adoptRefusal(['relation' => 'ancestor'] + $fresh + $rights), '');
$check('entité mère, à la corbeille : restauration sur place, sans droit de transfert ni condition de contrat', $R::adoptRefusal(['relation' => 'ancestor', 'created_after' => false, 'in_trash' => true, 'can_transfer' => false, 'contract_elsewhere' => true] + $fresh + $rights), '');
$check('entité mère, à la corbeille, sans droit de restaurer : non', $R::adoptRefusal(['relation' => 'ancestor', 'in_trash' => true, 'can_restore' => false] + $fresh + $rights), 'rights');
$check('contrat dans son entité actuelle : non', $R::adoptRefusal(['relation' => 'descendant', 'contract_elsewhere' => true] + $fresh + $rights), 'contract');
$check('lieu dans son entité actuelle : non', $R::adoptRefusal(['relation' => 'ancestor', 'location_elsewhere' => true] + $fresh + $rights), 'location');
$check('cartouches enregistrées : non (catalogue)', $R::adoptRefusal(['relation' => 'descendant', 'has_cartridges' => true] + $fresh + $rights), 'cartridges');
$check('sans le droit natif de transfert : non', $R::adoptRefusal(['relation' => 'other', 'can_transfer' => false] + $fresh + $rights), 'rights');
$check('sans le droit de modifier l\'imprimante : non', $R::adoptRefusal(['relation' => 'other', 'can_update' => false] + $fresh + $rights), 'rights');
$check('à la corbeille ailleurs, sans le droit de restaurer : non', $R::adoptRefusal(['relation' => 'other', 'in_trash' => true, 'can_restore' => false] + $fresh + $rights), 'rights');
$check('à la corbeille de cette entité : restauration seule, sans droit de transfert', $R::adoptRefusal(['relation' => 'same', 'in_trash' => true, 'can_transfer' => false] + $fresh + $rights), '');
$check('à la corbeille de cette entité, sans droit de restaurer : non', $R::adoptRefusal(['relation' => 'same', 'in_trash' => true, 'can_restore' => false] + $fresh + $rights), 'rights');
$check('déjà ici, hors corbeille : rien à faire', $R::adoptRefusal(['relation' => 'same'] + $fresh + $rights), 'nothing');

// ── Doublon : numéro de série porté par une autre fiche hors corbeille ─────────────────────────
$twin = ['duplicate' => true];
$check('corbeille de cette entité, doublon : ni « Restaurer » ni rien', $R::adoptRefusal($twin + ['relation' => 'same', 'in_trash' => true] + $fresh + $rights), 'duplicate');
$check('corbeille de cette entité, sans doublon : « Restaurer »', $R::adoptRefusal(['duplicate' => false, 'relation' => 'same', 'in_trash' => true] + $fresh + $rights), '');
$check('corbeille d\'une entité mère, doublon : non (fiche d\'avant comme arrivée depuis)', [
    $R::adoptRefusal($twin + ['relation' => 'ancestor', 'in_trash' => true, 'created_after' => false] + $fresh + $rights),
    $R::adoptRefusal($twin + ['relation' => 'ancestor', 'in_trash' => true] + $fresh + $rights),
], ['duplicate', 'duplicate']);
$check('fiche arrivée avec le raccordement (sans lien, fille, mère), doublon : pas de « Ramener ici »', [
    $R::adoptRefusal($twin + ['relation' => 'other'] + $fresh + $rights),
    $R::adoptRefusal($twin + ['relation' => 'descendant'] + $fresh + $rights),
    $R::adoptRefusal($twin + ['relation' => 'ancestor'] + $fresh + $rights),
    $R::adoptRefusal($twin + ['relation' => 'other', 'in_trash' => true] + $fresh + $rights),
], ['duplicate', 'duplicate', 'duplicate', 'duplicate']);
$check('entité sœur, doublon : toujours « entité sœur »', $R::adoptRefusal($twin + ['relation' => 'sister', 'in_trash' => true] + $fresh + $rights), 'sister');
$check('cette entité hors corbeille, doublon : toujours rien à faire', $R::adoptRefusal($twin + ['relation' => 'same'] + $fresh + $rights), 'nothing');
$check('fiche d\'avant (sans lien, fille, mère), doublon : raison d\'avant inchangée', [
    $R::adoptRefusal($twin + ['relation' => 'other', 'created_after' => false] + $fresh + $rights),
    $R::adoptRefusal($twin + ['relation' => 'descendant', 'created_after' => false] + $fresh + $rights),
    $R::adoptRefusal($twin + ['relation' => 'ancestor', 'created_after' => false] + $fresh + $rights),
], ['other', 'descendant', 'ancestor']);
$check('doublon sans les droits, ou avec un contrat ailleurs : le doublon d\'abord', [
    $R::adoptRefusal($twin + ['relation' => 'same', 'in_trash' => true, 'can_restore' => false] + $fresh + $rights),
    $R::adoptRefusal($twin + ['relation' => 'ancestor', 'in_trash' => true, 'can_restore' => false] + $fresh + $rights),
    $R::adoptRefusal($twin + ['relation' => 'other', 'can_transfer' => false, 'can_update' => false] + $fresh + $rights),
    $R::adoptRefusal($twin + ['relation' => 'descendant', 'contract_elsewhere' => true, 'has_cartridges' => true] + $fresh + $rights),
], ['duplicate', 'duplicate', 'duplicate', 'duplicate']);
$refusal_text = (new ReflectionMethod($R, 'getAdoptRefusalText'))->invoke(null, 'duplicate');
$check('bulle du doublon : une phrase, les deux boutons nommés', [str_contains($refusal_text, '« Restaurer »'), str_contains($refusal_text, '« Ramener ici »'), str_contains($refusal_text, 'doublon')], [true, true, true]);

// Détection : la règle seule, sans base (lignes de glpi_printers lues par numéro de série).
$X       = 'PluginPrintgestionPrinterexclusion';
$holders = $X::indexSerialHolders([
    ['id' => 201, 'serial' => 'CNB1A00201', 'is_deleted' => 1, 'is_template' => 0],
    ['id' => 202, 'serial' => 'cnb1a00201  ', 'is_deleted' => 0, 'is_template' => 0],
    ['id' => 203, 'serial' => 'CNB1A00203', 'is_deleted' => 1, 'is_template' => 0],
    ['id' => 204, 'serial' => 'CNB1A00203', 'is_deleted' => 0, 'is_template' => 1],
    ['id' => 205, 'serial' => 'CNB1A00205', 'is_deleted' => 1, 'is_template' => 0],
    ['id' => 206, 'serial' => 'CNB1A00205', 'is_deleted' => 1, 'is_template' => 0],
    ['id' => 207, 'serial' => 'CNB1A00207', 'is_deleted' => 1, 'is_template' => 0],
    ['id' => 208, 'serial' => '   ', 'is_deleted' => 0, 'is_template' => 0],
    ['id' => 209, 'serial' => '', 'is_deleted' => 0, 'is_template' => 0],
]);
$check('majuscules et espaces finaux ignorés, comme la base : doublon', $X::findActiveTwins([201 => 'CNB1A00201'], $holders), [201 => true]);
$check('la fiche active elle-même n\'est pas son propre doublon, l\'autre à la corbeille non plus', $X::findActiveTwins([202 => 'cnb1a00201'], $holders), []);
$check('même numéro sur un modèle seulement : pas de doublon', $X::findActiveTwins([203 => 'CNB1A00203'], $holders), []);
$check('même numéro sur une autre fiche à la corbeille seulement : pas de doublon', $X::findActiveTwins([205 => 'CNB1A00205', 206 => 'CNB1A00205'], $holders), []);
$check('numéro porté par elle seule : pas de doublon', $X::findActiveTwins([207 => 'CNB1A00207'], $holders), []);
$check('numéro vide ou blanc : jamais un doublon', [$X::findActiveTwins([208 => '   ', 209 => '', 210 => null], $holders), isset($holders['']), isset($holders[' '])], [[], false, false]);
$check('plusieurs fiches à la fois : seuls les doublons ressortent', $X::findActiveTwins([201 => 'CNB1A00201', 203 => 'CNB1A00203', 207 => 'CNB1A00207'], $holders), [201 => true]);
// Numéro générique : porté par des appareils différents, jamais un doublon (« Restaurer », « Ramener ici », « Remonter à
// nouveau » d'une imprimante exclue par son adresse MAC parce que son numéro était générique).
$generic = $X::indexSerialHolders([
    ['id' => 211, 'serial' => '0000000000', 'is_deleted' => 1, 'is_template' => 0],
    ['id' => 212, 'serial' => '0000000000', 'is_deleted' => 0, 'is_template' => 0],
    ['id' => 213, 'serial' => 'UNKNOWN', 'is_deleted' => 1, 'is_template' => 0],
    ['id' => 214, 'serial' => 'unknown', 'is_deleted' => 0, 'is_template' => 0],
    ['id' => 215, 'serial' => '123456789', 'is_deleted' => 1, 'is_template' => 0],
    ['id' => 216, 'serial' => '123456789', 'is_deleted' => 0, 'is_template' => 0],
]);
$check('numéro générique porté par une autre fiche active : pas un doublon', $X::findActiveTwins([211 => '0000000000', 213 => 'UNKNOWN', 215 => '123456789'], $generic), []);

// ── Bandeau orange : groupes, boutons promis, « Déplacer la sonde vers … » ──────────────────────
// Entités : racine 0, REVENDEUR DEMO 2, ses filles CABINETDEMO 3 et CABINETDEMO SIEGE 4 (sœurs), AUTRE CLIENT DEMO 5.
$line = static fn(array $l): array => $l + ['wrong' => true, 'from' => 4, 'relation' => 'sister', 'in_trash' => false, 'created_after' => false, 'adopt' => 'sister'];
$sister12 = array_fill(0, 12, $line([]));
$g = $R::bannerGroups(array_merge($sister12, [$line(['from' => 3, 'relation' => 'same', 'in_trash' => true, 'adopt' => 'duplicate'])]), true);
$check('doublon à la corbeille ici : compté, « Restaurer » pas promis, ne retient pas « Déplacer la sonde »', [$g['before'], $g['trash_here'], $g['trash_restorable'], $g['trash_duplicate'], $R::moveSuggestion($g)], [[4 => 12], 1, 0, 1, 4]);
$g = $R::bannerGroups(array_merge($sister12, [$line(['from' => 3, 'relation' => 'same', 'in_trash' => true, 'adopt' => ''])]), true);
$check('fiche restaurable à la corbeille ici : « Restaurer » promis, pas de « Déplacer la sonde »', [$g['trash_restorable'], $R::moveSuggestion($g)], [1, -1]);
$g = $R::bannerGroups(array_merge($sister12, [$line(['from' => 3, 'relation' => 'same', 'in_trash' => true, 'adopt' => 'rights'])]), true);
$check('à la corbeille ici sans le droit de restaurer : pas promis, retient toujours « Déplacer la sonde »', [$g['trash_restorable'], $g['trash_duplicate'], $R::moveSuggestion($g)], [0, 0, -1]);
$g = $R::bannerGroups([$line(['from' => 2, 'relation' => 'ancestor', 'in_trash' => true, 'created_after' => true, 'adopt' => '']), $line(['from' => 2, 'relation' => 'ancestor', 'in_trash' => true, 'adopt' => ''])], true);
$check('corbeille d\'une entité mère : à part (« Restaurer » sur place), ni « Ramener ici » ni « Déplacer la sonde »', [$g['before'], $g['after'], $g['after_adoptable'], $g['trash_up'], $g['trash_up_restorable'], $R::moveSuggestion($g)], [[], [], 0, 2, 2, -1]);
$g = $R::bannerGroups([$line(['from' => 2, 'relation' => 'ancestor', 'in_trash' => true, 'adopt' => 'duplicate']), $line(['from' => 5, 'relation' => 'other', 'created_after' => true, 'adopt' => ''])], true);
$check('doublon à la corbeille d\'une entité mère : pas promis, ne retient pas « Déplacer la sonde »', [$g['trash_up'], $g['trash_up_restorable'], $g['trash_duplicate'], $R::moveSuggestion($g)], [1, 0, 1, 5]);
$g = $R::bannerGroups([$line(['from' => 5, 'relation' => 'other', 'created_after' => true, 'adopt' => '']), $line(['from' => 5, 'relation' => 'other', 'created_after' => true, 'adopt' => 'duplicate'])], true);
$check('« Ramener ici » promis seulement si toutes l\'ont : un doublon l\'empêche', [$g['after'], $g['after_adoptable']], [[5 => 2], 1]);
$g = $R::bannerGroups([$line(['from' => 5, 'relation' => 'other', 'created_after' => true, 'adopt' => '']), $line(['from' => 3, 'relation' => 'same', 'in_trash' => true, 'adopt' => ''])], false);
$check('sans les gestes (raccordement pas déclenché, pas le droit) : aucun bouton promis', [$g['after_adoptable'], $g['trash_restorable']], [0, 0]);
$g = $R::bannerGroups([$line(['wrong' => false, 'from' => 2, 'relation' => 'ancestor', 'adopt' => 'ancestor']), $line(['from' => 3, 'relation' => 'same', 'adopt' => 'nothing'])], true);
$check('relevée dans une entité mère, ou revenue ici hors corbeille : rien dans le bandeau', [$g['before'], $g['after'], $g['trash_here'], $g['trash_up'], $R::moveSuggestion($g)], [[], [], 0, 0, -1]);
$check('fiches dans deux autres entités : pas de « Déplacer la sonde »', $R::moveSuggestion($R::bannerGroups([$line([]), $line(['from' => 5, 'relation' => 'other'])], true)), -1);
$check('fiches dans l\'entité racine seulement : la racine est une cible comme une autre', $R::moveSuggestion($R::bannerGroups([$line(['from' => 0, 'relation' => 'ancestor'])], true)), 0);

// « Déplacer la sonde vers … » jamais quand la sonde perdrait des imprimantes qu'elle relève déjà, là avant le raccordement.
require $inc . '/entityscope.class.php';
$anc    = static fn(int $e): array => [0 => [], 2 => [0], 3 => [2, 0], 4 => [2, 0], 5 => [0]][$e] ?? [];
$rows   = static function (int $range, int $entity, bool $read, bool $before, int $n, int $from = 1): array {
    return array_map(static fn(int $id): array => ['id' => $id, 'read' => $read, 'range_entity' => $range, 'printer_entity' => $entity, 'existed_before' => $before], range($from, $from + $n - 1));
};
$balance = static fn(array $r, int $target): array => $R::moveBalance($r, $target, $anc);
$kept    = static fn(array $r, int $target): int => $R::keptByPrinters($balance($r, $target));
$losing  = static fn(array $r, int $target): bool => $R::isLosingMove($balance($r, $target));
// Après le déplacement de CABINETDEMO vers CABINETDEMO SIEGE : les 12 copieurs de SIEGE sont relevés, les 3 fiches créées
// dans CABINETDEMO par le TAG pendant la mauvaise période ne le sont plus.
$after = array_merge($rows(4, 4, true, true, 12), $rows(4, 3, false, false, 3, 50));
$check('sonde déjà déplacée : y retourner perdrait les 12 copieurs relevés pour 3, jamais proposé et refusé', [$balance($after, 3), $kept($after, 3), $losing($after, 3)], [['lost' => 12, 'before' => 12, 'gained' => 3], 12, true]);
// Avant le déplacement : seules les 3 fiches créées par le TAG sont relevées dans CABINETDEMO.
$first = array_merge($rows(3, 3, true, false, 3), $rows(3, 4, false, true, 12, 50));
$check('sonde dans la mauvaise entité : les fiches créées par son TAG ne la retiennent pas', [$balance($first, 4), $kept($first, 4), $losing($first, 4)], [['lost' => 3, 'before' => 0, 'gained' => 12], 0, false]);
$check('sonde qui ne relève rien, 34 imprimantes dans la sœur : proposé, accepté', [$kept($rows(3, 4, false, true, 34), 4), $losing($rows(3, 4, false, true, 34), 4)], [0, false]);
// Nouveau client : 40 fiches créées au bon endroit par la sonde, une seule trouvée dans l'entité sœur.
$fresh = array_merge($rows(3, 3, true, false, 40), $rows(3, 4, false, true, 1, 90));
$check('une fiche ailleurs, 40 créées et relevées ici : pas proposé (possible à la main, l\'aperçu prévient)', [$kept($fresh, 4), $losing($fresh, 4)], [40, false]);
$check('40 fiches d\'avant la sonde relevées ici, une ailleurs : ni proposé, ni accepté', [$kept($rows(3, 3, true, true, 40), 4), $losing(array_merge($rows(3, 3, true, true, 40), $rows(3, 4, false, true, 1, 90)), 4)], [40, true]);
// Une imprimante d'avant la sonde et relevée ici, 12 dans la sœur : pas proposé, mais l'aperçu reste possible.
$mixed = array_merge($rows(3, 3, true, true, 1), $rows(3, 4, false, true, 12, 50));
$check('une imprimante d\'avant la sonde relevée ici : pas proposé, l\'aperçu le permet encore', [$kept($mixed, 4), $losing($mixed, 4)], [1, false]);
$check('fiches d\'une entité mère relevées : toujours à portée depuis l\'entité sœur', $balance($rows(3, 2, true, true, 2), 4), ['lost' => 0, 'before' => 0, 'gained' => 0]);
$check('fiche relevée par cible directe (hors des plages) : sa cible la garde, pas comptée', $balance($rows(4, 5, true, true, 1), 3), ['lost' => 0, 'before' => 0, 'gained' => 0]);
$check('même imprimante dans deux raccordements : comptée une fois', $balance(array_merge($rows(3, 3, true, true, 2), $rows(3, 3, true, true, 2)), 4)['lost'], 2);
$check('rien de relevé : rien de perdu', [$kept([], 3), $losing([], 3)], [0, false]);

// Lecture : par lots de 500 numéros, modèles écartés dans la requête — quelques requêtes pour tout un tableau.
class SerialDB {
    public array $requests = [];
    public array $rows = [];
    public function request(array $c): ArrayIterator {
        $this->requests[] = $c;
        $wanted = array_map(static fn($s): string => mb_strtolower(rtrim((string) $s)), $c['WHERE']['serial']);
        return new ArrayIterator(array_values(array_filter($this->rows, static fn(array $r): bool => in_array(mb_strtolower(rtrim($r['serial'])), $wanted, true)
            && (int) $r['is_template'] === (int) $c['WHERE']['is_template'])));
    }
}
class Printer { static function getTable() { return 'glpi_printers'; } }
$version_db = $DB;
$DB         = new SerialDB();
$DB->rows   = [
    ['id' => 301, 'serial' => 'CNB1A00301', 'is_deleted' => 1, 'is_template' => 0],
    ['id' => 302, 'serial' => 'CNB1A00301 ', 'is_deleted' => 0, 'is_template' => 0],
    ['id' => 303, 'serial' => 'CNB1A00301', 'is_deleted' => 0, 'is_template' => 1],
];
$serials = [301 => 'CNB1A00301', 304 => ' ', 305 => null];
for ($i = 1; $i <= 1200; $i++) {
    $serials[1000 + $i] = sprintf('CNB9Z%05d', $i);
}
$twins = $X::findActiveTwins($serials, $X::getSerialHolders($serials));
$check('1 200 numéros : 3 requêtes, modèles exclus, doublon trouvé', [
    count($DB->requests), max(array_map(static fn(array $c): int => count($c['WHERE']['serial']), $DB->requests)), $DB->requests[0]['WHERE']['is_template'], $twins,
], [3, 500, 0, [301 => true]]);
$check('aucun numéro : aucune requête', [$X::getSerialHolders([0 => '', 1 => null]), count($DB->requests)], [[], 3]);
$DB = $version_db;
// Détail d'une ligne relevée hors de l'entité du raccordement : jamais « Dans la bonne entité ».
$detail = static fn(string $result, string $relation, string $verify = ''): string => (new ReflectionMethod($R, 'getResultDetail'))->invoke(null, ['result' => $result, 'items_id' => 9, 'itemtype' => 'Printer'], ['is_deleted' => 0], $relation, $verify);
$check('relevée dans une entité mère : dit, pas « bonne entité »', [str_contains($detail('found', 'ancestor'), 'entité mère, relevée là où elle est'), str_contains($detail('found', 'ancestor'), 'bonne entité')], [true, false]);
$check('relevée par cible directe (entité sœur) : dit', [str_contains($detail('found', 'sister'), 'cible directe'), str_contains($detail('no_levels', 'sister'), 'Fiche rangée dans une autre entité'), str_contains($detail('waiting_inventory', 'sister'), 'cible directe')], [true, true, true]);
$check('même entité : inchangé', $detail('found', 'same'), 'Dans la bonne entité, niveaux des consommables remontés.');
$check('fiche revenue dans l\'entité : le détail cite le bouton de l\'écran', [str_contains($detail('wrong_entity', 'same', 'Vérifier de nouveau'), '« Vérifier de nouveau »'), str_contains($detail('wrong_entity', 'ancestor', 'Vérifier maintenant'), '« Vérifier maintenant »')], [true, true]);

$check('transfert natif : rien n\'est nettoyé ailleurs, lieu et historique gardés', [
    array_sum(array_intersect_key($R::TRANSFER_OPTIONS, array_flip(array_filter(array_keys($R::TRANSFER_OPTIONS), static fn($k) => str_starts_with($k, 'clean_'))))),
    $R::TRANSFER_OPTIONS['keep_location'], $R::TRANSFER_OPTIONS['keep_history'], $R::TRANSFER_OPTIONS['keep_contract'],
], [0, 1, 1, 1]);

// ── Étape 5 : imprimante relevée hors de l'entité du raccordement ──────────────────────────────
$RD  = 'PluginPrintgestionRaccordementdetail';
$row = ['result' => 'found', 'itemtype' => 'Printer', 'items_id' => 12, 'items_entities_id' => 3, 'locations_id' => 5, 'comment' => '', 'contracts_id' => 0];
$check('relevée dans l\'entité du raccordement : prête', $RD::getBlockReason($row, 3), '');
$check('relevée hors de l\'entité (entité mère, cible directe) : bloquée avant le clic, raison juste', str_contains($RD::getBlockReason(['items_entities_id' => 1] + $row, 3), 'autre entité, relevée quand même'), true);
$check('entité non contrôlée (ancien appel) : prête', $RD::getBlockReason(['items_entities_id' => 1] + $row), '');
$check('dans une autre entité, pas relevée : raison d\'avant', str_contains($RD::getBlockReason(['result' => 'wrong_entity', 'items_entities_id' => 1] + $row, 3), 'voir l\'étape 4'), true);

// ── Ligne « Collecte » ─────────────────────────────────────────────────────────────────────────
$S   = 'PluginPrintgestionCollect';
$pre = ['inventory_enabled' => true, 'glpiinventory_active' => true, 'glpiinventory_installed' => true, 'inventoried_24h' => 40, 'inventoried_7d' => 45,
    'printers' => 45, 'last_inventory' => null, 'agents' => 12, 'agents_silent' => 0, 'agents_old' => 0, 'agents_update' => 2];
$check('tout va bien : vert (agents à mettre à jour seulement : pas une panne)', $S::getPrerequisitesState($pre)[0], 'ok');
$check('inventaire désactivé : rouge', $S::getPrerequisitesState(['inventory_enabled' => false] + $pre)[0], 'error');
$check('GLPI Inventory installé mais inactif : rouge', $S::getPrerequisitesState(['glpiinventory_active' => false] + $pre)[0], 'error');
$check('GLPI Inventory absent (mode local) : pas rouge', $S::getPrerequisitesState(['glpiinventory_active' => false, 'glpiinventory_installed' => false] + $pre)[0], 'ok');
$silent = $S::getPrerequisitesState(['agents_silent' => 3, 'agents_old' => 1] + $pre);
$check('sondes muettes et agent trop ancien : orange, avec les nombres', [$silent[0], str_contains($silent[1], '3 sondes sans contact'), str_contains($silent[1], '1 agent trop ancien')], ['warning', true, true]);
$check('aucun inventaire depuis 24 h : orange', $S::getPrerequisitesState(['inventoried_24h' => 0] + $pre)[0], 'warning');

echo $failures === 0 ? "\nTout est bon.\n" : "\n$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
