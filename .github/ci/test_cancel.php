<?php
/**
 * Tests de l'annulation d'une expédition depuis le tableau Expéditions et de son effet sur la commande, sans GLPI
 * (base simulée).
 *
 *   - action de masse « Annuler l'expédition… » : motif obligatoire, droit et périmètre client vérifiés à chaque
 *     ligne, expédition posée ou déjà annulée laissée telle quelle, motif ajouté aux notes, alertes recalculées ;
 *   - commande non transmise aux Achats dont toutes les expéditions sont annulées : plus listée, jamais renvoyée ;
 *     annulée en partie : encore listée, avec le nombre de lignes annulées (le renvoi reprend le fichier d'origine).
 *
 * Usage : php test_cancel.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('UPDATE', 2);

// ── GLPI simulé : juste ce que touchent les deux classes testées ─────────────
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
function getUserName($id) { return 'Technicien'; }

class CommonDBTM {
    function getSpecificMassiveActions($checkitem = null) { return []; }
    static function showMassiveActionsSubForm(MassiveAction $ma) { return false; }
    static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids) {}
    function getType() { return static::class; }
}
class MassiveAction {
    const CLASS_ACTION_SEPARATOR = ':';
    const ACTION_OK = 'ok';
    const ACTION_KO = 'ko';
    const ACTION_NORIGHT = 'noright';
    public array $done = [];
    public array $messages = [];
    public function __construct(private string $action, private array $input) {}
    public function getAction() { return $this->action; }
    public function getInput() { return $this->input; }
    public function itemDone($itemtype, $id, $result) { $this->done[(int) $id] = $result; }
    public function addMessage($message) { $this->messages[] = $message; }
}
class Session {
    public static bool $can_update = true;
    static function haveRight($right, $value) { return self::$can_update; }
    static function getLoginUserID() { return 7; }
}
class Html {
    static function convDateTime($date) { return $date; }
    static function submit($label, $options = []) { return ''; }
}
class FakeResult implements IteratorAggregate {
    public function __construct(private array $rows) {}
    public function current() { return $this->rows[0] ?? null; }
    public function getIterator(): Iterator { return new ArrayIterator($this->rows); }
}
class FakeDB {
    public array $tables = [];
    private static function matches(array $row, array $where): bool {
        foreach ($where as $field => $value) {
            if ($field === 'NOT') {
                if (self::matches($row, $value)) {
                    return false;
                }
                continue;
            }
            $actual = $row[$field] ?? null;
            if (is_array($value) ? !in_array($actual, $value) : $actual != $value) {
                return false;
            }
        }
        return true;
    }
    public function request(array $criteria): FakeResult {
        $rows = array_values(array_filter($this->tables[$criteria['FROM']] ?? [], static fn(array $r) => self::matches($r, $criteria['WHERE'] ?? [])));
        return new FakeResult(isset($criteria['LIMIT']) ? array_slice($rows, 0, (int) $criteria['LIMIT']) : $rows);
    }
    public function update(string $table, array $data, array $where): bool {
        foreach ($this->tables[$table] ?? [] as $i => $row) {
            if (self::matches($row, $where)) {
                $this->tables[$table][$i] = array_merge($row, $data);
            }
        }
        return true;
    }
}
// Périmètre client : l'entité 99 est celle d'un autre client.
class PluginPrintgestionSecurity {
    static function canAccessRow(array $row): bool { return (int) ($row['entities_id'] ?? 0) !== 99; }
    static function getAccessibleExpedition(int $id): ?array {
        global $DB;
        $row = $DB->request(['FROM' => 'glpi_plugin_printgestion_expeditions', 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        return is_array($row) && self::canAccessRow($row) ? $row : null;
    }
}
class PluginPrintgestionDemande {
    public static array $synced = [];
    static function syncForExpedition(int $id): void { self::$synced[] = $id; }
}
class PluginPrintgestionAlert {
    static function invalidateCache(): void {}
}
class PluginPrintgestionAlertview {
    public static array $rebuilt = [];
    static function rebuild(?array $printer_ids = null): int { self::$rebuilt = array_merge(self::$rebuilt, $printer_ids ?? []); return 0; }
}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/expedition.class.php';
require $inc . '/purchaseorder.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected) . "\n      obtenu  : " . json_encode($got)) . "\n";
};
$E = 'PluginPrintgestionExpedition';
$P = 'PluginPrintgestionPurchaseorder';

$expedition = static fn(int $id, string $group, string $statut, int $printer, int $entity = 1, string $notes = '') => [
    'id' => $id, 'group_id' => $group, 'statut' => $statut, 'printers_id' => $printer, 'entities_id' => $entity,
    'is_recursive' => 0, 'notes' => $notes,
];
$reset = static function () use ($expedition): void {
    global $DB;
    $DB = new FakeDB();
    $DB->tables['glpi_plugin_printgestion_expeditions'] = [
        // Commande A (4 cartouches CMJN de l'imprimante 10), non transmise aux Achats.
        $expedition(1, 'A', 'pending', 10, 1, 'Note existante'),
        $expedition(2, 'A', 'pending', 10),
        $expedition(3, 'A', 'shipped', 10),
        $expedition(4, 'A', 'installed', 10),
        // Commande B (1 cartouche, imprimante 20), non transmise.
        $expedition(5, 'B', 'pending', 20),
        // Expédition d'un autre client.
        $expedition(6, 'C', 'pending', 30, 99),
    ];
    $DB->tables['glpi_plugin_printgestion_alerts'] = [];
    $DB->tables['glpi_plugin_printgestion_purchaseorders'] = [
        ['id' => 100, 'group_id' => 'A', 'status' => 'failed', 'nb_lines' => 4, 'date_creation' => '2026-11-07 08:00:00'],
        ['id' => 101, 'group_id' => 'B', 'status' => 'pending', 'nb_lines' => 1, 'date_creation' => '2026-11-07 09:00:00'],
        ['id' => 102, 'group_id' => 'D', 'status' => 'sent', 'nb_lines' => 2, 'date_creation' => '2026-11-07 10:00:00'],
    ];
    PluginPrintgestionDemande::$synced   = [];
    PluginPrintgestionAlertview::$rebuilt = [];
    Session::$can_update                 = true;
};
$statut = static function (int $id): string {
    global $DB;
    return (string) $DB->request(['FROM' => 'glpi_plugin_printgestion_expeditions', 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current()['statut'];
};
$run = static function (array $ids, string $reason) use ($E): MassiveAction {
    $ma = new MassiveAction('pg_cancel', ['pg_cancel_reason' => $reason]);
    $E::processMassiveActionsForOneItemtype($ma, new $E(), $ids);
    return $ma;
};

echo "── Action « Annuler l'expédition… » ──\n";
$reset();
$check('proposée à qui a le droit de modifier les expéditions', array_keys((new $E())->getSpecificMassiveActions()), [$E . ':pg_cancel']);
Session::$can_update = false;
$check('absente sans ce droit', (new $E())->getSpecificMassiveActions(), []);

ob_start();
$shown = $E::showMassiveActionsSubForm(new MassiveAction('pg_cancel', []));
$form  = ob_get_clean();
$check('fenêtre : motif obligatoire et rappel que les Achats ne sont pas prévenus',
    [$shown, (bool) preg_match("/<textarea[^>]*name='pg_cancel_reason'[^>]*required/", $form), str_contains($form, 'Les Achats ne sont pas prévenus')],
    [true, true, true]);

$reset();
$ma = $run([1, 2], '   ');
$check('motif vide : rien n\'est annulé', [$ma->done, $statut(1), $statut(2)], [[1 => 'ko', 2 => 'ko'], 'pending', 'pending']);

$reset();
$ma = $run([1, 3, 4, 6, 999], 'Client a déjà reçu la cartouche');
$check('en attente et expédiée : annulées ; posée : refusée ; autre client et inexistante : sans droit',
    $ma->done, [1 => 'ok', 3 => 'ok', 4 => 'ko', 6 => 'noright', 999 => 'noright']);
$check('statuts après coup', [$statut(1), $statut(3), $statut(4), $statut(6)], ['cancelled', 'cancelled', 'installed', 'pending']);
$check('la posée est expliquée', $ma->messages, ['Expédition #4 déjà posée : non modifiée.']);
global $DB;
$notes = (string) $DB->request(['FROM' => 'glpi_plugin_printgestion_expeditions', 'WHERE' => ['id' => 1], 'LIMIT' => 1])->current()['notes'];
$check('motif ajouté aux notes existantes, avec l\'auteur', (bool) preg_match('/^Note existante\nAnnulée le .+ par Technicien : Client a déjà reçu la cartouche$/', $notes), true);
$check('demandes d\'envoi rattachées mises à jour', PluginPrintgestionDemande::$synced, [1, 3]);
$check('alertes de l\'imprimante recalculées une fois', PluginPrintgestionAlertview::$rebuilt, [10]);

$reset();
$ma = $run([1], 'Doublon');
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
$check('B : sa transmission reste telle quelle', (string) $DB->request(['FROM' => 'glpi_plugin_printgestion_purchaseorders', 'WHERE' => ['id' => 101], 'LIMIT' => 1])->current()['status'], 'pending');
$check('commande sans expédition : pas « entièrement annulée »', $P::isFullyCancelled('Z'), false);

echo $failures === 0 ? "Tous les tests passent.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
