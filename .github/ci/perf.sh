#!/usr/bin/env bash
# Banc de charge (CI) : parc de 2 500 imprimantes (perf_seed.sql), puis les vraies tâches automatiques du plugin, lancées
# par le cron de GLPI en ligne de commande, chacune deux fois : le premier passage sur un parc qui vient d'arriver
# (cartouches natives à créer, alertes et demandes à enregistrer), le second comme chaque nuit / chaque heure ensuite.
# Pour chacune : requêtes exécutées par MariaDB (compteur Questions), durée, mémoire maximale du processus PHP (sans
# plafond de mémoire, pour la mesurer). Puis des comptages de résultats (alertes, relevés, historique, demandes), à
# comparer d'une version à l'autre : une optimisation ne doit rien changer à ce qui est calculé.
#
# Usage : perf.sh <dossier GLPI> <dossier .github/ci> [plafond de requêtes des passages réguliers, 0 = aucun]
set -uo pipefail
GLPI=$1
CI=$2
MAX=${3:-0}
# Mot de passe par l'environnement : pas d'avertissement « password on the command line » à chaque requête.
export MYSQL_PWD=glpi
DB=(mysql -h127.0.0.1 -uroot glpi)
"${DB[@]}" < "$CI/perf_seed.sql" || { echo "Jeu de données non chargé."; exit 1; }
"${DB[@]}" -N -e "SELECT CONCAT('Parc : ', (SELECT COUNT(*) FROM glpi_printers WHERE id > 100000), ' imprimantes, ',
    (SELECT COUNT(*) FROM glpi_printers_cartridgeinfos WHERE printers_id > 100000), ' toners, ',
    (SELECT COUNT(*) FROM glpi_plugin_printgestion_toner_readings), ' relevés, ',
    (SELECT COUNT(*) FROM glpi_plugin_printgestion_expeditions), ' expéditions')"

questions() { "${DB[@]}" -N -e "SHOW GLOBAL STATUS LIKE 'Questions'" | awk '{print $2}'; }
fail=0
# run <tâche> <libellé> <plafond de requêtes (0 = aucun)>
run() {
    local task=$1 label=$2 cap=$3 q0 q1 t0 t1 mem rc
    q0=$(questions)
    t0=$(date +%s.%N)
    /usr/bin/time -f '%M' -o /tmp/perf_mem php -d memory_limit=-1 "$GLPI/front/cron.php" --force "$task" > /tmp/perf_out 2>&1
    rc=$?
    t1=$(date +%s.%N)
    q1=$(questions)
    mem=$(tail -1 /tmp/perf_mem 2>/dev/null || echo 0)
    local n=$((q1 - q0 - 1))
    printf '%-30s %-16s %8d requêtes  %7.1f s  %6d Mo  (code %d)\n' "$task" "$label" "$n" "$(echo "$t1 - $t0" | bc)" "$((mem / 1024))" "$rc"
    if [ "$rc" -ne 0 ]; then echo "  échec de la tâche :"; tail -20 /tmp/perf_out; fail=1; fi
    if [ "$cap" -gt 0 ] && [ "$n" -gt "$cap" ]; then echo "  plus de $cap requêtes : requêtes en boucle ?"; fail=1; fi
}

echo "── Tâches automatiques ──"
run PrintgestionSnapshotReadings "1er passage" 0
run PrintgestionSnapshotReadings "nuit suivante" "$MAX"
run PrintgestionCheckAlerts "1er passage" 0
run PrintgestionCheckAlerts "heure suivante" "$MAX"
run PrintgestionProposeDemandes "1er passage" 0
run PrintgestionProposeDemandes "heure suivante" "$MAX"

echo "── Résultats (identiques d'une version à l'autre) ──"
"${DB[@]}" -e "
SELECT status, COUNT(*) AS lignes, SUM(level_suspect) AS figes, SUM(ref_error IS NOT NULL) AS sans_ref, SUM(lock_reason IS NOT NULL) AS verrous,
    SUM(days_remaining) AS somme_jours, SUM(level_percent) AS somme_niveaux, SUM(is_estimate) AS estimes
    FROM glpi_plugin_printgestion_alertview GROUP BY status ORDER BY status;
SELECT COUNT(*) AS releves_du_jour FROM glpi_plugin_printgestion_toner_readings WHERE reading_date >= CURDATE();
SELECT COUNT(*) AS historique, SUM(level_at_install) AS somme_niveaux_pose FROM glpi_plugin_printgestion_cartridge_history;
SELECT COUNT(*) AS cartouches_natives FROM glpi_cartridges WHERE printers_id > 100000;
SELECT COUNT(*) AS demandes, (SELECT COUNT(*) FROM glpi_plugin_printgestion_demandelines) AS lignes,
    (SELECT SUM(cartridgeitems_id) FROM glpi_plugin_printgestion_demandelines) AS somme_refs FROM glpi_plugin_printgestion_demandes;
SELECT COUNT(*) AS alertes_mail, SUM(level_percent) AS somme_niveaux_alertes FROM glpi_plugin_printgestion_alerts WHERE alert_type = 'low_toner';"
echo "── Contrôles ──"
lignes=$("${DB[@]}" -N -e "SELECT COUNT(*) FROM glpi_plugin_printgestion_alertview")
if [ "$lignes" -lt 10000 ]; then echo "Vue des alertes incomplète : $lignes ligne(s) pour 10 000 toners."; fail=1; else echo "Vue des alertes : $lignes lignes."; fi
echo "── Journal des erreurs PHP ──"
if [ -s "$GLPI/files/_log/php-errors.log" ]; then
    grep -v "Test logger" "$GLPI/files/_log/php-errors.log" | tail -30
    # Une erreur pendant une tâche est attrapée par le cron de GLPI : la tâche « réussit », le journal la garde.
    if grep -qE "glpi\.(ERROR|CRITICAL|ALERT|EMERGENCY)" "$GLPI/files/_log/php-errors.log"; then echo "Erreur GLPI pendant les tâches."; fail=1; fi
fi
exit $fail
