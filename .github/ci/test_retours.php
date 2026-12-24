<?php
/**
 * Tests des retours en arrière (beta2), sans GLPI (base simulée : fakeglpi.php, mêmes clés uniques que le schéma) :
 *
 *   Expéditions — colis revenu (réexpédier), remettre en demande d'envoi (tout ou rien), rouvrir une annulée ;
 *   Demandes   — repasser à valider, rouvrir une annulée, mettre en demande à la main (Alertes) ;
 *   Annulation — « reproposable tout de suite » posé sur les bonnes lignes.
 *
 * Usage : php test_retours.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('INFO', 0);
require __DIR__ . '/fakeglpi.php';
class PluginPrintgestionNotify { static function repairTemplates(string $event = ''): void {} }
fake_load_plugin(rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\'));

$FAILURES = 0;
$check    = fake_check();
$E        = 'PluginPrintgestionExpedition';
$D        = 'PluginPrintgestionDemande';
$EXP      = 'glpi_plugin_printgestion_expeditions';
$DEM      = 'glpi_plugin_printgestion_demandes';
$LIN      = 'glpi_plugin_printgestion_demandelines';

function demande(array $fields): int {
    global $DB;
    $DB->insert('glpi_plugin_printgestion_demandes', $fields + [
        'name' => 'Client — Site', 'entities_id' => 1, 'locations_id' => 10, 'statut' => 'proposed', 'delivery_mode' => 'direct',
        'contact' => null, 'delivery_comment' => null, 'users_id_validate' => 0, 'date_validate' => null,
        'users_id_cancel' => 0, 'date_cancel' => null, 'cancel_reason' => null,
    ]);
    return $DB->insertId();
}
function line(array $fields): int {
    global $DB;
    $DB->insert('glpi_plugin_printgestion_demandelines', $fields + [
        'printers_id' => 100, 'toner_property' => 'tonerblack', 'cartridgeitems_id' => 901, 'quantity' => 1, 'unit_price' => null,
        'is_under_contract' => 0, 'contracts_id' => 0, 'statut' => 'proposed', 'expeditions_id' => 0, 'entities_id' => 1,
        'is_recursive' => 0, 'locations_id' => 0, 'is_reproposable' => 0, 'date_mod' => '2026-11-01 10:00:00',
    ]);
    return $DB->insertId();
}
$row   = static fn(string $table, int $id) => $GLOBALS['DB']->row($table, $id);
$field = static fn(string $table, int $id, string $f) => $GLOBALS['DB']->row($table, $id)[$f] ?? null;
$count = static fn(string $table, array $where = []) => count($GLOBALS['DB']->request(['FROM' => $table, 'WHERE' => $where])->rows());
$mass  = static function (string $class, string $action, array $ids, array $input = []): MassiveAction {
    $ma = new MassiveAction($action, $input);
    $class::processMassiveActionsForOneItemtype($ma, new $class(), $ids);
    return $ma;
};

// ═══ Expéditions : colis revenu ═════════════════════════════════════════════
echo "── Colis revenu : réexpédier ──\n";
fake_reset();
$d   = demande(['statut' => 'shipped']);
$e1  = fake_expedition(['statut' => 'shipped', 'transport_carrier' => 'gls', 'transport_number' => '123456', 'date_shipped' => '2026-11-03 09:00:00',
                        'tracking_status' => 'RETURNED', 'tracking_state' => 'final', 'tracking_failures' => 2, 'notes' => 'Commande du 02/11']);
$l1  = line(['plugin_printgestion_demandes_id' => $d, 'statut' => 'shipped', 'expeditions_id' => $e1]);
$ma  = $mass($E, 'pg_reship', [$e1], ['pg_cancel_reason' => 'Adresse introuvable, colis retourné']);
$exp = $row($EXP, $e1);
$check('expédition repassée « En attente »', [$ma->done, $exp['statut']], [[$e1 => 'ok'], 'pending']);
$check('numéro, dates et suivi remis à zéro, transporteur gardé',
    [$exp['transport_number'], $exp['date_shipped'], $exp['date_delivered'], $exp['tracking_status'], $exp['tracking_state'], $exp['tracking_failures'], $exp['transport_carrier']],
    [null, null, null, null, '', 0, 'gls']);
$check('ancien suivi et motif dans les notes', (bool) preg_match('/^Commande du 02\/11\nColis revenu le .+ par Technicien : Adresse introuvable, colis retourné \(ancien suivi : GLS 123456\)$/', (string) $exp['notes']), true);
$check('ligne de demande et demande repassées « exportée »', [$field($LIN, $l1, 'statut'), $field($DEM, $d, 'statut')], ['exported', 'exported']);
$check('verrou anti-doublon gardé : la cartouche ne se recommande pas', isset(PluginPrintgestionGuard::evaluate([['printers_id' => 100, 'property' => 'tonerblack']])['100|tonerblack']), true);

$e2 = fake_expedition(['printers_id' => 200]);
$r  = $E::reship($e2, 'test');
$check('en attente : rien à réexpédier, expliqué', [$r['ok'], str_contains($r['error'], 'seule une expédition partie')], [false, true]);
$e3 = fake_expedition(['printers_id' => 200, 'toner_property' => 'tonercyan', 'statut' => 'installed']);
$check('posée : refusé', $E::reship($e3, 'test')['ok'], false);
$ma = $mass($E, 'pg_reship', [$e1], ['pg_cancel_reason' => '']);
$check('motif obligatoire', $ma->done, [$e1 => 'ko']);

// ═══ Expéditions : remettre en demande d'envoi ═══════════════════════════════
echo "── Remettre en demande d'envoi ──\n";
fake_reset();
$d0 = demande(['statut' => 'shipped']);
$e1 = fake_expedition(['statut' => 'shipped', 'locations_id' => 11, 'date_shipped' => '2026-11-03 09:00:00']);
$l1 = line(['plugin_printgestion_demandes_id' => $d0, 'statut' => 'shipped', 'expeditions_id' => $e1, 'quantity' => 2, 'cartridgeitems_id' => 901]);
$ma = $mass($E, 'pg_requeue', [$e1], ['pg_cancel_reason' => 'Colis perdu par le transporteur']);
$check('action réussie', $ma->done, [$e1 => 'ok']);
$check('expédition annulée, motif dans les notes', [$field($EXP, $e1, 'statut'), (bool) preg_match('/remise en demande d\'envoi — Colis perdu par le transporteur$/', (string) $field($EXP, $e1, 'notes'))], ['cancelled', true]);
$check('ancienne ligne annulée, ancienne demande annulée (plus de ligne active)', [$field($LIN, $l1, 'statut'), $field($DEM, $d0, 'statut')], ['cancelled', 'cancelled']);
$new = $GLOBALS['DB']->request(['FROM' => $LIN, 'WHERE' => ['statut' => 'proposed']])->rows();
$check('une ligne proposée : même référence, même quantité, même lieu de livraison',
    array_map(static fn($l) => [$l['printers_id'], $l['toner_property'], $l['cartridgeitems_id'], $l['quantity'], $l['locations_id']], $new),
    [[100, 'tonerblack', 901, 2, 11]]);
$nd = (int) $new[0]['plugin_printgestion_demandes_id'];
$check('dans une nouvelle demande proposée du client et du site, contact prérempli',
    [$field($DEM, $nd, 'statut'), $field($DEM, $nd, 'entities_id'), $field($DEM, $nd, 'locations_id'), $field($DEM, $nd, 'contact')],
    ['proposed', 1, 10, 'Accueil — 0102']);
$check('notification « demande proposée » émise une fois', NotificationEvent::$raised, [['demande_proposed', $nd]]);
$check('message : demande créée, et ce n\'est pas une erreur', [html_entity_decode((string) end(Session::$messages), ENT_QUOTES), end(Session::$levels), $ma->messages], ["Demande d'envoi à valider créée : #$nd.", INFO, []]);

// Demande proposée déjà là : complétée, pas de nouvelle demande ni de notification.
$e2 = fake_expedition(['printers_id' => 200, 'toner_property' => 'tonercyan', 'statut' => 'pending']);
NotificationEvent::$raised = [];
$r  = $E::requeue($e2, 'Commande à refaire');
$check('commande directe : ajoutée à la demande proposée existante, référence résolue, quantité 1',
    [$r['ok'], $r['demandes_id'], $r['created'], $field($LIN, $GLOBALS['DB']->insertId(), 'cartridgeitems_id'), $field($LIN, $GLOBALS['DB']->insertId(), 'quantity')],
    [true, $nd, false, 900, 1]);
$check('pas de notification pour une demande complétée', NotificationEvent::$raised, []);

// Verrou bloquant (ticket récent) : tout ou rien, l'expédition reste telle quelle.
fake_reset();
$e1 = fake_expedition(['statut' => 'shipped']);
PluginPrintgestionGuard::$manual['100|tonerblack'] = ['reason' => 'ticket', 'blocking' => true, 'message' => 'ticket #5 ouvert sur la machine'];
$r = $E::requeue($e1, 'Colis perdu');
$check('verrou : refusé, motif du verrou dans le message', [$r['ok'], str_contains($r['error'], 'ticket #5 ouvert sur la machine')], [false, true]);
$check('tout ou rien : expédition toujours « expédiée », aucune demande créée', [$field($EXP, $e1, 'statut'), $count($DEM), $count($LIN)], ['shipped', 0, 0]);

fake_reset();
$e1 = fake_expedition(['statut' => 'installed']);
$check('posée : rien à remettre en demande', $E::requeue($e1, 'x')['ok'], false);
$e2 = fake_expedition(['printers_id' => 200, 'statut' => 'cancelled']);
$r  = $E::requeue($e2, 'Annulée la semaine dernière, finalement à envoyer');
$check('déjà annulée : la cartouche est remise en demande sans autre changement', [$r['ok'], $field($EXP, $e2, 'statut'), $count($LIN, ['statut' => 'proposed'])], [true, 'cancelled', 1]);
$r = $E::requeue($e2, 'deux fois');
$check('deux fois de suite : refusé (demande déjà en cours)', [$r['ok'], str_contains($r['error'], 'demande d\'envoi en cours')], [false, true]);
Session::$can_update = false;
$check('sans droit : refusé', $mass($E, 'pg_requeue', [$e2], ['pg_cancel_reason' => 'x'])->done, [$e2 => 'noright']);

// ═══ Expéditions : rouvrir une annulée ═══════════════════════════════════════
echo "── Rouvrir une expédition annulée ──\n";
fake_reset();
$d  = demande(['statut' => 'cancelled', 'cancel_reason' => 'Toutes les expéditions de la demande ont été annulées.', 'users_id_cancel' => 7]);
$e1 = fake_expedition(['statut' => 'cancelled', 'date_shipped' => '2026-11-03 09:00:00', 'group_id' => 'A']);
$l1 = line(['plugin_printgestion_demandes_id' => $d, 'statut' => 'cancelled', 'expeditions_id' => $e1]);
$GLOBALS['DB']->tables['glpi_plugin_printgestion_purchaseorders'][] = ['id' => 50, 'group_id' => 'A', 'status' => 'failed', 'nb_lines' => 1, 'date_creation' => '2026-11-02 08:00:00'];
$check('commande entièrement annulée : pas dans « non transmises »', count(PluginPrintgestionPurchaseorder::getNotSentForSession()), 0);
$ma = $mass($E, 'pg_reopen', [$e1], ['pg_cancel_reason' => 'Annulée par erreur']);
$check('rouverte « expédiée » d\'après sa date d\'expédition', [$ma->done, $field($EXP, $e1, 'statut')], [[$e1 => 'ok'], 'shipped']);
$check('motif dans les notes', (bool) preg_match('/^Rouverte \(expédiée\) le .+ par Technicien : Annulée par erreur$/', (string) $field($EXP, $e1, 'notes')), true);
$check('sa ligne et sa demande la suivent (expédiée), motif d\'annulation effacé',
    [$field($LIN, $l1, 'statut'), $field($DEM, $d, 'statut'), $field($DEM, $d, 'cancel_reason')], ['shipped', 'shipped', null]);
$check('la commande non transmise réapparaît', count(PluginPrintgestionPurchaseorder::getNotSentForSession()), 1);

fake_reset();
$e1 = fake_expedition(['statut' => 'cancelled']);
$check('sans date : rouverte « en attente »', $E::reopen($e1, 'x')['statut'], 'pending');
fake_reset();
$e1 = fake_expedition(['statut' => 'cancelled']);
$e2 = fake_expedition(['statut' => 'pending']);
$r  = $E::reopen($e1, 'x');
$check('un autre envoi en cours sur ce toner : refusé, rien ne change', [$r['ok'], str_contains($r['error'], 'envoi #' . $e2 . ' en cours'), $field($EXP, $e1, 'statut')], [false, true, 'cancelled']);
fake_reset();
$e1 = fake_expedition(['statut' => 'cancelled']);
line(['plugin_printgestion_demandes_id' => demande([]), 'statut' => 'proposed']);
$check('cartouche remise en demande entre-temps : refusé', $E::reopen($e1, 'x')['ok'], false);
$e3 = fake_expedition(['printers_id' => 200]);
$check('pas annulée : rien à rouvrir', $E::reopen($e3, 'x')['ok'], false);

// ═══ Demandes : repasser à valider ═══════════════════════════════════════════
echo "── Demande validée : repasser à valider ──\n";
fake_reset();
$d  = demande(['statut' => 'validated', 'users_id_validate' => 7, 'date_validate' => '2026-11-06 10:00:00']);
$a  = line(['plugin_printgestion_demandes_id' => $d, 'statut' => 'validated']);
$b  = line(['plugin_printgestion_demandes_id' => $d, 'statut' => 'validated', 'toner_property' => 'tonercyan']);
$c  = line(['plugin_printgestion_demandes_id' => $d, 'statut' => 'cancelled', 'toner_property' => 'tonermagenta']);
$ma = $mass($D, 'pg_unvalidate', [$d]);
$check('demande et lignes validées repassées « proposée », ligne annulée laissée',
    [$ma->done, $field($DEM, $d, 'statut'), $field($LIN, $a, 'statut'), $field($LIN, $b, 'statut'), $field($LIN, $c, 'statut')],
    [[$d => 'ok'], 'proposed', 'proposed', 'proposed', 'cancelled']);
$check('valideur et date de validation effacés', [$field($DEM, $d, 'users_id_validate'), $field($DEM, $d, 'date_validate')], [0, null]);
$o = new $D();
$o->getFromDB($d);
$check('déjà proposée : refusé', $o->unvalidate()['ok'], false);

fake_reset();
$d  = demande(['statut' => 'validated']);
$a  = line(['plugin_printgestion_demandes_id' => $d, 'statut' => 'validated']);
$p  = demande(['statut' => 'proposed']);
$o  = new $D();
$o->getFromDB($d);
$r  = $o->unvalidate();
$check('une autre demande à valider pour ce client et ce site : refusé, rien ne change',
    [$r['ok'], str_contains($r['errors'][0], "la demande #$p est déjà à valider"), $field($DEM, $d, 'statut'), $field($LIN, $a, 'statut')],
    [false, true, 'validated', 'validated']);

// ═══ Demandes : rouvrir une annulée ══════════════════════════════════════════
echo "── Demande annulée : rouvrir ──\n";
fake_reset();
$d = demande(['statut' => 'proposed']);
$a = line(['plugin_printgestion_demandes_id' => $d]);
$b = line(['plugin_printgestion_demandes_id' => $d, 'toner_property' => 'tonercyan']);
$o = new $D();
$o->getFromDB($d);
$o->cancelDemande('Client parti en vacances');
$check('annulée : lignes annulées, bloquantes 30 jours (par défaut)', [$field($DEM, $d, 'statut'), $field($LIN, $a, 'statut'), $field($LIN, $a, 'is_reproposable')], ['cancelled', 'cancelled', 0]);
fake_expedition(['toner_property' => 'tonercyan']); // cyan commandé entre-temps
$o->getFromDB($d);
$r = $o->reopenDemande();
$check('rouverte « proposée », motif effacé', [$r['ok'], $field($DEM, $d, 'statut'), $field($DEM, $d, 'cancel_reason'), $field($DEM, $d, 'users_id_cancel')], [true, 'proposed', null, 0]);
$check('noir rouvert ; cyan commandé entre-temps : reste annulé, expliqué',
    [$field($LIN, $a, 'statut'), $field($LIN, $b, 'statut'), count($r['warnings']), str_contains($r['warnings'][0] ?? '', 'reste annulée')],
    ['proposed', 'cancelled', 1, true]);

fake_reset();
$d = demande(['statut' => 'cancelled']);
$a = line(['plugin_printgestion_demandes_id' => $d, 'statut' => 'cancelled', 'expeditions_id' => 5]);
$o = new $D();
$o->getFromDB($d);
$r = $o->reopenDemande();
$check('lignes parties en expédition : rien à rouvrir, renvoi vers l\'expédition', [$r['ok'], str_contains($r['errors'][0], 'Rouvrez plutôt l\'expédition')], [false, true]);

fake_reset();
$d = demande(['statut' => 'cancelled']);
line(['plugin_printgestion_demandes_id' => $d, 'statut' => 'cancelled']);
$p = demande(['statut' => 'proposed']);
$o = new $D();
$o->getFromDB($d);
$check('une autre demande à valider pour ce client et ce site : refusé', [$o->reopenDemande()['ok'], $field($DEM, $d, 'statut')], [false, 'cancelled']);

fake_reset();
$d = demande(['statut' => 'cancelled']);
$a = line(['plugin_printgestion_demandes_id' => $d, 'statut' => 'cancelled']);
fake_expedition([]);
$o = new $D();
$o->getFromDB($d);
$check('aucune cartouche libre : refusé, rien ne change', [$o->reopenDemande()['ok'], $field($DEM, $d, 'statut'), $field($LIN, $a, 'statut')], [false, 'cancelled', 'cancelled']);

// ═══ Mettre en demande d'envoi (Alertes) ═════════════════════════════════════
echo "── Mettre en demande d'envoi ──\n";
fake_reset();
fake_expedition(['printers_id' => 200, 'toner_property' => 'tonercyan']); // envoi en cours
$r = $D::addLines([
    ['printers_id' => 100, 'property' => 'tonerblack', 'level' => 60, 'days' => 90],
    ['printers_id' => 200, 'property' => 'tonerblack'],
    ['printers_id' => 200, 'property' => 'tonercyan'],
    ['printers_id' => 999, 'property' => 'tonerblack'],
]);
$check('deux toners du même site : une seule demande créée, notifiée une fois',
    [count(array_unique($r['added'])), count($r['created']), count(NotificationEvent::$raised)], [1, 1, 1]);
$check('toner pas encore critique (60 %) accepté, niveau gardé', $GLOBALS['DB']->request(['FROM' => $LIN, 'WHERE' => ['printers_id' => 100]])->current()['level_at_proposal'], 60);
$check('envoi en cours et imprimante inconnue : refusés, motif donné',
    [array_keys($r['refused']), str_contains($r['refused']['200|tonercyan'], 'en cours')], [['200|tonercyan', '999|tonerblack'], true]);
$r2 = $D::addLines([['printers_id' => 100, 'property' => 'tonerblack']]);
$check('déjà en demande : refusé (une ligne ouverte par toner)', array_keys($r2['refused']), ['100|tonerblack']);
$r3 = $D::addLines([['printers_id' => 100, 'property' => 'tonermagenta', 'locations_id' => 999]]);
$check('ajouté à la demande proposée existante ; lieu hors de celui de l\'imprimante écarté',
    [$r3['added']['100|tonermagenta'] ?? 0, $r3['created'], $field($LIN, $GLOBALS['DB']->insertId(), 'locations_id')],
    [reset($r['added']), [], 0]);

// ═══ « Reproposable tout de suite » ══════════════════════════════════════════
echo "── Annulation « reproposable tout de suite » ──\n";
fake_reset();
$d = demande([]);
$a = line(['plugin_printgestion_demandes_id' => $d]);
$o = new $D();
$o->getFromDB($d);
$o->cancelDemande('Doublon', true);
$check('demande annulée avec la case : ligne reproposable', $field($LIN, $a, 'is_reproposable'), 1);

fake_reset();
$d = demande([]);
$a = line(['plugin_printgestion_demandes_id' => $d]);
$b = line(['plugin_printgestion_demandes_id' => $d, 'toner_property' => 'tonercyan']);
$o = new $D();
$o->getFromDB($d);
$errors = $o->saveProposal(['delivery_mode' => 'direct', 'cancel_line' => [$a => 1], 'cancel_reproposable' => 1])['errors'];
$check('ligne annulée dans la fiche avec la case : reproposable, l\'autre intacte',
    [$errors, $field($LIN, $a, 'statut'), $field($LIN, $a, 'is_reproposable'), $field($LIN, $b, 'statut')], [[], 'cancelled', 1, 'proposed']);

fake_reset();
$d  = demande(['statut' => 'exported']);
$e1 = fake_expedition([]);
$a  = line(['plugin_printgestion_demandes_id' => $d, 'statut' => 'exported', 'expeditions_id' => $e1]);
$mass($E, 'pg_cancel', [$e1], ['pg_cancel_reason' => 'Doublon', 'pg_reproposable' => 1]);
$check('expédition annulée avec la case : sa ligne de demande reproposable', [$field($LIN, $a, 'statut'), $field($LIN, $a, 'is_reproposable')], ['cancelled', 1]);
$mass($E, 'pg_reopen', [$e1], ['pg_cancel_reason' => 'Erreur']);
$check('rouverte : la ligne redevient bloquante normale', [$field($LIN, $a, 'statut'), $field($LIN, $a, 'is_reproposable')], ['exported', 0]);

echo "── Journal ──\n";
$check('aucune erreur technique journalisée', PluginPrintgestionLogger::$errors, []);

echo $FAILURES === 0 ? "Tous les tests passent.\n" : "$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
