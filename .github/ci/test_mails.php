<?php
/**
 * Modèles de mail du plugin (1.0.7), sur la base simulée :
 *   - les vingt modèles : neutres (ni société, ni image), balises attendues, conditions fermées, version texte lisible ;
 *   - les textes livrés avant : reconnus par leur empreinte, même encodés ou coupés autrement par GLPI ;
 *   - « Mettre à jour » : un texte d'avant est remplacé sur place, dans tous ses exemplaires ; un texte modifié est gardé ;
 *     relancé, rien ne change ; un modèle absent ne fait rien échouer ;
 *   - « Reprendre le nouveau modèle » ;
 *   - modèle supprimé ou vidé : remis avec le texte du plugin et relié, à l'envoi comme par « Mettre à jour ».
 *
 * Usage : php test_mails.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeinstall.php';
require_once $inc . '/mailtemplate.class.php';
require_once dirname($inc) . '/hook.php';

$FAILURES = 0;
$check    = fake_check();
$M        = 'PluginPrintgestionMailtemplate';
$N        = 'PluginPrintgestionNotify';
$defs     = plugin_printgestion_template_definitions();

// ── Les textes ────────────────────────────────────────────────────────────────
$tags = [
    'gabarit_planif'         => ['client', 'printer', 'toner', 'levelpercent', 'days', 'cartridge', 'contract'],
    'gabarit_planif_group'   => ['client', 'printer', 'contract', 'count', 'cartridges_list'],
    'gabarit_achat'          => ['count', 'client'],
    'gabarit_commercial'     => ['client', 'printer', 'toner', 'levelpercent', 'days', 'cartridges_list'],
    'gabarit_suivi'          => ['client', 'printer', 'toner', 'carrier', 'tracking'],
    'gabarit_rappel'         => ['cartridges_list'],
    'gabarit_courtoisie'     => ['printers_list'],
    'gabarit_transfert'      => ['author', 'client', 'printer', 'location', 'toner', 'levelpercent', 'days', 'cartridge', 'comment', 'cartridges_list'],
    'gabarit_compteurs'      => ['client', 'period', 'count', 'printers_list'],
    'gabarit_releve_client'  => ['printers_list', 'link'],
    'gabarit_releve_relance' => ['printers_list'],
    'gabarit_lien_code'      => ['code'],
    'gabarit_lien'           => ['client', 'link', 'expires'],
    'demande_proposed'       => ['demande.name', 'demande.id', 'demande.status', 'demande.entity', 'demande.site', 'demande.deliverymode', 'demande.url', 'line.printer', 'line.toner', 'line.cartridge', 'line.quantity', 'line.contract'],
    'agent_silent'           => ['alert.entity', 'alert.days', 'probe.url', 'probe.name', 'probe.entity', 'probe.host', 'probe.lastcontact', 'probe.version', 'probes.more'],
    'printer_silent'         => ['alert.entity', 'alert.days', 'printer.url', 'printer.name', 'printer.ip', 'printer.entity', 'printer.reason', 'printer.lastinventory', 'printer.probe', 'printers.more', 'collect.url'],
    'probe_error'            => ['alert.entity', 'error.probe', 'error.where', 'error.why', 'error.since', 'errors.more', 'probe.url', 'probe.name', 'probe.entity', 'probes.more'],
    'purchaseorder_not_sent' => ['order.date', 'order.author', 'order.source', 'order.lines', 'order.attempts', 'order.error', 'order.url'],
];
$tags['demande_stale']    = [...$tags['demande_proposed'], 'demande.days'];
$tags['demande_exported'] = $tags['demande_proposed'];
$used = static function (string $html): array {
    preg_match_all('/##([a-z][a-z_.]*)##/', $html, $m);
    $out = array_values(array_unique(array_map(static fn(string $tag): string => str_replace('printgestion.', '', $tag), $m[1])));
    sort($out);
    return $out;
};
$sorted = static function (array $list): array { sort($list); return $list; };
$check('vingt modèles, chacun avec les balises attendues et aucune autre', array_map(static fn(array $def): array => $used($def['html']), $defs), array_replace($defs, array_map($sorted, $tags)));

$bad = [];
foreach ($defs as $key => $def) {
    $all  = $def['name'] . $def['subject'] . $def['html'];
    $text = $M::text($def['html']);
    foreach ([
        'société ou support'      => preg_match('/Groupe|Support/i', $all),
        'image'                   => preg_match('/<img|background-image|url\(/i', $all),
        'adresse externe'         => preg_match('~https?://~i', $all),
        'emoji'                   => preg_match('/[\x{2600}-\x{27BF}\x{1F000}-\x{1FAFF}]/u', $all),
        'pied absent'             => (int) !str_contains($def['html'], 'Message envoyé automatiquement par GLPI.'),
        'HTML dans le texte'      => preg_match('/<[a-z\/]|&[a-z#0-9]+;/i', $text),
        'adresse du bouton'       => (int) (str_contains($def['html'], 'bgcolor="#fec95c"') && !preg_match('/ : ##[a-z.]+##/', $text)),
        'condition non fermée'    => (int) (preg_match_all('/##IF[a-z]/', $all) !== preg_match_all('/##ENDIF/', $all) || preg_match_all('/##ELSE/', $all) !== preg_match_all('/##ENDELSE/', $all)),
        'boucle non fermée'       => (int) (preg_match_all('/##FOREACH/', $all) !== preg_match_all('/##ENDFOREACH/', $all)),
        'empreinte'               => (int) ($def['previous'] === [] || preg_grep('/^[0-9a-f]{40}$/', $def['previous'], PREG_GREP_INVERT) !== [] || in_array($M::fingerprint($def['subject'], $def['html']), $def['previous'], true)),
    ] as $what => $found) {
        if ($found) {
            $bad[] = "$key : $what";
        }
    }
}
$check('neutres, version texte propre, conditions fermées, empreintes des textes d\'avant', $bad, []);
$prints = array_merge(...array_column($defs, 'previous'));
$check('une empreinte ne vaut que pour un modèle', count($prints), count(array_unique($prints)));

// ── Les textes livrés avant ───────────────────────────────────────────────────
$old = [
    'purchaseorder_not_sent' => [
        '[Print Gestion] Commande non transmise aux Achats depuis ##order.hours## h (##order.lines## ligne(s))',
        '<p><strong>Une commande de cartouches est enregistrée dans GLPI mais n\'a pas été transmise aux Achats.</strong></p>'
            . '<p>Les cartouches restent verrouillées : sans renvoi, elles ne seront ni commandées ni proposées à nouveau.</p>'
            . '<p>Enregistrée le ##order.date## par ##order.author## (##order.source##, ##order.lines## ligne(s)) — ##order.attempts## tentative(s), dernière erreur : ##order.error##</p>'
            . '<p><a href="##order.url##">Ouvrir l\'écran Expéditions et cliquer « Renvoyer aux Achats »</a></p>',
    ],
    'printer_silent' => [
        '[Print Gestion] ##printers.count## imprimante(s) ne remontent plus : ##alert.entity##',
        '<p>Chez ##alert.entity##, ces imprimantes ne remontent plus alors que leur sonde contacte GLPI (seuil : ##alert.days## jours) :</p>'
            . '<ul>##FOREACHprinters##<li><a href="##printer.url##">##printer.name##</a> (##printer.ip##) — ##printer.reason## — dernier inventaire réseau : ##printer.lastinventory## — sonde ##printer.probe##</li>##ENDFOREACHprinters##</ul>'
            . '<p>Causes habituelles : imprimante éteinte ou remplacée, adresse IP changée, SNMP désactivé ou communauté modifiée. Une imprimante qui ne remonte plus ne déclenche aucune alerte toner.</p>'
            . '<p><a href="##collect.url##">Contrôle de la remontée</a></p>',
    ],
];
$known = [];
foreach ($old as $key => [$subject, $html]) {
    foreach ([$html, htmlspecialchars($html), str_replace('<p', "\r\n  <p", $html), str_replace("'", '&#39;', $html)] as $variant) {
        $known[] = in_array($M::fingerprint($subject, $variant), $defs[$key]['previous'], true);
    }
    $known[] = in_array($M::fingerprint($subject, str_replace('Achats', 'achats de Camille', $html) . '.'), $defs[$key]['previous'], true);
}
$check('texte d\'avant reconnu tel quel, encodé, recoupé ; un mot changé : plus reconnu', $known, [true, true, true, true, false, true, true, true, true, false]);

// ── Installation neuve, puis mise à jour ──────────────────────────────────────
$TR = 'glpi_notificationtemplatetranslations';
$NT = 'glpi_notificationtemplates';
fake_install_reset();
$DB->tables += [SchemaDB::CONFIGS => [['id' => 1] + SchemaDB::columns(SchemaDB::CONFIGS)], $NT => [], $TR => [], 'glpi_notifications' => [], 'glpi_notifications_notificationtemplates' => [], 'glpi_notificationtargets' => []];
// Comme plugin_printgestion_install() : les circuits, puis les trois cibles qui créent elles-mêmes leurs modèles.
class PluginPrintgestionAgentalert { const TYPE_AGENT = 'agent_silent'; const TYPE_PRINTER = 'printer_silent'; const TYPE_PROBE = 'probe_error'; }
foreach (['demande' => 'Demande', 'agentalert' => 'Agentalert', 'purchaseorder' => 'Purchaseorder'] as $file => $class) {
    eval('?>' . str_replace("class PluginPrintgestionNotificationTarget{$class} ", "class RealTarget{$class} ", (string) file_get_contents("{$inc}/notificationtarget{$file}.class.php")));
}
$install = static function (): void {
    PluginPrintgestionNotify::ensureSchema();
    plugin_printgestion_create_templates();
    PluginPrintgestionNotify::install();
    RealTargetDemande::install();
    RealTargetAgentalert::install();
    RealTargetPurchaseorder::install();
};
$install();
$states = static fn(): array => array_map([$M, 'state'], $N::mailDefs());
$config = $DB->tables[SchemaDB::CONFIGS][0];
$ids    = array_column(array_map(static fn(string $key, array $def): array => [$key, $def['id']], array_keys($defs), $N::mailDefs()), 1, 0);
$check('base neuve : vingt modèles et leurs vingt notifications, au texte actuel, numéro des circuits dans la configuration', [
    array_unique($states()), count($DB->tables[$NT]), count($DB->tables['glpi_notifications']),
    array_diff_assoc(array_filter($config, static fn(string $field): bool => str_starts_with($field, 'gabarit_'), ARRAY_FILTER_USE_KEY), $ids),
], [['gabarit_planif' => 'current'], 20, 20, []]);
// Base de l'essai qui suit : sans les modèles de deux événements.
foreach (['purchaseorder_not_sent', 'printer_silent'] as $key) {
    $DB->delete($NT, ['id' => $ids[$key]]);
    $DB->delete($TR, ['notificationtemplates_id' => $ids[$key]]);
}
$DB->delete('glpi_notifications', ['event' => 'purchaseorder_not_sent']);

$template = static function (string $key, string $subject, string $html, string $name = '', string $language = '') use ($defs): int {
    $id = (new NotificationTemplate())->add(['name' => $name !== '' ? $name : $defs[$key]['name'], 'itemtype' => 'PluginPrintgestionPurchaseorder', 'comment' => PluginPrintgestionNotify::COMMENT]);
    (new NotificationTemplateTranslation())->add(['notificationtemplates_id' => $id, 'language' => $language, 'subject' => $subject, 'content_html' => $html, 'content_text' => 'ancien']);
    return $id;
};
[$subject, $html] = $old['purchaseorder_not_sent'];
$first    = $template('purchaseorder_not_sent', $subject, $html);
$second   = $template('purchaseorder_not_sent', $subject, $html, '', 'fr_FR');
$modified = $template('purchaseorder_not_sent', $subject, $html . '<p>Notre logo</p>');
$copy     = $template('purchaseorder_not_sent', $subject, $html, 'Commande non transmise (copie)');
$other    = $template('purchaseorder_not_sent', $subject, $html, 'Copie jamais choisie');
$empty    = (new NotificationTemplate())->add(['name' => $defs['printer_silent']['name'], 'itemtype' => 'PluginPrintgestionAgentalert', 'comment' => PluginPrintgestionNotify::COMMENT]);
$notification = (new Notification())->add(['name' => 'x', 'itemtype' => 'PluginPrintgestionPurchaseorder', 'event' => 'purchaseorder_not_sent', 'is_active' => 1]);
(new Notification_NotificationTemplate())->add(['notifications_id' => $notification, 'mode' => 'mailing', 'notificationtemplates_id' => $copy]);
// Modèle français d'avant, auquel l'administrateur a ajouté sa traduction par défaut.
$both = $template('purchaseorder_not_sent', $subject, $html, '', 'fr_FR');
(new NotificationTemplateTranslation())->add(['notificationtemplates_id' => $both, 'language' => '', 'subject' => 'Le nôtre', 'content_html' => '<p>Le nôtre</p>', 'content_text' => 'Le nôtre']);
$row  = static fn(int $id): array => $M::translation($id);
$rows = count($DB->tables[$TR]);
$check('avant : la copie choisie est le modèle suivi, le modèle sans texte est dit absent', [$N::mailDefs()['purchaseorder_not_sent']['id'], $states()['purchaseorder_not_sent'], $states()['printer_silent']], [$copy, 'previous', 'missing']);
$count = plugin_printgestion_upgrade_default_templates();
$check('mise à jour : tous les exemplaires au texte d\'avant, sur place, langue gardée', [
    $count, array_map(static fn(int $id): bool => $row($id)['content_html'] === $defs['purchaseorder_not_sent']['html'] && !str_contains($row($id)['content_text'], '<') && $row($id)['content_text'] !== 'ancien', [$first, $second, $copy]), $row($second)['language'], count($DB->tables[$TR]) - $rows,
], [4, [true, true, true], 'fr_FR', 0]);
$check('texte modifié, copie jamais choisie : gardés', [str_contains($row($modified)['content_html'], 'Notre logo'), $row($other)['content_html'] === $html], [true, true]);
$check('deux traductions : celle du plugin à jour, celle de l\'administrateur gardée', [
    $DB->request(['FROM' => $TR, 'WHERE' => ['notificationtemplates_id' => $both, 'language' => 'fr_FR']])->current()['content_html'] === $defs['purchaseorder_not_sent']['html'],
    $row($both)['content_html'],
], [true, '<p>Le nôtre</p>']);
$before = json_encode($DB->tables);
$again  = plugin_printgestion_upgrade_default_templates();
$install();
$check('relancé : rien ne change', [$again, json_encode($DB->tables) === $before], [0, true]);

// ── Reprendre le nouveau modèle ───────────────────────────────────────────────
fake_set($TR, ['content_html' => '<p>À notre façon</p>'], ['notificationtemplates_id' => $copy]);
$check('modèle modifié : dit, et gardé par la mise à jour', [$states()['purchaseorder_not_sent'], plugin_printgestion_upgrade_default_templates()], ['custom', 0]);
$_POST   = ['mailtemplate_restore' => 'purchaseorder_not_sent'];
$handled = $M::handlePost($N::mailDefs());
$check('« Reprendre le nouveau modèle » : le modèle employé retrouve le texte du plugin', [$handled, $states()['purchaseorder_not_sent']], [true, 'current']);
$before = json_encode($DB->tables);
$out    = [];
foreach ([['mailtemplate_restore' => 'inconnu'], ['mailtemplate_restore' => ['x']], []] as $_POST) {
    $out[] = $M::handlePost($N::mailDefs());
}
$check('clé inconnue ou absente : rien n\'est écrit', [$out, json_encode($DB->tables) === $before], [[true, false, false], true]);

// ── Modèle supprimé ou vidé : le mail part quand même ─────────────────────────
$links  = 'glpi_notifications_notificationtemplates';
$linked = static fn(string $event): array => array_column(iterator_to_array($DB->request(['FROM' => $links, 'WHERE' => ['notifications_id' => $DB->request(['FROM' => 'glpi_notifications', 'WHERE' => ['event' => $event]])->current()['id']]]), false), 'notificationtemplates_id');
$drop   = static function (string $key) use ($DB, $N, $NT, $TR, $links): void {
    foreach ($N::mailDefs()[$key]['ids'] as $id) {
        $DB->delete($NT, ['id' => $id]);
        $DB->delete($TR, ['notificationtemplates_id' => $id]);
        $DB->delete($links, ['notificationtemplates_id' => $id]);
    }
};
$N::repairTemplates();
$before = json_encode($DB->tables);
$N::repairTemplates();
$check('tous les modèles ont un texte : rien n\'est écrit', json_encode($DB->tables) === $before, true);
$drop('gabarit_commercial');
$drop('demande_stale');
$gone = [$linked('toner_alert'), $linked('demande_stale')];
$N::repairTemplates('toner_alert');
$check('modèle supprimé : recréé et relié, pour le seul mail à envoyer', [$gone, $states()['gabarit_commercial'], $linked('toner_alert') === [$N::mailDefs()['gabarit_commercial']['id']], $states()['demande_stale']], [[[], []], 'current', true, 'missing']);
$N::repairTemplates();
$check('« Mettre à jour » : tous les autres aussi', [$states()['demande_stale'], $linked('demande_stale') === [$N::mailDefs()['demande_stale']['id']], count($DB->tables['glpi_notifications'])], ['current', true, 20]);
fake_set($TR, ['subject' => '', 'content_html' => '', 'content_text' => ''], ['notificationtemplates_id' => $N::mailDefs()['gabarit_suivi']['id']]);
$DB->delete($TR, ['notificationtemplates_id' => $N::mailDefs()['gabarit_rappel']['id']]);
$count = count($DB->tables[$NT]);
$N::repairTemplates();
$check('modèle vidé, modèle sans traduction : texte du plugin, même modèle', [$states()['gabarit_suivi'], $states()['gabarit_rappel'], count($DB->tables[$NT]) - $count], ['current', 'current', 0]);
// Le modèle de l'administrateur, même vide, et une notification au navigateur seulement : ses choix.
$own = (new NotificationTemplate())->add(['name' => 'Le nôtre', 'itemtype' => 'PluginPrintgestionAlert', 'comment' => '']);
fake_set($links, ['notificationtemplates_id' => $own], ['notificationtemplates_id' => $N::mailDefs()['gabarit_commercial']['id']]);
fake_set($links, ['mode' => 'ajax'], ['notificationtemplates_id' => $N::mailDefs()['demande_stale']['id']]);
$DB->delete($TR, ['notificationtemplates_id' => $N::mailDefs()['demande_stale']['id']]);
$before = json_encode($DB->tables);
$N::repairTemplates();
$check('modèle de l\'administrateur, notification au navigateur : pas touchés', json_encode($DB->tables) === $before, true);

echo $FAILURES === 0 ? "Tout est bon.\n" : "$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
