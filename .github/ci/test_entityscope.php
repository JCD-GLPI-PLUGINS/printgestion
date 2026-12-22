<?php
/**
 * Règle d'entité unique (1.0.4), sans GLPI : ce que GLPI Inventory relève depuis une plage IP (entité de la plage et
 * ses entités mères), position d'une entité par rapport à une autre (même, mère, fille, sœur, autre) et ses libellés,
 * arbre d'entités abîmé, adresse dans une plage. La couverture des sondes, la carte « Sonde responsable » et les
 * résultats d'un raccordement lisent tous ces fonctions.
 *
 * Usage : php test_entityscope.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/entityscope.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$E = 'PluginPrintgestionEntityscope';

// Arbre fictif : racine (0) > REVENDEUR (1) > MAIRIEEXEMPLE (2) > ANNEXE (4) ; REVENDEUR > CABINETDEMO (3) ;
// racine > AUTRECLIENT (5). La racine n'a pas de mère (-1, comme entities_id NULL en base).
$parents = [0 => -1, 1 => 0, 2 => 1, 3 => 1, 4 => 2, 5 => 0];
$anc     = static fn(int $id): array => $E::ancestorsFromParents($parents, $id);

// ── Arbre ─────────────────────────────────────────────────────────────────────
$check('ancêtres : de la mère directe à la racine', $anc(4), [2, 1, 0]);
$check('racine : aucun ancêtre', $anc(0), []);
$check('entité inconnue : aucun ancêtre', $anc(99), []);
$check('arbre en boucle : s\'arrête', $E::ancestorsFromParents([7 => 8, 8 => 7], 7), [8]);
$check('mère inconnue : gardée, puis arrêt', $E::ancestorsFromParents([7 => 42], 7), [42]);

// ── Ce que relève une plage (règle de GLPI Inventory) ─────────────────────────
$reach = static fn(int $range, int $printer): bool => $E::reachesFromAncestors($range, $anc($range), $printer);
$check('plage et imprimante dans la même entité : relevée', $reach(2, 2), true);
$check('imprimante dans l\'entité mère de la plage : relevée', $reach(2, 1), true);
$check('imprimante à la racine, plage en dessous : relevée', $reach(4, 0), true);
$check('imprimante dans une entité sœur (cas MAIRIEEXEMPLE / CABINETDEMO) : pas relevée', $reach(2, 3), false);
$check('imprimante dans une entité fille de la plage : pas relevée', $reach(2, 4), false);
$check('imprimante d\'un autre client : pas relevée', $reach(2, 5), false);
$check('plage « toutes entités » (-1) : relevée', $E::reachesFromAncestors(-1, [], 3), true);
$check('ancêtres en texte (base) : comparés en entiers', $E::reachesFromAncestors(2, ['1', '0'], 1), true);

// ── Règle de Print Gestion : entité mère seulement sur preuve ────────────────
$probe = static fn(int $range, int $printer, bool $seen): bool => $E::probeReachesFromAncestors($range, $anc($range), $printer, $seen);
$check('même entité : relevée, sans preuve', $probe(2, 2, false), true);
$check('imprimante à la racine, plage d\'un client, jamais vue par la sonde : pas confiée', [$probe(4, 0, false), $probe(2, 1, false)], [false, false]);
$check('imprimante d\'une entité mère vue par la sonde : confiée', [$probe(4, 0, true), $probe(2, 1, true)], [true, true]);
$check('entité sœur ou fille : jamais, même vue (règle de GLPI Inventory)', [$probe(2, 3, true), $probe(2, 4, true)], [false, false]);
$check('plage « toutes entités » (-1) : confiée', $probe(-1, 3, false), true);

// ── Position d'une entité vue d'une autre ─────────────────────────────────────
$relation = static fn(int $from, int $to): string => $E::relationFromAncestors($from, $anc($from), $to, $anc($to));
$check('même entité', $relation(2, 2), 'same');
$check('REVENDEUR vu de MAIRIEEXEMPLE : entité mère', $relation(2, 1), 'ancestor');
$check('racine vue d\'ANNEXE : entité mère (au-delà de la mère directe)', $relation(4, 0), 'ancestor');
$check('ANNEXE vue de MAIRIEEXEMPLE : entité fille', $relation(2, 4), 'descendant');
$check('MAIRIEEXEMPLE vue de la racine : entité fille', $relation(0, 2), 'descendant');
$check('CABINETDEMO vue de MAIRIEEXEMPLE : entité sœur', $relation(2, 3), 'sister');
$check('AUTRECLIENT vu de REVENDEUR : entité sœur (même mère, la racine)', $relation(1, 5), 'sister');
$check('CABINETDEMO vue d\'ANNEXE : autre entité (cousine)', $relation(4, 3), 'other');
$check('entité inconnue : autre entité', $relation(2, 99), 'other');

// La relation et la règle disent la même chose : vue de l'imprimante, une plage relève si elle est dans la même
// entité ou dans une entité fille.
$coherent = true;
foreach (array_keys($parents) as $printer) {
    foreach (array_keys($parents) as $range) {
        $expected = in_array($relation($printer, $range), ['same', 'descendant'], true);
        $coherent = $coherent && $reach($range, $printer) === $expected;
    }
}
$check('règle et relation cohérentes sur tout l\'arbre', $coherent, true);

// ── Libellés ──────────────────────────────────────────────────────────────────
$check('libellés de l\'écran', array_map([$E, 'relationLabel'], ['same', 'ancestor', 'descendant', 'sister', 'other', 'inconnu']), [
    'même entité', 'entité mère', 'entité fille', 'entité sœur', 'autre entité', 'autre entité',
]);
$ascii = array_map([$E, 'relationAscii'], ['same', 'ancestor', 'descendant', 'sister', 'other']);
$check('libellés du journal de la sonde : ASCII seulement', preg_match('/^[\x20-\x7e]*$/', implode('', $ascii)), 1);
$check('libellé ASCII de la sœur', $E::relationAscii('sister'), 'entite soeur');
$check('plusieurs entités citées : au pluriel', [$E::relationLabel('descendant', 2), $E::relationLabel('sister', 3), $E::relationLabel('ancestor', 2), $E::relationLabel('other', 2)], [
    'entités filles', 'entités sœurs', 'entités mères', 'autres entités',
]);
$check('pluriel ASCII', [$E::relationAscii('descendant', 2), $E::relationAscii('descendant', 1)], ['entites filles', 'entite fille']);

// ── Adresse dans une plage ────────────────────────────────────────────────────
$range = ['start' => ip2long('192.0.2.10'), 'end' => ip2long('192.0.2.20')];
$check('adresse dans la plage, bornes comprises', [
    $E::rangeContains($range, ip2long('192.0.2.10')),
    $E::rangeContains($range, ip2long('192.0.2.15')),
    $E::rangeContains($range, ip2long('192.0.2.20')),
], [true, true, true]);
$check('adresse hors de la plage', [
    $E::rangeContains($range, ip2long('192.0.2.9')),
    $E::rangeContains($range, ip2long('192.0.2.21')),
], [false, false]);

// ── Codes de zeroReason ───────────────────────────────────────────────────────
$check('codes de zeroReason (contrat)', $E::ZERO_CODES, ['no_range', 'no_task', 'other_entity', 'no_snmp', 'no_printer']);

echo $failures === 0 ? "\nTout est bon.\n" : "\n$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
