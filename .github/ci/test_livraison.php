<?php
/**
 * Toner → livraison sur la base simulée (fakeglpi.php) : ce qui écrit.
 *
 *   - pose détectée sur une commande encore en attente : gardée, alerte « posée avant l'envoi » (une seule), tranchée au
 *     départ ; envoi parti : clos ; réglage éteint : comme avant ;
 *   - « Marquer posée » : la pose est notée (veille levée, cycle repris) ;
 *   - masquage : « définitivement » refusé sur une commande, masquage retiré quand le problème est réglé ou que le
 *     toner devient critique ;
 *   - mails qui suivent une commande : choix gardés, envoyés une seule fois, aussi après « Renvoyer aux Achats » ;
 *   - livraison annoncée avant le départ : signalée, jamais constatée ;
 *   - emplacement renommé : envoi rattaché au nouveau nom, sinon clos s'il était parti ;
 *   - pages de suivi publiques : numéros inconnus en retrait, plafond réglable.
 *
 * Usage : php test_livraison.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('FAKE_REAL_SNMP', true);
require __DIR__ . '/fakeglpi.php';
$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
fake_load_plugin($inc);
// Expressions SQL (MAX, COUNT) : la base simulée les ignore, la ligne reste comptée.
if (!class_exists('Glpi\DBAL\QueryExpression')) {
    eval('namespace Glpi\DBAL; class QueryExpression { public function __construct(public string $expression) {} }');
}
foreach (['snmpmapping', 'snmprule', 'snmpadapter', 'tonerreading', 'publictracking'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

/** Notifications : actives, parties, notées. */
class PluginPrintgestionNotify {
    static function repairTemplates(string $event = ''): void {}
    public static array $raised = [];
    static function isActive(string $itemtype, string $event): bool { return true; }
    static function ensureDocumentLink(CommonDBTM $item, int $documents_id): void {}
    static function raise(CommonDBTM $item, string $event, array $options = []): array {
        self::$raised[] = $event . '#' . $item->getID();
        return ['ok' => true, 'sent' => 1, 'error' => '', 'reason' => ''];
    }
}

$FAILURES = 0;
$check    = fake_check();
$E        = 'PluginPrintgestionExpedition';
$M        = 'PluginPrintgestionPrioritymute';
$PO       = 'PluginPrintgestionPurchaseorder';
$EXP      = 'glpi_plugin_printgestion_expeditions';
$field    = static fn(string $table, int $id, string $f) => $GLOBALS['DB']->row($table, $id)[$f] ?? null;
$reset    = static function (): void {
    fake_reset();
    $GLOBALS['DB']->tables['glpi_plugin_printgestion_priority_mutes'] = [];
    (new ReflectionProperty('PluginPrintgestionPrioritymute', 'active'))->setValue(null, null);
    PluginPrintgestionNotify::$raised = [];
};
$early = static fn() => array_values(array_filter($GLOBALS['DB']->tables['glpi_plugin_printgestion_alerts'], static fn(array $a) => $a['alert_type'] === 'early_install'));

echo "── Pose avant l'envoi ──\n";
$reset();
$pending = fake_expedition([]);
$check('commande en attente, pose détectée : gardée, alerte « posée avant l\'envoi »',
    [$E::markInstalledOnDetection(100, 'tonerblack', '2026-11-07 00:00:00', 92), $field($EXP, $pending, 'statut'), count($early()), $early()[0]['level_percent'] ?? null],
    ['early', 'pending', 1, 92]);
$E::markInstalledOnDetection(100, 'tonerblack', '2026-11-08 00:00:00', 93);
$check('détectée une seconde fois : toujours une seule alerte ouverte', count($early()), 1);
$check('l\'envoi part (la commande est gardée) : question tranchée',
    [$E::markShipped($pending, 'gls', '12345678'), (int) $early()[0]['is_resolved']], [true, 1]);
