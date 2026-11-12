<?php
/**
 * PluginPrintgestionUserpref — préférences personnelles de Print Gestion (Mes préférences → onglet « Print Gestion »).
 *
 * Deux niveaux. L'administrateur décide de ce qui existe pour tout le monde (Configuration → Print Gestion : onglet
 * « Alertes », bouton « Commande du jour », proposition automatique des demandes d'envoi). Chacun choisit ensuite, parmi
 * ce qui est allumé et que ses droits lui montrent, ce qu'il veut voir lui-même : l'onglet « Alertes » (et sa pastille),
 * l'onglet « Demandes d'envoi » (et « Mettre en demande d'envoi… »), le bouton « Commande du jour ». Rien d'autre.
 *
 * Masquer n'est pas un droit : les alertes existent toujours pour les autres, les mails ne changent pas, et la page
 * reste joignable par son adresse.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionUserpref extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_dashboard';

    const TABLE = 'glpi_plugin_printgestion_userprefs';

    /** Ce que chacun peut masquer pour lui-même : élément => colonne (1 = masqué). */
    const ITEMS = ['alerts' => 'hide_alerts', 'demandes' => 'hide_demandes', 'ordertoday' => 'hide_ordertoday'];

    /** @var array<int, array> ligne de préférences déjà lue, par utilisateur */
    private static array $cache = [];

    public static function getTable($classname = null) {
        return self::TABLE;
    }

    static function getTypeName($nb = 0) {
        return __('Print Gestion', 'printgestion');
    }

    static function getIcon() {
        return 'ti ti-printer';
    }

    // ── Règle sans base (testée seule) ─────────────────────────────────────────

    /**
     * Colonnes à écrire d'après le formulaire : seulement les éléments proposés à cet utilisateur ; une case décochée
     * (ou absente) masque l'élément.
     *
     * @param array $post    ['show' => [élément => '1'|'0']]
     * @param array $offered éléments proposés (clés de getChoices())
     */
    public static function fromForm(array $post, array $offered): array {
        $out = [];
        foreach (array_keys($offered) as $item) {
            if (isset(self::ITEMS[$item])) {
                $out[self::ITEMS[$item]] = empty($post['show'][$item]) ? 1 : 0;
            }
        }
        return $out;
    }

    // ── Lecture ────────────────────────────────────────────────────────────────

    /** Réglage de l'administrateur : l'élément existe-t-il pour tout le monde ? */
    public static function isEnabledByAdmin(string $item): bool {
        switch ($item) {
            case 'alerts':
                return self::configFlag('enable_prioalerts');
            case 'ordertoday':
                return self::configFlag('enable_ordertoday');
            case 'demandes':
                return PluginPrintgestionDemande::isPathActive();
        }
        return false;
    }

    /** Colonne de configuration ; absente (fichiers arrivés avant « Mettre à jour ») : allumé, comme avant. */
    private static function configFlag(string $column): bool {
        $fields = PluginPrintgestionConfig::getInstance()->fields;
        return !array_key_exists($column, $fields) || (int) $fields[$column] === 1;
    }

    /** L'utilisateur connecté a-t-il masqué cet élément pour lui-même ? */
    public static function isHidden(string $item): bool {
        global $DB;

        $uid = (int) Session::getLoginUserID();
        if ($uid <= 0 || !isset(self::ITEMS[$item])) {
            return false;
        }
        if (!isset(self::$cache[$uid])) {
            self::$cache[$uid] = [];
            if ($DB->tableExists(self::TABLE)) {
                $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['users_id' => $uid]])->current();
                self::$cache[$uid] = is_array($row) ? $row : [];
            }
        }
        return (int) (self::$cache[$uid][self::ITEMS[$item]] ?? 0) === 1;
    }

    /** Affiché à l'utilisateur connecté : allumé par l'administrateur, et pas masqué par lui. */
    public static function isShown(string $item): bool {
        return self::isEnabledByAdmin($item) && !self::isHidden($item);
    }

    /**
     * Choix proposés à l'utilisateur connecté : ce que l'administrateur a allumé et que ses droits lui montrent.
     *
     * @return array élément => [libellé, précision]
     */
    public static function getChoices(): array {
        if (!PluginPrintgestionConfig::isFeatureEnabled('toner')) {
            return [];
        }
        $out = [];
        if (self::isEnabledByAdmin('alerts')
            && (Session::haveRight('plugin_printgestion_expedition', READ) || Session::haveRight('plugin_printgestion_validation', READ))) {
            $out['alerts'] = [__('Onglet « Alertes »', 'printgestion'), __('Livraisons en retard, commandes sans nouvelles, cartouches pas posées : l\'onglet et sa pastille rouge.', 'printgestion')];
        }
        if (self::isEnabledByAdmin('demandes') && PluginPrintgestionDemande::canView()) {
            $out['demandes'] = [__('Onglet « Demandes d\'envoi »', 'printgestion'), __('L\'onglet, et « Mettre en demande d\'envoi… » dans les alertes toner.', 'printgestion')];
        }
        if (self::isEnabledByAdmin('ordertoday') && Session::haveRight('plugin_printgestion_validation', UPDATE)) {
            $out['ordertoday'] = [__('Bouton « Commande du jour »', 'printgestion'), __('En haut des alertes toner.', 'printgestion')];
        }
        return $out;
    }

    // ── Mes préférences → Print Gestion ────────────────────────────────────────

    function getTabNameForItem(CommonGLPI $item, $withtemplate = 0) {
        if ($item instanceof Preference && self::getChoices() !== []) {
            return self::createTabEntry(self::getTypeName(), 0);
        }
        return '';
    }

    static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0) {
        if ($item instanceof Preference) {
            self::showPreferences();
        }
        return true;
    }

    /** Les interrupteurs de l'utilisateur connecté : allumé = affiché. */
    public static function showPreferences(): void {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $choices = self::getChoices();
        echo "<form method='post' action='" . $esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/userpref.form.php') . "' class='card m-3'>";
        echo "<div class='card-header'><h3 class='card-title'><i class='" . self::getIcon() . " me-2'></i>" . $esc(__('Print Gestion : ce que j\'affiche', 'printgestion')) . '</h3></div>';
        echo "<div class='card-body'>";
        foreach ($choices as $item => [$label, $hint]) {
            echo "<div class='form-check form-switch mb-3'><input type='hidden' name='show[" . $esc($item) . "]' value='0'>"
                . "<input type='checkbox' class='form-check-input' id='pg-pref-" . $esc($item) . "' name='show[" . $esc($item) . "]' value='1'"
                . (self::isHidden($item) ? '' : ' checked') . '>'
                . "<label class='form-check-label fw-bold' for='pg-pref-" . $esc($item) . "'>" . $esc($label) . '</label>'
                . "<div class='text-muted small'>" . $esc($hint) . '</div></div>';
        }
        echo '</div>';
        echo "<div class='card-footer'><button type='submit' name='save_printgestion_prefs' value='1' class='btn btn-primary'>"
            . "<i class='ti ti-device-floppy me-1'></i>" . $esc(__('Enregistrer', 'printgestion')) . '</button></div>';
        Html::closeForm();
    }

    /** Enregistre les choix de l'utilisateur connecté ; le menu de GLPI, gardé en session, est refait. */
    public static function saveForCurrentUser(array $post): bool {
        global $DB;

        $uid    = (int) Session::getLoginUserID();
        $values = self::fromForm($post, self::getChoices());
        if ($uid <= 0 || $values === []) {
            return false;
        }
        $DB->updateOrInsert(self::TABLE, $values + ['date_mod' => date('Y-m-d H:i:s')], ['users_id' => $uid]);
        unset(self::$cache[$uid], $_SESSION['glpimenu']);
        return true;
    }

    static function install(Migration $migration) {
        return true;
    }

    static function uninstall(Migration $migration) {
        return true;
    }
}
