<?php
/**
 * PluginPrintgestionPrinterThresholdsTab — onglet « Seuils d'alerte » de la fiche imprimante :
 * seuil de niveau, seuil de jours et rendement propres à l'imprimante, qui surchargent la
 * configuration du plugin (module Gestion toner & expéditions).
 * Voir : droit Alertes toner en lecture ; enregistrer : Alertes toner en modification.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrinterThresholdsTab extends CommonGLPI {

    static $rightname = 'plugin_printgestion_dashboard';

    static function getTypeName($nb = 0) {
        return __('Seuils d\'alerte', 'printgestion');
    }

    /**
     * Icône de l'onglet. Onglet « Seuils d'alerte » de la fiche Imprimante : les niveaux de toner qui déclenchent une alerte.
     *
     * Sans elle, GLPI retombe sur l'icône par défaut de CommonDBTM, qui vaut « fa-empty-icon » et que
     * createTabEntry() remplace alors par rien.
     */
    static function getIcon() {
        return 'ti ti-droplet';
    }

    function getTabNameForItem(CommonGLPI $item, $withtemplate = 0) {
        if ($item instanceof Printer && self::canViewThresholds($item)) {
            return self::createTabEntry(self::getTypeName());
        }
        return '';
    }

    static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0) {
        // Contenu joignable par l'URL de l'onglet : module, droit et accès à l'imprimante revérifiés.
        if (!$item instanceof Printer || !self::canViewThresholds($item)) {
            return false;
        }
        self::showForPrinter($item);
        return true;
    }

    /** Module toner actif, droit Alertes toner en lecture, imprimante visible. */
    public static function canViewThresholds(Printer $printer): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('toner')
            && Session::haveRight(self::$rightname, READ)
            && $printer->canViewItem();
    }

    /** Champs des seuils par imprimante et leurs bornes (vide = valeur globale de la configuration). */
    const FIELDS = [
        'threshold_level'         => [0, 100],
        'threshold_days_critical' => [0, 3650],
        'threshold_days'          => [0, 3650],
        'pages_per_cartridge'     => [100, 10000000],
    ];

    /**
     * Enregistre les seuils d'une imprimante (onglet « Seuils d'alerte » et action « Seuils d'alerte… » du tableau des
     * alertes). $values : champ => valeur saisie ('' = valeur globale) ; un champ absent n'est pas touché. Tous les champs
     * revenus à la valeur globale : la ligne est retirée.
     */
    public static function saveFor(int $printers_id, array $values): bool {
        global $DB;

        $table    = 'glpi_plugin_printgestion_printer_thresholds';
        $existing = $DB->request(['FROM' => $table, 'WHERE' => ['printers_id' => $printers_id], 'LIMIT' => 1])->current();
        $row      = [];
        foreach (self::FIELDS as $field => [$min, $max]) {
            if (array_key_exists($field, $values)) {
                $raw         = trim((string) $values[$field]);
                $row[$field] = $raw === '' ? null : max($min, min($max, (int) $raw));
            } else {
                $row[$field] = is_array($existing) ? $existing[$field] : null;
            }
        }
        $all_global = count(array_filter($row, static fn($value) => $value !== null)) === 0;
        if (is_array($existing)) {
            $ok = $all_global
                ? $DB->delete($table, ['id' => (int) $existing['id']])
                : $DB->update($table, $row, ['id' => (int) $existing['id']]);
        } else {
            $ok = $all_global || $DB->insert($table, PluginPrintgestionEntityscope::forPrinter($printers_id) + ['printers_id' => $printers_id] + $row);
        }
        PluginPrintgestionAlert::invalidateCache();
        return (bool) $ok;
    }

    static function showForPrinter(Printer $printer): void {
        global $DB;

        $printers_id = (int) $printer->getID();
        $can_edit    = Session::haveRight(self::$rightname, UPDATE);
        $uid         = 'pc-th-' . $printers_id;
        $disabled    = $can_edit ? '' : ' disabled';

        $th_row = $DB->request([
            'FROM'  => 'glpi_plugin_printgestion_printer_thresholds',
            'WHERE' => ['printers_id' => $printers_id],
            'LIMIT' => 1,
        ])->current();
        $config_plugin = PluginPrintgestionConfig::getInstance();
        $def_level     = (int)($config_plugin->fields['threshold_level'] ?? 15);
        $def_days      = (int)($config_plugin->fields['threshold_days']  ?? 30);
        $def_critical  = (int)($config_plugin->fields['threshold_days_critical'] ?? PluginPrintgestionAlert::DEFAULT_DAYS_CRITICAL);
        $cur_critical  = is_array($th_row) ? $th_row['threshold_days_critical'] : null;
        $def_yield     = (int)($config_plugin->fields['default_pages_per_cartridge'] ?? 5000);
        $cur_level     = is_array($th_row) ? $th_row['threshold_level']     : null;
        $cur_days      = is_array($th_row) ? $th_row['threshold_days']      : null;
        $cur_yield     = is_array($th_row) ? $th_row['pages_per_cartridge'] : null;

        echo "<div class='card mt-3'>";
        echo "<div class='card-header'><h3 class='card-title mb-0'>"
            . "<i class='fa-solid fa-sliders me-2'></i>"
            . __('Seuils d\'alerte de cette imprimante', 'printgestion') . "</h3></div>";
        echo "<div class='card-body'>";
        echo "<p class='text-muted small mb-3'>"
            . __('Adaptez les alertes toner à l\'usage de cette imprimante. Un champ vide garde le réglage général.', 'printgestion')
            . "</p>";
        echo "<form class='row g-3 align-items-start' id='{$uid}-form' onsubmit='return false;'>";

        // Deux façons d'alerter, ensemble : niveau sous X %, ou jours restants estimés sous X jours.
        echo "<div class='col-md-3'><label class='form-label mb-1'>"
            . __('Critique sous (%)', 'printgestion')
            . PluginPrintgestionUi::hint(sprintf(__('Saisi ici, ce pourcentage est toujours respecté. Vide : les jours restants décident dès qu\'ils sont fiables, avec un filet de sécurité à %d %%.', 'printgestion'), PluginPrintgestionAlert::SAFETY_LEVEL)) . "</label>";
        echo "<input type='number' min='0' max='100' class='form-control' name='threshold_level' "
            . "value='" . htmlspecialchars((string)($cur_level ?? ''), ENT_QUOTES, 'UTF-8') . "' "
            . "placeholder='" . $def_level . "'{$disabled}>";
        echo "<small class='text-muted'>" . sprintf(__('Réglage général : %d %%', 'printgestion'), $def_level) . "</small></div>";

        echo "<div class='col-md-3'><label class='form-label mb-1'>"
            . __('Critique sous (jours)', 'printgestion')
            . PluginPrintgestionUi::hint(__('Jours restants estimés. À augmenter si la livraison chez ce client prend plus de temps.', 'printgestion')) . "</label>";
        echo "<input type='number' min='0' class='form-control' name='threshold_days_critical' "
            . "value='" . htmlspecialchars((string)($cur_critical ?? ''), ENT_QUOTES, 'UTF-8') . "' "
            . "placeholder='" . $def_critical . "'{$disabled}>";
        echo "<small class='text-muted'>" . sprintf(__('Réglage général : %d jours', 'printgestion'), $def_critical) . "</small></div>";

        echo "<div class='col-md-3'><label class='form-label mb-1'>"
            . __('À surveiller sous (jours)', 'printgestion')
            . PluginPrintgestionUi::hint(__('Jours restants estimés. Un premier signal, avant l\'alerte critique.', 'printgestion')) . "</label>";
        echo "<input type='number' min='0' class='form-control' name='threshold_days' "
            . "value='" . htmlspecialchars((string)($cur_days ?? ''), ENT_QUOTES, 'UTF-8') . "' "
            . "placeholder='" . $def_days . "'{$disabled}>";
        echo "<small class='text-muted'>" . sprintf(__('Réglage général : %d jours', 'printgestion'), $def_days) . "</small></div>";

        echo "<div class='col-md-3'><label class='form-label mb-1'>"
            . __('Pages par cartouche', 'printgestion')
            . PluginPrintgestionUi::hint(sprintf(__('Pour les toners. Sert à estimer les jours restants après %d jours de relevés, tant que la vraie consommation n\'est pas mesurée.', 'printgestion'), PluginPrintgestionAlert::RELIABLE_DAYS)) . "</label>";
        echo "<input type='number' min='100' class='form-control' name='pages_per_cartridge' "
            . "value='" . htmlspecialchars((string)($cur_yield ?? ''), ENT_QUOTES, 'UTF-8') . "' "
            . "placeholder='" . $def_yield . "'{$disabled}>";
        echo "<small class='text-muted'>" . sprintf(__('Réglage général : %d pages', 'printgestion'), $def_yield) . "</small></div>";

        if ($can_edit) {
            // Bouton aligné sur la ligne des inputs via un label fantôme de même hauteur
            echo "<div class='col-md-3'>"
                . "<label class='form-label mb-1' style='visibility:hidden'>&nbsp;</label>"
                . "<button type='submit' class='btn btn-primary w-100' id='{$uid}-submit'>"
                . "<i class='fa-solid fa-save me-1'></i>" . _sx('button', 'Save') . "</button>"
                . "</div>";
        }

        echo "</form>";
        echo "</div></div>";

        if (!$can_edit) {
            return;
        }

        echo PluginPrintgestionUi::jsonData($uid . '-init', [
            'uid'           => $uid,
            'printers_id'   => $printers_id,
            'thresholdsUrl' => PLUGIN_PRINTGESTION_WEBDIR . '/ajax/printer_thresholds.php',
            // Jeton CSRF envoyé en en-tête X-Glpi-Csrf-Token (requête AJAX POST).
            'csrf'          => Session::getNewCSRFToken(),
            'msgSaveError'  => __('Erreur lors de la sauvegarde', 'printgestion'),
            'msgNetError'   => __('Erreur réseau', 'printgestion'),
            'labelSave'     => __('Sauvegarder', 'printgestion'),
        ], 'PC_THRESHOLDS_INIT');
        echo <<<'HTML'
<script>
(function() {
  const cfg = window.PC_THRESHOLDS_INIT;
  if (!cfg) return;
  const thForm = document.getElementById(cfg.uid + '-form');
  if (!thForm) return;

  // Seuils de l'imprimante : submit AJAX silencieux + reload (GLPI flash message)
  thForm.addEventListener('submit', function(e) {
    e.preventDefault();
    const fd = new FormData(thForm);
    fd.append('printers_id', cfg.printers_id);
    const btn = document.getElementById(cfg.uid + '-submit');
    if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i>'; }

    // POST + jeton CSRF en en-tête : écriture protégée par le contrôle du cœur GLPI 11.
    fetch(cfg.thresholdsUrl, {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': cfg.csrf },
    })
      .then(r => r.json())
      .then(d => {
        if (d && d.ok) {
          // Reload immédiat : GLPI affichera la popup flash depuis la session
          window.location.reload();
        } else {
          alert(cfg.msgSaveError);
          if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-save me-1"></i>' + cfg.labelSave; }
        }
      })
      .catch(function() {
        alert(cfg.msgNetError);
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-save me-1"></i>' + cfg.labelSave; }
      });
  });
})();
</script>
HTML;
    }

    static function install(Migration $migration) { return true; }
    static function uninstall(Migration $migration) { return true; }
}