$check('envoi parti, pose détectée : clos', [$E::markInstalledOnDetection(100, 'tonerblack', '2026-11-09 00:00:00', 95), $field($EXP, $pending, 'statut')], ['installed', 'installed']);
$reset();
PluginPrintgestionConfig::$values['early_install_alert'] = 0;
$pending = fake_expedition([]);
$check('réglage éteint : la commande en attente est close comme avant', [$E::markInstalledOnDetection(100, 'tonerblack', '2026-11-07 00:00:00', 90), $field($EXP, $pending, 'statut'), count($early())], ['installed', 'installed', 0]);
$reset();
$pending = fake_expedition([]);
$E::markInstalledOnDetection(100, 'tonerblack', '2026-11-07 00:00:00', 92);
$check('commande annulée : l\'alerte « posée avant l\'envoi » se résout', [$E::cancel($pending, 'Posée avec le stock du client'), (int) $early()[0]['is_resolved']], [true, 1]);
// Base où le type d'alerte manque (SQL strict) : l'insertion échoue, la détection continue comme avant.
$reset();
$GLOBALS['DB'] = new class extends FakeDB {
    public function insert(string $table, array $row): bool {
        if ($table === 'glpi_plugin_printgestion_alerts' && ($row['alert_type'] ?? '') === 'early_install') {
            throw new RuntimeException("(1265) Data truncated for column 'alert_type'");
        }
        return parent::insert($table, $row);
    }
};
$GLOBALS['DB']->tables = ['glpi_plugin_printgestion_expeditions' => [], 'glpi_plugin_printgestion_alerts' => [], 'glpi_plugin_printgestion_demandelines' => [], 'glpi_plugin_printgestion_demandes' => []];
$pending = fake_expedition([]);
$check('alerte « posée avant l\'envoi » impossible à écrire : la commande est close comme avant, erreur journalisée',
    [$E::markInstalledOnDetection(100, 'tonerblack', '2026-11-07 00:00:00', 92), $field($EXP, $pending, 'statut'), count(PluginPrintgestionLogger::$errors)],
    ['installed', 'installed', 1]);
PluginPrintgestionLogger::$errors = [];

echo "── Marquer posée ──\n";
$reset();
$shipped = fake_expedition(['statut' => 'shipped', 'printers_id' => 200, 'toner_property' => 'tonercyan']);
$check('pose confirmée : notée (veille « Ne plus alerter » levée, cycle repris de la pose)',
    [$E::markInstalledManually($shipped)['ok'], PluginPrintgestionAlert::$installs], [true, ['200|tonercyan']]);

echo "── Masquages ──\n";
$reset();
$stale = fake_expedition(['date_alert' => '2026-10-20 09:00:00']);
$check('« Définitivement » refusé : commande sans nouvelles, livraison en retard, posée avant l\'envoi',
    [$M::allowsForever('stale_order'), $M::allowsForever('late_delivery'), $M::allowsForever('early_install'), $M::allowsForever('wrong_printer'), $M::mute('stale_order', $stale, 0)],
    [false, false, false, true, false]);
$check('pour une durée : accepté', $M::mute('stale_order', $stale, 7), true);
$GLOBALS['DB']->tables['glpi_plugin_printgestion_purchaseorders'][] = ['id' => 1, 'group_id' => 'G1', 'status' => 'sent'];
$check('commande toujours sans nouvelles : masquage gardé', [$M::cleanup('2026-11-07 11:00:00'), count($M::getActive())], [0, 1]);
$GLOBALS['DB']->tables['glpi_plugin_printgestion_alertviews'] = [['printers_id' => 100, 'toner_property' => 'tonerblack', 'status' => 'critical']];
$check('le toner devient critique : masquage levé, la carte revient', [$M::cleanup('2026-11-07 12:00:00'), count($M::getActive())], [1, 0]);
$reset();
$late = fake_expedition(['statut' => 'shipped', 'date_shipped' => '2026-10-20 09:00:00', 'transport_carrier' => 'gls']);
$M::mute('late_shipment', $late, 30);
$E::markInstalledManually($late);
$check('cartouche posée : plus de problème, masquage retiré (un prochain retard se verra)', [$M::cleanup('2026-11-07 12:00:00'), count($M::getActive())], [1, 0]);

