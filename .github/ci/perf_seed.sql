-- Banc de charge (CI) : un parc de 2 500 imprimantes, 4 toners chacune (10 000 toners), 120 jours de relevés
-- quotidiens (1,2 million de lignes, le pire cas : un relevé par toner et par jour), 30 jours de compteurs natifs,
-- des envois en cours et un historique d'envois posés. Généré par MariaDB (tables seq_*), sans boucle.
-- Identifiants à partir de 100001 : aucun conflit avec les données de l'installation.

SET @p0 := 100000;

INSERT INTO glpi_printermodels (id, name) VALUES (90001, 'Modèle banc de charge');
INSERT INTO glpi_cartridgeitemtypes (id, name) VALUES (90001, 'Toner banc de charge');
INSERT INTO glpi_cartridgeitems (id, name, ref, entities_id, cartridgeitemtypes_id, is_deleted)
    SELECT 90000 + seq, CONCAT('Toner ', ELT(seq, 'noir', 'cyan', 'magenta', 'jaune')), CONCAT('REF-', seq), 0, 90001, 0
    FROM seq_1_to_4;
INSERT INTO glpi_cartridgeitems_printermodels (cartridgeitems_id, printermodels_id) SELECT 90000 + seq, 90001 FROM seq_1_to_4;
INSERT INTO glpi_plugin_printgestion_cartridge_snmp (cartridgeitems_id, snmp_property)
    SELECT 90000 + seq, ELT(seq, 'tonerblack', 'tonercyan', 'tonermagenta', 'toneryellow') FROM seq_1_to_4;
-- Type de cartouche sur le mapping : le libellé de la cartouche est résolu pour chaque toner (chemin le plus coûteux).
UPDATE glpi_plugin_printgestion_snmp_mapping SET cartridgeitemtypes_id = 90001
    WHERE snmp_property IN ('tonerblack', 'tonercyan', 'tonermagenta', 'toneryellow');

INSERT INTO glpi_printers (id, name, entities_id, is_recursive, is_deleted, is_template, printermodels_id, date_creation, date_mod)
    SELECT @p0 + seq, CONCAT('Imprimante banc ', seq), 0, 0, 0, 0, 90001, NOW(), NOW() FROM seq_1_to_2500;

-- Niveaux courants (inventaire) : de 3 à 97 %, répartis sur le parc.
INSERT INTO glpi_printers_cartridgeinfos (printers_id, property, value, date_creation, date_mod)
    SELECT @p0 + p.seq, ELT(t.seq, 'tonerblack', 'tonercyan', 'tonermagenta', 'toneryellow'),
           ((p.seq * 7 + t.seq * 13) % 95) + 3, NOW(), NOW()
    FROM seq_1_to_2500 p JOIN seq_1_to_4 t;

-- Relevés : un par toner et par jour sur 120 jours ; le niveau baisse puis remonte à chaque changement de cartouche.
INSERT INTO glpi_plugin_printgestion_toner_readings
    (printers_id, property_name, level_percent, total_pages, bw_pages, color_pages, is_suspect, reading_date, entities_id, is_recursive)
    SELECT @p0 + p.seq, ELT(t.seq, 'tonerblack', 'tonercyan', 'tonermagenta', 'toneryellow'),
           100 - ((120 - d.seq) * (1 + (p.seq + t.seq) % 3)) % 100,
           100000 + (120 - d.seq) * (50 + p.seq % 100),
           70000 + (120 - d.seq) * (35 + p.seq % 70),
           30000 + (120 - d.seq) * (15 + p.seq % 30),
           0, CONCAT(CURDATE() - INTERVAL d.seq DAY, ' 00:00:00'), 0, 0
    FROM seq_1_to_2500 p JOIN seq_1_to_4 t JOIN seq_1_to_120 d;

-- Compteurs natifs de GLPI : 30 jours par imprimante.
INSERT INTO glpi_printerlogs (itemtype, items_id, total_pages, bw_pages, color_pages, `date`, date_creation, date_mod)
    SELECT 'Printer', @p0 + p.seq, 106000 + (30 - d.seq) * 60, 74200 + (30 - d.seq) * 42, 31800 + (30 - d.seq) * 18,
           CURDATE() - INTERVAL d.seq DAY, NOW(), NOW()
    FROM seq_1_to_2500 p JOIN seq_0_to_29 d;

-- Envois en cours (1 000 : en attente, expédiés, en transit) et 10 000 envois posés (historique).
INSERT INTO glpi_plugin_printgestion_expeditions
    (printers_id, toner_property, toner_color, statut, date_alert, date_shipped, group_id, entities_id, is_recursive, locations_id)
    SELECT @p0 + seq, 'tonerblack', 'black', ELT(1 + seq % 3, 'pending', 'shipped', 'transit'),
           NOW() - INTERVAL (seq % 30) DAY,
           IF(seq % 3 = 0, NULL, NOW() - INTERVAL (seq % 20) DAY),
           CONCAT('banc-', seq DIV 10), 0, 0, 0
    FROM seq_1_to_1000;
INSERT INTO glpi_plugin_printgestion_expeditions
    (printers_id, toner_property, toner_color, statut, date_alert, date_shipped, date_installed, group_id, entities_id, is_recursive, locations_id)
    SELECT @p0 + 1 + (seq % 2500), ELT(1 + seq % 4, 'tonerblack', 'tonercyan', 'tonermagenta', 'toneryellow'),
           ELT(1 + seq % 4, 'black', 'cyan', 'magenta', 'yellow'), 'installed',
           NOW() - INTERVAL (100 + seq % 200) DAY, NOW() - INTERVAL (95 + seq % 200) DAY, NOW() - INTERVAL (90 + seq % 200) DAY,
           CONCAT('histo-', seq DIV 20), 0, 0, 0
    FROM seq_1_to_10000;

-- Tâches du plugin lançables en ligne de commande, en attente.
UPDATE glpi_crontasks SET state = 1, allowmode = 3 WHERE itemtype LIKE 'PluginPrintgestion%';
