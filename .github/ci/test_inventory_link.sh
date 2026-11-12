#!/usr/bin/env bash
# Reprise d'une imprimante saisie à la main par l'inventaire, sur le GLPI de la CI (plugin activé) :
#   - une fiche manuelle (nom, lieu, modèle, numéro de série en minuscules) ;
#   - un inventaire réseau de la même imprimante, envoyé comme le fait la sonde (numéro de série en majuscules, autre
#     nom, autre lieu, autre modèle) ;
#   - attendu : une seule fiche (règle native « Printer update (by serial) »), devenue dynamique, qui garde son nom,
#     son lieu et son modèle par des verrous natifs ; compteur de pages rempli par l'inventaire.
#
# Usage : test_inventory_link.sh <dossier GLPI> <port libre>
set -euo pipefail
GLPI="$1"
PORT="$2"
SQL() { mysql -h127.0.0.1 -uroot -pglpi glpi -N -B -e "$1"; }

SQL "UPDATE glpi_configs SET value = '1' WHERE context = 'inventory' AND name = 'enabled_inventory'"
SQL "INSERT INTO glpi_locations (name, completename, entities_id, is_recursive, level, date_creation, date_mod) VALUES ('Lieu de livraison CI', 'Lieu de livraison CI', 0, 1, 1, NOW(), NOW())"
SQL "INSERT INTO glpi_printermodels (name, date_creation, date_mod) VALUES ('Color LaserJet Flow E778 CI', NOW(), NOW())"
SQL "INSERT INTO glpi_printers (entities_id, name, serial, locations_id, printermodels_id, is_dynamic, is_deleted, is_template, date_creation, date_mod)
     VALUES (0, 'IMPRIMANTE-MANUELLE-CI', 'ci-serie-0001',
             (SELECT id FROM glpi_locations WHERE name = 'Lieu de livraison CI'),
             (SELECT id FROM glpi_printermodels WHERE name = 'Color LaserJet Flow E778 CI'), 0, 0, 0, NOW(), NOW())"
id=$(SQL "SELECT id FROM glpi_printers WHERE serial = 'ci-serie-0001'")

php -S "127.0.0.1:${PORT}" -t "$GLPI/public" "$GLPI/public/index.php" > "server-inventaire.log" 2>&1 &
server=$!
trap 'kill $server 2>/dev/null || true' EXIT
for i in $(seq 1 30); do curl -fs -o /dev/null "http://127.0.0.1:${PORT}/index.php" && break; sleep 1; done

cat > inventaire-ci.json <<'JSON'
{
  "action": "netinventory",
  "deviceid": "SONDE-CI-2026-11-10-00-00-00",
  "itemtype": "Printer",
  "content": {
    "versionclient": "GLPI-Agent_v1.11",
    "network_device": {
      "type": "Printer",
      "name": "NPICI0001",
      "manufacturer": "Hewlett-Packard",
      "model": "HP Color LaserJet MFP E77822",
      "serial": "CI-SERIE-0001",
      "location": "Salle SNMP",
      "ips": ["192.0.2.10"],
      "mac": "02:00:5e:00:00:10"
    },
    "cartridges": [{"tonerblack": "64"}],
    "pagecounters": {"total": 1234}
  }
}
JSON
reponse=$(curl -fsS -X POST -H 'Content-Type: application/json' -H 'User-Agent: GLPI-Agent_v1.11' \
  --data-binary @inventaire-ci.json "http://127.0.0.1:${PORT}/front/inventory.php")
echo "Réponse de GLPI : $reponse"

echec=0
attendu() { # libellé, obtenu, attendu
  if [ "$2" = "$3" ]; then echo "OK    $1"; else echo "ÉCHEC $1 : attendu « $3 », obtenu « $2 »"; echec=1; fi
}
attendu "une seule fiche pour ce numéro de série" "$(SQL "SELECT COUNT(*) FROM glpi_printers WHERE serial = 'CI-SERIE-0001'")" "1"
attendu "c'est la fiche manuelle, devenue dynamique" "$(SQL "SELECT CONCAT(id, '|', is_dynamic) FROM glpi_printers WHERE serial = 'CI-SERIE-0001'")" "${id}|1"
attendu "nom saisi gardé" "$(SQL "SELECT name FROM glpi_printers WHERE id = ${id}")" "IMPRIMANTE-MANUELLE-CI"
attendu "lieu de livraison gardé" "$(SQL "SELECT l.name FROM glpi_printers p JOIN glpi_locations l ON l.id = p.locations_id WHERE p.id = ${id}")" "Lieu de livraison CI"
attendu "modèle gardé" "$(SQL "SELECT m.name FROM glpi_printers p JOIN glpi_printermodels m ON m.id = p.printermodels_id WHERE p.id = ${id}")" "Color LaserJet Flow E778 CI"
attendu "verrous natifs posés" "$(SQL "SELECT GROUP_CONCAT(field ORDER BY field) FROM glpi_lockedfields WHERE itemtype = 'Printer' AND items_id = ${id}")" "locations_id,name,printermodels_id"
attendu "compteur de pages rempli par l'inventaire" "$(SQL "SELECT last_pages_counter FROM glpi_printers WHERE id = ${id}")" "1234"
exit $echec