echo "── Mails qui suivent une commande ──\n";
$reset();
$order = $PO::record('G9', $PO::SOURCE_DIRECT, 0, [['printers_id' => 100, 'property' => 'tonerblack', 'printer_name' => 'IMP', 'client' => 'Client A', 'level' => 5]], true, false);
$check('choix cochés gardés avec la commande', [$field('glpi_plugin_printgestion_purchaseorders', $order, 'send_planif'), $field('glpi_plugin_printgestion_purchaseorders', $order, 'send_courtesy')], [1, 0]);
$check('pas encore transmise : aucun mail qui suit', $PO::sendFollowUps($order), []);
$GLOBALS['DB']->update('glpi_plugin_printgestion_purchaseorders', ['status' => 'sent'], ['id' => $order]);
$PO::sendFollowUps($order);
$PO::sendFollowUps($order);
$PO::sendFollowUps($order, true, true);
$check('« Renvoyer aux Achats » réussi : la planification part, une seule fois (renvois, doubles clics)', PluginPrintgestionNotify::$raised, ["purchaseorder_planif#$order"]);
$reset();
PluginPrintgestionConfig::$values['resend_followups'] = 0;
$order = $PO::record('G8', $PO::SOURCE_DIRECT, 0, [['printers_id' => 100, 'property' => 'tonerblack']], true, true);
$GLOBALS['DB']->update('glpi_plugin_printgestion_purchaseorders', ['status' => 'sent'], ['id' => $order]);
$check('réglage éteint : un renvoi n\'envoie rien de plus', [$PO::sendFollowUps($order), PluginPrintgestionNotify::$raised], [[], []]);

echo "── Livraison avant le départ ──\n";
$reset();
$exp = fake_expedition(['statut' => 'shipped', 'date_shipped' => '2026-11-05 15:00:00', 'transport_carrier' => 'gls', 'tracking_warning' => null]);
$D   = 'PluginPrintgestionDelivery';
$check('GLS annonce une livraison le 28/10 pour un départ le 05/11 : rien de constaté, signalé',
    [$D::markDelivered($exp, $D::SOURCE_GLS, '2026-10-28 11:00:00'), $field($EXP, $exp, 'statut'), str_starts_with((string) $field($EXP, $exp, 'tracking_warning'), 'GLS annonce une livraison le 28/10/2026')],
    [false, 'shipped', true]);
$check('vraie livraison ensuite : constatée, l\'avertissement tombe',
    [$D::markDelivered($exp, $D::SOURCE_GLS, '2026-11-06 11:00:00'), $field($EXP, $exp, 'statut'), $field($EXP, $exp, 'tracking_warning')], [true, 'delivered', null]);
$exp2 = fake_expedition(['printers_id' => 200, 'statut' => 'shipped', 'date_shipped' => '2026-11-05 15:00:00']);
$check('confirmation à la main : jamais mise en doute', $D::markDelivered($exp2, $D::SOURCE_MANUAL, '2026-10-28 11:00:00'), true);

echo "── Emplacement renommé ──\n";
$reset();
$GLOBALS['DB']->tables['glpi_printers_cartridgeinfos'] = [
    ['printers_id' => 100, 'property' => 'tonerblack', 'value' => '80'],
    ['printers_id' => 100, 'property' => 'tonercyan', 'value' => '50'],
];
$GLOBALS['DB']->tables['glpi_printers'][0]['manufacturers_id'] = 0;
$GLOBALS['DB']->tables['glpi_plugin_printgestion_toner_readings'] = [];
$renamed  = fake_expedition(['toner_property' => 'Toner Noir', 'statut' => 'shipped', 'date_alert' => '2026-10-01 09:00:00']);
$vanished = fake_expedition(['toner_property' => 'Toner Magenta', 'statut' => 'delivered', 'date_alert' => '2026-10-01 09:00:00', 'date_delivered' => '2026-10-03 09:00:00']);
$waiting  = fake_expedition(['toner_property' => 'Toner Jaune', 'statut' => 'pending', 'date_alert' => '2026-10-01 09:00:00']);
$present  = fake_expedition(['printers_id' => 100, 'toner_property' => 'tonercyan', 'statut' => 'shipped', 'date_alert' => '2026-10-01 09:00:00']);
PluginPrintgestionSnmpadapter::resetCache();
$check('premier passage sans l\'emplacement : absence notée, rien de rattaché ni de clos',
    [$E::reconcileOrphanSlots('2026-10-20 10:00:00'), $field($EXP, $renamed, 'slot_missing_since'), $field($EXP, $vanished, 'statut'), $field($EXP, $present, 'slot_missing_since')],
    [['attached' => 0, 'closed' => 0], '2026-10-20 10:00:00', 'delivered', null]);
