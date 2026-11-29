<?php
/**
 * Tests de l'onglet « Alertes » et des confirmations rapides, sans GLPI (base simulée : fakeglpi.php) :
 *
 *   - masquage d'une alerte (« Ne plus alerter pendant… », « Définitivement », « Réactiver ») ;
 *   - « Marquer livrée » et « Marquer posée » (Expéditions et cartes d'alerte) : statuts admis, constat dans les notes,
 *     demande d'envoi alignée ;
 *   - commande sans nouvelles (toujours « En attente » après le délai de rappel) et « Livrée en direct par le
 *     grossiste » ;
 *   - lien de suivi du transporteur, identifiant des cartes, texte du statut d'un envoi.
 *
 * Usage : php test_alertes.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeglpi.php';
fake_load_plugin(rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\'));

$FAILURES = 0;
$check    = fake_check();
$E        = 'PluginPrintgestionExpedition';
$M        = 'PluginPrintgestionPrioritymute';
$PA       = 'PluginPrintgestionPriorityalert';
$EXP      = 'glpi_plugin_printgestion_expeditions';
$field    = static fn(string $table, int $id, string $f) => $GLOBALS['DB']->row($table, $id)[$f] ?? null;
$reset    = static function (): void {
    fake_reset();
    $GLOBALS['DB']->tables['glpi_plugin_printgestion_priority_mutes'] = [];
    // Masquages relus à chaque scénario (cache par requête).
    (new ReflectionProperty('PluginPrintgestionPrioritymute', 'active'))->setValue(null, null);
};

// ═══ Masquer une alerte ══════════════════════════════════════════════════════
echo "── Ne plus alerter ──\n";
$reset();
$e1 = fake_expedition(['statut' => 'shipped']);
$e2 = fake_expedition(['printers_id' => 200, 'statut' => 'transit']);
$alerts = [
    ['kind' => 'late_delivery', 'expedition_id' => $e1],
    ['kind' => 'late_delivery', 'expedition_id' => $e2],
    ['kind' => 'wrong_printer', 'expeditions_id' => $e1],
];
$visible = static fn() => array_map(static fn($a) => $a['kind'] . '|' . ($a['expedition_id'] ?? $a['expeditions_id']), $M::split($alerts)[0]);
$check('rien de masqué : trois alertes affichées', count($M::split($alerts)[0]), 3);
$check('masquer 7 jours', $M::mute('late_delivery', $e1, 7), true);
$check('masquée : sortie des alertes affichées (et de la pastille), l\'autre type de la même expédition reste',
    $visible(), ["late_delivery|$e2", "wrong_printer|$e1"]);
[, $muted] = $M::split($alerts);
$check('listée dans « Alertes masquées » avec sa date de fin', [count($muted), $muted[0]['mute']['mute_until']], [1, '2026-11-14 10:00:00']);
$check('décrite « jusqu\'au …, par … »', $M::describe($muted[0]['mute']), 'jusqu\'au 2026-11-14 10:00:00, par Technicien');
// Mécanique du masquage définitif, réglage mute_guard éteint : allumé (défaut), une livraison en retard ne se masque
// pas définitivement (test_toners.php).
PluginPrintgestionConfig::$values['mute_guard'] = 0;
$check('remasquer définitivement : remplace, une seule ligne', [$M::mute('late_delivery', $e1, 0), count($GLOBALS['DB']->tables['glpi_plugin_printgestion_priority_mutes'])], [true, 1]);
$check('définitivement : sans date de fin', $M::split($alerts)[1][0]['mute']['mute_until'], null);
$check('« Réactiver » : de nouveau affichée', [$M::unmute('late_delivery', $e1), count($M::split($alerts)[0])], [true, 3]);
$check('type inconnu, durée négative ou trop longue, expédition inconnue : refusé',
    [$M::mute('autre', $e1, 7), $M::mute('late_delivery', $e1, -1), $M::mute('late_delivery', $e1, 4000), $M::mute('late_delivery', 9999, 7)],
    [false, false, false, false]);
$GLOBALS['DB']->tables['glpi_plugin_printgestion_priority_mutes'][] = ['id' => 50, 'kind' => 'late_delivery', 'expeditions_id' => $e2, 'mute_until' => '2026-11-01 00:00:00', 'users_id' => 7];
(new ReflectionProperty($M, 'active'))->setValue(null, null);
$check('masquage échu : l\'alerte revient d\'elle-même', in_array("late_delivery|$e2", $visible(), true), true);

// ═══ Marquer livrée / posée ══════════════════════════════════════════════════
echo "── Marquer livrée ──\n";
$reset();
$d  = (function () { global $DB; $DB->insert('glpi_plugin_printgestion_demandes', ['entities_id' => 1, 'locations_id' => 10, 'statut' => 'shipped', 'name' => 'x']); return $DB->insertId(); })();
$e1 = fake_expedition(['statut' => 'shipped', 'date_shipped' => '2026-10-16 09:00:00', 'notes' => 'Commande du 15/10']);
$GLOBALS['DB']->insert('glpi_plugin_printgestion_demandelines', ['plugin_printgestion_demandes_id' => $d, 'printers_id' => 100, 'toner_property' => 'tonerblack', 'statut' => 'shipped', 'expeditions_id' => $e1, 'quantity' => 1]);
$l1 = $GLOBALS['DB']->insertId();
$r  = $E::markDeliveredManually($e1);
$check('expédiée → « Livrée (non posée) », datée', [$r['ok'], $field($EXP, $e1, 'statut'), $field($EXP, $e1, 'date_delivered') !== null], [true, 'delivered', true]);
$check('constat dans les notes', (bool) preg_match('/^Commande du 15\/10\nLivraison confirmée à la main le .+ par Technicien\.$/', (string) $field($EXP, $e1, 'notes')), true);
$check('ligne et demande d\'envoi passées « livrée »', [$field('glpi_plugin_printgestion_demandelines', $l1, 'statut'), $field('glpi_plugin_printgestion_demandes', $d, 'statut')], ['delivered', 'delivered']);
$check('verrou gardé : l\'envoi reste en cours jusqu\'à la pose', isset(PluginPrintgestionGuard::evaluate([['printers_id' => 100, 'property' => 'tonerblack']])['100|tonerblack']), true);
$e2 = fake_expedition(['printers_id' => 200]);
$r  = $E::markDeliveredManually($e2);
$check('en attente : refusé, avec la marche à suivre', [$r['ok'], str_contains($r['error'], 'pas encore partie'), $field($EXP, $e2, 'statut')], [false, true, 'pending']);
$check('déjà livrée : refusé', $E::markDeliveredManually($e1)['ok'], false);

echo "── Marquer posée ──\n";
$r = $E::markInstalledManually($e1);
$check('livrée → « Posée », envoi clos (verrou libéré)',
    [$r['ok'], $field($EXP, $e1, 'statut'), $field($EXP, $e1, 'date_installed'), isset(PluginPrintgestionGuard::evaluate([['printers_id' => 100, 'property' => 'tonerblack']])['100|tonerblack'])],
    [true, 'installed', '2026-11-07 10:00:00', false]);
$check('ligne et demande d\'envoi passées « posée »', [$field('glpi_plugin_printgestion_demandelines', $l1, 'statut'), $field('glpi_plugin_printgestion_demandes', $d, 'statut')], ['installed', 'installed']);
$check('remise en main propre : posée depuis « en attente »', $E::markInstalledManually($e2)['ok'], true);
$check('déjà posée : refusé, expliqué', [$E::markInstalledManually($e1)['ok'], $E::markInstalledManually($e1)['error']], [false, "Expédition #$e1 déjà posée : non modifiée."]);
$e3 = fake_expedition(['printers_id' => 200, 'toner_property' => 'tonercyan', 'statut' => 'cancelled']);
$check('annulée : refusé', $E::markInstalledManually($e3)['ok'], false);

$reset();
$e1 = fake_expedition(['statut' => 'transit']);
$ma = new MassiveAction('pg_delivered', []);
$E::processMassiveActionsForOneItemtype($ma, new $E(), [$e1]);
$check('action de masse « Marquer livrée » (Expéditions), alertes recalculées', [$ma->done, $field($EXP, $e1, 'statut'), PluginPrintgestionAlertview::$rebuilt], [[$e1 => 'ok'], 'delivered', [100]]);
Session::$can_update = false;
$ma = new MassiveAction('pg_installed', []);
$E::processMassiveActionsForOneItemtype($ma, new $E(), [$e1]);
$check('sans droit : rien ne change', [$ma->done, $field($EXP, $e1, 'statut')], [[$e1 => 'noright'], 'delivered']);

// ═══ Commande sans nouvelles ═════════════════════════════════════════════════
echo "── Commande sans nouvelles ──\n";
$reset();
$GLOBALS['DB']->tables['glpi_printers'][0]['name'] = 'IMP-ACCUEIL';
$GLOBALS['DB']->tables['glpi_entities'] = [['id' => 1, 'completename' => 'Client A']];
$old     = fake_expedition(['date_alert' => '2026-10-27 09:00:00', 'group_id' => 'G-OLD']);             // 11 jours
$recent  = fake_expedition(['printers_id' => 200, 'date_alert' => '2026-11-03 09:00:00', 'group_id' => 'G-NEW']); // 4 jours
$gone    = fake_expedition(['toner_property' => 'tonercyan', 'statut' => 'shipped', 'date_alert' => '2026-10-20 09:00:00', 'group_id' => 'G-OLD']);
$unsent  = fake_expedition(['toner_property' => 'tonermagenta', 'date_alert' => '2026-10-20 09:00:00', 'group_id' => 'G-UNSENT']);
$other   = fake_expedition(['toner_property' => 'toneryellow', 'entities_id' => 99, 'date_alert' => '2026-10-20 09:00:00', 'group_id' => 'G-OLD']);
$GLOBALS['DB']->tables['glpi_plugin_printgestion_purchaseorders'] = [
    ['id' => 1, 'group_id' => 'G-OLD', 'status' => 'sent'],
    ['id' => 2, 'group_id' => 'G-UNSENT', 'status' => 'failed'],
];
$stale = $E::listStaleOrders(7);
$check('en attente depuis plus de 7 jours : signalée ; récente, partie, non transmise aux Achats ou hors périmètre : non',
    array_column($stale, 'expedition_id'), [$old]);
$check('carte : type, imprimante, client, date de commande, jours écoulés',
    array_intersect_key($stale[0], array_flip(['kind', 'printer_name', 'entity_name', 'date_ordered', 'days_since'])),
    ['kind' => 'stale_order', 'printer_name' => 'IMP-ACCUEIL', 'entity_name' => 'Client A', 'days_since' => 11, 'date_ordered' => '2026-10-27 09:00:00']);
$check('délai de 3 jours : la récente aussi', array_column($E::listStaleOrders(3), 'expedition_id'), [$old, $recent]);
$check('filtre d\'entité', [count($E::listStaleOrders(3, 1)), count($E::listStaleOrders(3, 2))], [2, 0]);
$check('masquable comme les autres alertes', $M::mute('stale_order', $old, 7), true);
$id = $PA::cardId(['kind' => 'stale_order', 'expedition_id' => $old]);
$check('identifiant de carte : code 4', [$id % 10, $PA::decodeCardId($id)], [4, ['stale_order', $old]]);

echo "── Livrée en direct par le grossiste ──\n";
$r = $E::markDirectDelivery($old);
$check('en attente → « Expédiée », transporteur « Autre », sans suivi, datée de maintenant',
    [$r['ok'], $field($EXP, $old, 'statut'), $field($EXP, $old, 'transport_carrier'), $field($EXP, $old, 'transport_number'), $field($EXP, $old, 'date_shipped')],
    [true, 'shipped', 'other', null, '2026-11-07 10:00:00']);
$check('constat dans les notes', (bool) preg_match('/^Livrée en direct par le grossiste \(sans numéro de suivi\), enregistré le .+ par Technicien\.$/', (string) $field($EXP, $old, 'notes')), true);
$check('plus « sans nouvelles »', in_array($old, array_column($E::listStaleOrders(7), 'expedition_id'), true), false);
$check('verrou gardé : l\'envoi reste en cours jusqu\'à la pose', isset(PluginPrintgestionGuard::evaluate([['printers_id' => 100, 'property' => 'tonerblack']])['100|tonerblack']), true);
$r = $E::markDirectDelivery($old);
$check('déjà partie : refusé, expliqué', [$r['ok'], $r['error']], [false, "Expédition #$old « Expédiée » : seule une expédition en attente se déclare livrée en direct par le grossiste."]);
$ma = new MassiveAction('pg_direct', []);
$E::processMassiveActionsForOneItemtype($ma, new $E(), [$recent, $other]);
$check('action de masse (Expéditions) : la sienne passe, celle d\'un autre client non ; alertes recalculées',
    [$ma->done, $field($EXP, $recent, 'statut'), $field($EXP, $other, 'statut'), PluginPrintgestionAlertview::$rebuilt],
    [[$recent => 'ok', $other => 'noright'], 'shipped', 'pending', [200]]);
$r = $E::markDeliveredManually($unsent);
$check('« Marquer livrée » sur une commande en attente : renvoie vers les deux façons de la faire partir',
    [$r['ok'], str_contains($r['error'], '« Expédiée depuis notre stock… »') && str_contains($r['error'], '« Livrée en direct par le grossiste »')], [false, true]);

// ═══ Suivi, cartes, textes ═══════════════════════════════════════════════════
echo "── Suivi du colis, cartes, textes ──\n";
$check('suivi GLS et UPS : page publique du transporteur, numéro encodé',
    [$E::getCarrierTrackingUrl('gls', '123 456'), $E::getCarrierTrackingUrl('ups', '1Z99')],
    ['https://gls-group.com/FR/fr/suivi-colis/?match=123%20456', 'https://www.ups.com/track?loc=fr_FR&tracknum=1Z99']);
$check('« Autre » transporteur ou sans numéro : pas de lien', [$E::getCarrierTrackingUrl('other', '123'), $E::getCarrierTrackingUrl('gls', ' ')], ['', '']);
$id = $PA::cardId(['kind' => 'late_delivery', 'expedition_id' => 42]);
$check('identifiant de carte : expédition × 10 + type, et retour', [$id, $PA::decodeCardId($id), $PA::decodeCardId($PA::cardId(['kind' => 'wrong_printer', 'expeditions_id' => 42]))],
    [423, ['late_delivery', 42], ['wrong_printer', 42]]);
$check('identifiant inconnu : aucun type', $PA::decodeCardId(429)[0], '');
$check('texte : expédiée (et non « partie »), en transit, livrée',
    [$PA::statusPhrase('shipped', '2026-10-16 09:00:00'), $PA::statusPhrase('transit', '2026-10-16 09:00:00'), $PA::statusPhrase('delivered', '2026-10-16 09:00:00', '2026-10-20 15:00:00')],
    ['expédiée le 16/10/2026', 'en transit (expédiée le 16/10/2026)', 'livrée le 20/10/2026 (expédiée le 16/10/2026)']);

echo "── Journal ──\n";
$check('aucune erreur technique journalisée', PluginPrintgestionLogger::$errors, []);

echo $FAILURES === 0 ? "Tous les tests passent.\n" : "$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
