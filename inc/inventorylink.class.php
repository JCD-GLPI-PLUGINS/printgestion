<?php
/**
 * PluginPrintgestionInventorylink — une imprimante saisie à la main, reprise par l'inventaire, garde ce qui a été saisi.
 *
 * La règle native « Printer update (by serial) » rattache l'imprimante remontée par une sonde à la fiche qui porte
 * déjà ce numéro de série (casse ignorée, même dans une autre entité ou à la corbeille) : pas de doublon. Mais au
 * premier passage, l'inventaire remplace par les valeurs SNMP le nom, le lieu (donc le lieu de livraison de l'export
 * Gesconso), le modèle (donc les cartouches compatibles), le fabricant, le numéro d'inventaire et le contact saisis
 * à la main (essai du 10/11/2026 sur GLPI 12). Une fiche déjà dynamique, elle, est protégée par GLPI : un champ
 * modifié à la main y est verrouillé automatiquement.
 *
 * Ce hook (pre_item_update) comble ce premier passage. Quand une fiche saisie à la main (is_dynamic = 0) devient
 * dynamique par l'inventaire, chaque champ protégé déjà rempli que l'inventaire voudrait changer reçoit un verrou
 * natif (glpi_lockedfields) : la mise à jour native l'écarte alors d'elle-même et garde la valeur remontée dans le
 * verrou. Le reste (réseau, compteurs, niveaux, firmware, numéro de série) est rempli par l'inventaire. Un verrou se
 * lève sur la fiche (onglet natif des champs verrouillés) pour accepter la valeur remontée.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionInventorylink {

    /** Champs gardés quand ils sont remplis : la valeur saisie l'emporte sur celle de l'inventaire. */
    const PROTECTED_FIELDS = ['name', 'locations_id', 'printermodels_id', 'manufacturers_id', 'otherserial', 'contact'];

    /** Clés étrangères : remplies si > 0 ; les autres champs : remplis si non vides. */
    const FOREIGN_KEYS = ['locations_id', 'printermodels_id', 'manufacturers_id'];

    /** Hook pre_item_update de Printer. */
    public static function keepManualFields(CommonDBTM $item): void {
        global $DB;

        if (!$item instanceof Printer || !is_array($item->input)) {
            return;
        }
        $id = (int) ($item->fields['id'] ?? 0);
        // Seulement le passage d'une fiche manuelle à une fiche d'inventaire : jamais une mise à jour à la main, jamais
        // une fiche déjà dynamique (GLPI la protège lui-même), jamais un gabarit.
        if ($id <= 0
            || (int) ($item->fields['is_dynamic'] ?? 1) !== 0
            || empty($item->input['is_dynamic'])
            || !empty($item->fields['is_template'])) {
            return;
        }

        $now  = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $kept = [];
        foreach (self::fieldsToKeep($item->fields, $item->input) as $field) {
            try {
                $lock = ['itemtype' => Printer::class, 'items_id' => $id, 'field' => $field];
                if (countElementsInTable('glpi_lockedfields', $lock) === 0) {
                    $DB->insert('glpi_lockedfields', $lock + ['is_global' => 0, 'date_creation' => $now, 'date_mod' => $now]);
                }
                $kept[] = $field;
            } catch (Throwable $e) {
                // Un verrou manquant laisse l'inventaire écrire ce champ, comme sans le plugin : la reprise continue.
                PluginPrintgestionLogger::error('inventaire', sprintf('Imprimante %1$d : champ « %2$s » non verrouillé à la reprise par l\'inventaire.', $id, $field), $e);
            }
        }
        if (!empty($kept)) {
            PluginPrintgestionLogger::info('inventaire', sprintf(
                'Imprimante %1$d « %2$s » saisie à la main, reprise par l\'inventaire (numéro de série %3$s) : saisie gardée pour %4$s.',
                $id,
                (string) ($item->fields['name'] ?? ''),
                (string) ($item->fields['serial'] ?? ''),
                implode(', ', $kept)
            ));
        }
    }

    /**
     * Champs à garder : protégés, remplis sur la fiche, et que l'inventaire voudrait changer.
     *
     * @param array $fields valeurs actuelles de la fiche
     * @param array $input  valeurs envoyées par l'inventaire
     * @return string[]
     */
    public static function fieldsToKeep(array $fields, array $input): array {
        $out = [];
        foreach (self::PROTECTED_FIELDS as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $current = $fields[$field] ?? null;
            $filled  = in_array($field, self::FOREIGN_KEYS, true) ? (int) $current > 0 : trim((string) $current) !== '';
            if ($filled && (string) $input[$field] !== (string) $current) {
                $out[] = $field;
            }
        }
        return $out;
    }
}