// Un inventaire incomplet : l'emplacement « Toner Magenta » revient, son absence s'efface.
$GLOBALS['DB']->tables['glpi_printers_cartridgeinfos'][] = ['printers_id' => 100, 'property' => 'Toner Magenta', 'value' => '40'];
PluginPrintgestionSnmpadapter::resetCache();
$E::reconcileOrphanSlots('2026-10-25 10:00:00');
$check('l\'emplacement revient : son absence s\'efface (un inventaire manqué ne ferme rien)', $field($EXP, $vanished, 'slot_missing_since'), null);
array_pop($GLOBALS['DB']->tables['glpi_printers_cartridgeinfos']);
PluginPrintgestionSnmpadapter::resetCache();
$E::reconcileOrphanSlots('2026-10-26 10:00:00');
$check('absent depuis 18 jours : rattaché au nom qui l\'a remplacé ; absent depuis 12 jours (revenu entre-temps) : rien encore',
    [$E::reconcileOrphanSlots('2026-11-07 10:00:00'), $field($EXP, $renamed, 'toner_property'), $field($EXP, $vanished, 'statut')],
    [['attached' => 1, 'closed' => 0], 'tonerblack', 'delivered']);
$check('quatorze jours d\'absence continue : clos s\'il était parti sans remplaçant ; en attente ou présent : laissé',
    [$E::reconcileOrphanSlots('2026-11-10 10:00:00'), $field($EXP, $vanished, 'statut'), $field($EXP, $waiting, 'statut'), $field($EXP, $present, 'statut')],
    [['attached' => 0, 'closed' => 1], 'installed', 'pending', 'shipped']);
$check('le nouvel emplacement est verrouillé par l\'envoi rattaché', isset(PluginPrintgestionGuard::evaluate([['printers_id' => 100, 'property' => 'tonerblack']])['100|tonerblack']), true);
$check('rattachement noté dans l\'expédition', str_contains((string) $field($EXP, $renamed, 'notes'), 'envoi rattaché à « tonerblack »'), true);

echo "── Pages de suivi publiques ──\n";
$reset();
$now = '2026-11-07 10:00:00';
$ids = [];
foreach ([
    ['transport_number' => 'AAAA1111', 'date_shipped' => '2026-11-01 09:00:00', 'public_checked_at' => '2026-11-07 08:00:00', 'public_misses' => 0, 'public_next_at' => null],
    ['transport_number' => 'BBBB2222', 'date_shipped' => '2026-11-06 09:00:00', 'public_checked_at' => '2026-11-07 08:00:00', 'public_misses' => 0, 'public_next_at' => null],
    ['transport_number' => 'CCCC3333', 'date_shipped' => '2026-11-06 10:00:00', 'public_checked_at' => null, 'public_misses' => 0, 'public_next_at' => null],
    ['transport_number' => 'DDDD4444', 'date_shipped' => '2026-11-06 11:00:00', 'public_checked_at' => '2026-11-06 08:00:00', 'public_misses' => 2, 'public_next_at' => '2026-11-08 08:00:00'],
    ['transport_number' => 'EEEE5555', 'date_shipped' => '2026-11-05 11:00:00', 'public_checked_at' => '2026-11-05 08:00:00', 'public_misses' => 1, 'public_next_at' => '2026-11-06 08:00:00'],
] as $i => $row) {
    $ids[] = fake_expedition($row + ['printers_id' => 300 + $i, 'statut' => 'shipped', 'transport_carrier' => 'gls']);
}
$check('jamais lu d\'abord, puis les moins récemment lus, les plus récents en tête ; numéro inconnu en retrait, relu à son heure',
    array_map(static fn(array $r) => $r['transport_number'], PluginPrintgestionPublictracking::candidates($now)),
    ['CCCC3333', 'BBBB2222', 'AAAA1111', 'EEEE5555']);
for ($i = 0; $i < 20; $i++) {
    fake_expedition(['printers_id' => 400 + $i, 'statut' => 'transit', 'transport_carrier' => 'ups', 'transport_number' => '1Z' . $i, 'date_shipped' => '2026-11-06 09:00:00']);
}
PluginPrintgestionConfig::$values['public_tracking_max'] = 10;
$check('plafond par passage réglable', count(PluginPrintgestionPublictracking::candidates($now)), 10);

echo "── Journal ──\n";
$check('aucune erreur technique journalisée', PluginPrintgestionLogger::$errors, []);

echo $FAILURES === 0 ? "Tous les tests passent.\n" : "$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
