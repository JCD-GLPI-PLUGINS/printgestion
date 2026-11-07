<?php
/**
 * Tests de l'annulation d'une expédition depuis le tableau Expéditions et de son effet sur la commande, sans GLPI
 * (base simulée : fakeglpi.php).
 *
 *   - action de masse « Annuler l'expédition… » : motif obligatoire, droit et périmètre client vérifiés à chaque
 *     ligne, expédition posée ou déjà annulée laissée telle quelle, motif ajouté aux notes, alertes recalculées ;
 *   - commande non transmise aux Achats dont toutes les expéditions sont annulées : plus listée, jamais renvoyée ;
 *     annulée en partie : encore listée, avec le nombre de lignes annulées (le renvoi reprend le fichier d'origine).
 *
 * Usage : php test_cancel.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeglpi.php';
fake_load_plugin(rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\'));

$FAILURES = 0;
$check    = fake_check();
$E        = 'PluginPrintgestionExpedition';
$P        = 'PluginPrintgestionPurchaseorder';
$EXP      = 'glpi_plugin_printgestion_expeditions';

$reset = static function (): void {
    global $DB;
    fake_reset();
    // Commande A (4 cartouches de l'imprimante 100), non transmise aux Achats.
    fake_expedition(['id' => 1, 'group_id' => 'A', 'toner_property' => 'tonerblack', 'notes' => 'Note existante']);
    fake_expedition(['id' => 2, 'group_id' => 'A', 'toner_property' => 'tonercyan']);
    fake_expedition(['id' => 3, 'group_id' => 'A', 'toner_property' => 'tonermagenta', 'statut' => 'shipped']);
    fake_expedition(['id' => 4, 'group_id' => 'A', 'toner_property' => 'toneryellow', 'statut' => 'installed']);
    // Commande B (1 cartouche, imprimante 200), non transmise.
    fake_expedition(['id' => 5, 'group_id' => 'B', 'printers_id' => 200]);
    // Expédition d'un autre client.
    fake_expedition(['id' => 6, 'group_id' => 'C', 'printers_id' => 300, 'entities_id' => 99]);
    $DB->tables['glpi_plugin_printgestion_purchaseorders'] = [
        ['id' => 100, 'group_id' => 'A', 'status' => 'failed', 'nb_lines' => 4, 'date_creation' => '2026-11-07 08:00:00'],
        ['id' => 101, 'group_id' => 'B', 'status' => 'pending', 'nb_lines' => 1, 'date_creation' => '2026-11-07 09:00:00'],
        ['id' => 102, 'group_id' => 'D', 'status' => 'sent', 'nb_lines' => 2, 'date_creation' => '2026-11-07 10:00:00'],
    ];
};
$statut = static function (int $id) use ($EXP): string {
    global $DB;
    return (string) $DB->row($EXP, $id)['statut'];
};
$run = static function (array $ids, string $reason, array $extra = []) use ($E): MassiveAction {
    $ma = new MassiveAction('pg_cancel', ['pg_cancel_reason' => $reason] + $extra);
    $E::processMassiveActionsForOneItemtype($ma, new $E(), $ids);
    return $ma;
};

echo "── Action « Annuler l'expédition… » ──\n";
$reset();
$check('proposée à qui a le droit de modifier les expéditions', in_array($E . ':pg_cancel', array_keys((new $E())->getSpecificMassiveActions()), true), true);
Session::$can_update = false;
$check('absente sans ce droit', (new $E())->getSpecificMassiveActions(), []);

ob_start();
$shown = $E::showMassiveActionsSubForm(new MassiveAction('pg_cancel', []));
$form  = ob_get_clean();
$check('fenêtre : motif obligatoire, rappel que les Achats ne sont pas prévenus, case « reproposable »',
    [$shown, (bool) preg_match("/<textarea[^>]*name='pg_cancel_reason'[^>]*required/", $form), str_contains($form, 'Les Achats ne sont pas prévenus'), str_contains($form, "name='pg_reproposable'")],
    [true, true, true, true]);

$reset();
$ma = $run([1, 2], '   ');
$check('motif vide : rien n\'est annulé', [$ma->done, $statut(1), $statut(2)], [[1 => 'ko', 2 => 'ko'], 'pending', 'pending']);

$reset();
$ma = $run([1, 3, 4, 6, 999], 'Client a déjà reçu la cartouche');
$check('en attente et expédiée : annulées ; posée : refusée ; autre client et inexistante : sans droit',
    $ma->done, [1 => 'ok', 3 => 'ok', 4 => 'ko', 6 => 'noright', 999 => 'noright']);
$check('statuts après coup', [$statut(1), $statut(3), $statut(4), $statut(6)], ['cancelled', 'cancelled', 'installed', 'pending']);
$check('la posée est expliquée', $ma->messages, ['Expédition #4 déjà posée : non modifiée.']);
$notes = (string) $DB->row($EXP, 1)['notes'];
$check('motif ajouté aux notes existantes, avec l\'auteur', (bool) preg_match('/^Note existante\nAnnulée le .+ par Technicien : Client a déjà reçu la cartouche$/', $notes), true);
$check('alertes de l\'imprimante recalculées une fois', PluginPrintgestionAlertview::$rebuilt, [100]);

$reset();
$run([1], 'Doublon');
$ma = $run([1], 'Doublon');
$check('déjà annulée : non modifiée, expliqué', [$ma->done, $ma->messages], [[1 => 'ko'], ['Expédition #1 déjà annulée : non modifiée.']]);

$reset();
Session::$can_update = false;
$ma = $run([1], 'Sans droit');
$check('sans droit de modification : rien n\'est annulé', [$ma->done, $statut(1)], [[1 => 'noright'], 'pending']);

echo "── Commande non transmise aux Achats ──\n";
$reset();
$listed = static fn() => array_map(static fn(array $o) => [$o['id'], $o['nb_cancelled']], $P::getNotSentForSession());
$check('avant annulation : A et B à renvoyer, D déjà transmise', $listed(), [[100, 0], [101, 0]]);
$run([1, 2], 'Mauvaise référence');
$check('A annulée en partie : encore à renvoyer, 2 lignes annulées signalées', $listed(), [[100, 2], [101, 0]]);
$check('A pas entièrement annulée (une expédition en cours, une posée)', $P::isFullyCancelled('A'), false);
$run([5], 'Imprimante retirée');
$check('B entièrement annulée : plus à renvoyer', $listed(), [[100, 2]]);
$check('B entièrement annulée', $P::isFullyCancelled('B'), true);
$sent = $P::send(101);
$check('B : le renvoi aux Achats est refusé, rien n\'est envoyé', [$sent['ok'], $sent['already']], [false, true]);
$check('B : sa transmission reste telle quelle', (string) $DB->row('glpi_plugin_printgestion_purchaseorders', 101)['status'], 'pending');
$check('commande sans expédition : pas « entièrement annulée »', $P::isFullyCancelled('Z'), false);
$check('aucune erreur technique journalisée', PluginPrintgestionLogger::$errors, []);

echo $FAILURES === 0 ? "Tous les tests passent.\n" : "$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
