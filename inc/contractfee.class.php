<?php
/**
 * PluginPrintgestionContractfee — forfaits mensuels d'un contrat (1.0.8), dans l'onglet natif « Coûts » de sa fiche.
 *
 * Un contrat peut avoir plusieurs forfaits (maintenance, Easy Print…) : ils s'additionnent. Chacun est facturé une seule
 * fois pour tout le contrat, quel que soit le nombre d'imprimantes, tant que le contrat est en cours, même sans page
 * imprimée : une ligne de plus dans la Facturation, l'export et l'envoi programmé, au client du contrat.
 *
 * Changer un montant n'ajoute pas un forfait : c'est une version de plus du même (version_of), à partir d'une date. Seul le
 * début de chaque version est écrit ; elle vaut jusqu'à la veille de la suivante, et le tout jusqu'à la fin du forfait
 * (date_end de sa première version). Retirer un changement rend donc le montant d'avant, sans rien d'autre à réécrire.
 *
 * Un forfait se met sur le contrat ou sur l'imprimante (PluginPrintgestionPrinterrate), jamais les deux : la saisie le
 * refuse, et la Facturation ne compte pas celui de l'imprimante les jours où son contrat en a un.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionContractfee {

    const TABLE = 'glpi_plugin_printgestion_contractfees';

    /** Imprimantes nommées au plus dans un refus. */
    const NAMES_SHOWN = 3;

    /** Un contrat se remplit en quelques jours : ses imprimantes liées pendant ce temps comptent ensemble, depuis le début. */
    const SETUP_DAYS = 7;

    // ── Règles, sans base ──────────────────────────────────────────────────────

    /**
     * Versions qui s'appliquent d'un forfait, à partir de ses lignes : chacune jusqu'à la veille de la suivante, la dernière
     * jusqu'à la fin du forfait. Une version qui commencerait après cette fin ne sert pas.
     *
     * @return array liste de ['id', 'root', 'contracts_id', 'name', 'amount', 'from', 'to' (null : sans fin)]
     */
    public static function timeline(array $rows): array {
        $day = static fn($value): ?string => ($value === null || $value === '') ? null : substr((string) $value, 0, 10);
        usort($rows, static fn(array $a, array $b): int => [(string) $a['date_start'], (int) $a['id']] <=> [(string) $b['date_start'], (int) $b['id']]);
        $stop = null;
        foreach ($rows as $row) {
            if ((int) $row['version_of'] === 0) {
                $stop = $day($row['date_end'] ?? null);
            }
        }
        $out = [];
        foreach ($rows as $i => $row) {
            $from = (string) $day($row['date_start']);
            $to   = isset($rows[$i + 1]) ? date('Y-m-d', strtotime($day($rows[$i + 1]['date_start']) . ' -1 day')) : null;
            if ($stop !== null && ($to === null || $to > $stop)) {
                $to = $stop;
            }
            if ($to !== null && $to < $from) {
                continue;
            }
            $out[] = [
                'id'           => (int) $row['id'],
                'root'         => (int) $row['version_of'] ?: (int) $row['id'],
                'contracts_id' => (int) $row['contracts_id'],
                'name'         => (string) $row['name'],
                'amount'       => (float) $row['amount'],
                'from'         => $from,
                'to'           => $to,
            ];
        }
        return $out;
    }

    /** Versions d'un forfait bornées à des jours : la période demandée et les jours où le contrat est en cours. */
    public static function clip(array $versions, string $from, string $to): array {
        $out = [];
        foreach ($versions as $version) {
            $first = max($version['from'], $from);
            $last  = $version['to'] === null ? $to : min($version['to'], $to);
            if ($first <= $last) {
                $out[] = ['from' => $first, 'to' => $last] + $version;
            }
        }
        return $out;
    }

    /**
     * Mois entamés de chaque version, sans prorata (réglage coupé) : un mois civil touché compte une fois, dans la dernière
     * version qui le touche. Un forfait arrêté le 10 doit donc encore son mois ; un montant changé le 16 ne le doit pas deux fois.
     *
     * @param array $versions versions bornées (clip()), dans l'ordre
     * @return int[] mois par version, mêmes clés
     */
    public static function monthsWithoutProrata(array $versions): array {
        $owner = [];
        foreach ($versions as $key => $version) {
            $month = substr($version['from'], 0, 7);
            while ($month <= substr($version['to'], 0, 7)) {
                $owner[$month] = $key;
                $month         = date('Y-m', strtotime($month . '-01 +1 month'));
            }
        }
        $out = array_fill_keys(array_keys($versions), 0);
        foreach ($owner as $key) {
            $out[$key]++;
        }
        return $out;
    }

    /**
     * Client qui reçoit les forfaits d'un contrat : l'entité du contrat ; mais un contrat rangé plus haut (racine, groupe)
     * dont toutes les imprimantes sont chez un même client va à ce client. Imprimantes hors de l'entité du contrat : ignorées.
     *
     * @param int      $own       entité du contrat
     * @param int[]    $entities  entités de ses imprimantes
     * @param callable $ancestors entité => ses entités parentes
     */
    public static function clientOf(int $own, array $entities, callable $ancestors): int {
        $common = null;
        foreach (array_unique(array_map('intval', $entities)) as $entity) {
            $chain = array_merge(array_map('intval', array_values($ancestors($entity))), [$entity]);
            if (!in_array($own, $chain, true)) {
                continue;
            }
            $common = $common === null ? $chain : array_intersect($common, $chain);
        }
        $best  = $own;
        $depth = -1;
        foreach ($common ?? [] as $entity) {
            $level = count($ancestors($entity));
            if ($level > $depth) {
                [$best, $depth] = [$entity, $level];
            }
        }
        return $best;
    }

    // ── Lecture ────────────────────────────────────────────────────────────────

    /** Table posée ou non, une fois par requête (ready()). */
    private static ?bool $ready = null;

    /**
     * La table elle-même, pas le contrôle général du schéma : occupé ailleurs, il répond « non » et un rapport partirait sans ses
     * forfaits. Absente (base restaurée) : elle est posée ici. Hors GLPI (tests), toujours vrai.
     */
    private static function ready(): bool {
        global $DB;

        return self::$ready ??= !class_exists('PluginPrintgestionSchema') || $DB->tableExists(self::TABLE)
            || (PluginPrintgestionSchema::ensureLate(true) && $DB->tableExists(self::TABLE));
    }

    /**
     * Forfaits de plusieurs contrats (null : tous), en une requête par paquet de 1 000.
     *
     * @return array contracts_id => [premier identifiant du forfait => ses versions (timeline())]
     */
    public static function of(?array $contracts_ids = null): array {
        global $DB;

        $wanted = $contracts_ids === null ? null : array_values(array_unique(array_filter(array_map('intval', $contracts_ids), static fn(int $id): bool => $id > 0)));
        if ($wanted === [] || !self::ready()) {
            return [];
        }
        $rows = [];
        foreach ($wanted === null ? [null] : array_chunk($wanted, 1000) as $chunk) {
            foreach ($DB->request(['FROM' => self::TABLE, 'ORDER' => ['id']] + ($chunk === null ? [] : ['WHERE' => ['contracts_id' => $chunk]])) as $row) {
                if ($chunk === null || in_array((int) $row['contracts_id'], $chunk, true)) {
                    $rows[(int) $row['contracts_id']][(int) $row['version_of'] ?: (int) $row['id']][(int) $row['id']] = $row;
                }
            }
        }
        return array_map(static fn(array $fees): array => array_map(static fn(array $versions): array => self::timeline(array_values($versions)), $fees), $rows);
    }

    /**
     * Jours où des contrats ont au moins un forfait, contrat en cours compris (règle sans base) : liste de [du, au].
     *
     * @param array $contracts contrats (id, begin_date, duration, renewal)
     * @param array $fees      of()
     */
    public static function coveredDays(array $contracts, array $fees, string $start, string $end): array {
        $out = [];
        foreach ($contracts as $contract) {
            $span = isset($fees[(int) $contract['id']]) ? PluginPrintgestionContractrate::inForceSpan($contract, $start, $end) : null;
            foreach ($span === null ? [] : $fees[(int) $contract['id']] as $versions) {
                foreach (self::clip($versions, $span[0], $span[1]) as $version) {
                    if ($version['amount'] > 0) {
                        $out[] = [$version['from'], $version['to']];
                    }
                }
            }
        }
        return $out;
    }

    /** Imprimantes liées à ces contrats : contracts_id => [0 : en service, 1 : à la corbeille] => [printers_id => entité]. */
    private static function links(array $contracts_ids): array {
        global $DB;

        $out = [];
        foreach (array_chunk($contracts_ids, 500) as $chunk) {
            foreach ($DB->request([
                'SELECT'     => ['ci.contracts_id', 'p.id', 'p.entities_id', 'p.is_deleted'],
                'DISTINCT'   => true,
                'FROM'       => 'glpi_printers AS p',
                'INNER JOIN' => ['glpi_contracts_items AS ci' => ['ON' => ['ci' => 'items_id', 'p' => 'id', ['AND' => ['ci.itemtype' => 'Printer']]]]],
                'WHERE'      => ['ci.contracts_id' => $chunk, 'p.is_template' => 0],
            ]) as $row) {
                if (in_array((int) ($row['contracts_id'] ?? 0), $chunk, true)) {
                    $out[(int) $row['contracts_id']][(int) ($row['is_deleted'] ?? 0)][(int) $row['id']] = (int) $row['entities_id'];
                }
            }
        }
        return $out;
    }

    /**
     * Imprimantes de ces contrats aujourd'hui : contracts_id => [printers_id => entité]. Celles de la corbeille seulement quand le
     * contrat n'en a plus d'autre : son client reste le même, et une vieille imprimante jetée ailleurs n'y change rien.
     */
    private static function printersOf(array $contracts_ids): array {
        return array_map(static fn(array $states): array => $states[0] ?? $states[1], self::links($contracts_ids));
    }

    /**
     * Imprimantes de ces contrats, chacune avec ses jours (GLPI ne date pas un lien : c'est l'historique qui le dit). Une imprimante
     * compte à partir du jour où elle a été liée, jusqu'à la veille du jour où elle a été déliée ou jetée : remplacer une imprimante
     * ne change donc rien aux mois d'avant. Les premiers jours d'un contrat (SETUP_DAYS), ses imprimantes se saisissent une à une :
     * seul compte ce qu'il en reste ensuite. L'historique est lu depuis le début : un contrat vide depuis un an a encore son client.
     *
     * @param bool $purged compter aussi les imprimantes supprimées définitivement (entité -1) : on ne sait plus à quel client elles
     *                     étaient, ni leur départ si elles n'avaient pas été déliées ('to' : null)
     * @return array contracts_id => liste de ['id', 'entity' (actuelle), 'from' (vide : depuis toujours), 'seen' (jour du lien), 'to' (null : toujours là)]
     */
    private static function presence(array $contracts_ids, bool $purged = false): array {
        global $DB;

        $links = self::links($contracts_ids);
        $moves = $entity = $trashed = $gone = [];
        foreach ($links as $states) {
            foreach ($states as $deleted => $printers) {
                $entity  += $printers;
                $trashed += $deleted === 1 ? $printers : [];
            }
        }
        try {
            foreach (array_chunk($contracts_ids, 500) as $chunk) {
                foreach ($DB->request([
                    'SELECT' => ['items_id', 'date_mod', 'linked_action', 'old_value', 'new_value'],
                    'FROM'   => 'glpi_logs',
                    'WHERE'  => ['itemtype' => 'Contract', 'items_id' => $chunk, 'itemtype_link' => 'Printer', 'linked_action' => [Log::HISTORY_ADD_RELATION, Log::HISTORY_DEL_RELATION]],
                    'ORDER'  => ['date_mod', 'id'],
                ]) as $row) {
                    $added = (int) $row['linked_action'] === Log::HISTORY_ADD_RELATION;
                    // « nom (identifiant) », écrit par GLPI.
                    if (preg_match('/\((\d+)\)\s*$/', (string) $row[$added ? 'new_value' : 'old_value'], $m)) {
                        $moves[(int) $row['items_id']][(int) $m[1]][] = [substr((string) $row['date_mod'], 0, 10), $added, (string) $row['date_mod']];
                    }
                }
            }
            // Déliées depuis : leur client se lit sur leur fiche. Supprimées définitivement : on ne le sait plus, elles ne comptent pas.
            $left = array_keys(array_diff_key(array_replace([], ...array_values($moves)), $entity));
            foreach (array_chunk($left, 500) as $chunk) {
                foreach ($DB->request(['SELECT' => ['id', 'entities_id', 'is_deleted'], 'FROM' => 'glpi_printers', 'WHERE' => ['id' => $chunk, 'is_template' => 0]]) as $row) {
                    $entity[(int) $row['id']] = (int) $row['entities_id'];
                    $trashed                 += (int) $row['is_deleted'] === 1 ? [(int) $row['id'] => true] : [];
                }
            }
            $entity += $purged ? array_fill_keys($left, -1) : [];
            $moves = self::endLostLinks($moves, static fn(int $id, int $printer): bool => isset($links[$id][0][$printer]) || isset($links[$id][1][$printer]));
            foreach (array_chunk(array_keys($trashed), 500) as $chunk) {
                foreach ($DB->request([
                    'SELECT' => ['items_id', 'date_mod'],
                    'FROM'   => 'glpi_logs',
                    'WHERE'  => ['itemtype' => 'Printer', 'items_id' => $chunk, 'linked_action' => Log::HISTORY_DELETE_ITEM],
                    'ORDER'  => ['date_mod', 'id'],
                ]) as $row) {
                    $gone[(int) $row['items_id']] = substr((string) $row['date_mod'], 0, 10);
                }
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('facturation', 'Historique des contrats illisible : leurs imprimantes sont prises comme liées depuis toujours.', $e);
            $moves = $gone = [];
        }
        $out = [];
        foreach ($contracts_ids as $id) {
            $now = ($links[$id][0] ?? []) + ($links[$id][1] ?? []);
            // Plus aucune en service : la dernière jetée reste celle du contrat.
            $last  = isset($links[$id][0]) || $now === [] ? null : max(array_map(static fn(int $printer): string => $gone[$printer] ?? '', array_keys($now)));
            $spans = [];
            foreach (array_intersect_key($entity, $now + ($moves[$id] ?? [])) as $printer => $client) {
                $end = isset($trashed[$printer]) && !(isset($now[$printer]) && ($gone[$printer] ?? '') === $last) ? $gone[$printer] ?? '' : null;
                $open = isset($now[$printer]) || ($client === -1 && end($moves[$id][$printer])[1]);
                foreach (self::linkedSpans($moves[$id][$printer] ?? [], $open) as [$from, $until]) {
                    $until = $end === null ? $until : min($until ?? $end, $end);
                    if ($until === null || $until > $from) {
                        $spans[] = ['id' => $printer, 'entity' => $client, 'from' => $from, 'seen' => $from, 'to' => $until === null ? null : date('Y-m-d', strtotime($until . ' -1 day'))];
                    }
                }
            }
            $first = $spans === [] ? '' : min(array_column($spans, 'from'));
            if ($first !== '') {
                $ready = date('Y-m-d', strtotime($first . ' +' . self::SETUP_DAYS . ' days'));
                // Contrat vidé dès ces premiers jours : ce sont quand même ses imprimantes.
                $spans = array_map(static fn(array $span): array => $span['from'] <= $ready ? ['from' => ''] + $span : $span,
                    array_filter($spans, static fn(array $span): bool => $span['to'] === null || $span['to'] >= $ready) ?: $spans);
            }
            $out[$id] = array_values($spans);
        }
        return $out;
    }

    /** Jours où les imprimantes de ces contrats y ont été, premiers jours d'un contrat compris (presence()) : contracts_id => [printers_id => liste de [du, au]]. */
    public static function daysLinked(array $contracts_ids): array {
        $out = [];
        foreach ($contracts_ids === [] ? [] : self::presence($contracts_ids, true) as $id => $spans) {
            foreach ($spans as $span) {
                $out[$id][$span['id']][] = [$span['from'], $span['to']];
            }
        }
        return $out;
    }

    /** Liée ce jour-là ? Rien à l'historique : on ne sait pas, comptée comme liée. */
    public static function isLinkedOn(array $spans, string $day): bool {
        return $spans === [] || array_filter($spans, static fn(array $span): bool => $span[0] <= $day && ($span[1] === null || $span[1] >= $day)) !== [];
    }

    /** Jours où cela change : l'arrivée, et le lendemain du dernier jour. */
    public static function linkBoundaries(array $spans): array {
        return array_values(array_filter(array_merge(array_column($spans, 0),
            array_map(static fn(array $span): string => $span[1] === null ? '' : date('Y-m-d', strtotime($span[1] . ' +1 day')), $spans))));
    }

    /**
     * Lien disparu sans retrait à l'historique (règle sans base) : un transfert de GLPI l'efface en base sans rien écrire. Il a donc pris
     * fin au premier changement d'entité, après le lien, vers une entité qui ne voit pas le contrat : d'un site à l'autre d'un même
     * client, GLPI garde le lien. Aucun de ceux-là : au dernier changement connu.
     *
     * @param array    $moves   voir linkedSpans(), avec l'heure en troisième : livrée puis liée le même jour, seul compte ce qui suit le lien
     * @param array    $changes ses changements d'entité (PluginPrintgestionBilling::getEntityChanges())
     * @param callable $sees    (entité, jour) : le contrat y est visible ?
     */
    public static function endedByTransfer(array $moves, array $changes, callable $sees): array {
        $last  = end($moves);
        $after = $last === false || !$last[1] ? [] : array_values(array_filter($changes, static fn(array $change): bool => (string) $change['date'] > $last[2]));
        $away  = array_filter($after, static fn(array $change): bool => !$sees((int) $change['new'], substr((string) $change['date'], 0, 10)));
        $end   = $away === [] ? end($after) : current($away);
        return $end === false ? $moves : array_merge($moves, [[substr((string) $end['date'], 0, 10), false, (string) $end['date']]]);
    }

    /**
     * Les mêmes déplacements, où un lien disparu sans retrait à l'historique a sa fin (endedByTransfer()).
     *
     * @param array    $moves  contracts_id => [printers_id => déplacements]
     * @param callable $linked (contracts_id, printers_id) : liée aujourd'hui ?
     */
    public static function endLostLinks(array $moves, callable $linked): array {
        global $DB;

        $lost = [];
        foreach ($moves as $id => $printers) {
            foreach ($printers as $printer => $list) {
                if ($list !== [] && end($list)[1] && !$linked($id, $printer)) {
                    $lost[] = [$id, $printer, end($list)[0]];
                }
            }
        }
        // Lus depuis le plus ancien de ces liens : un transfert d'avant la période l'a peut-être déjà effacé.
        if ($lost === []) {
            return $moves;
        }
        $since     = min(array_column($lost, 2));
        $changes   = PluginPrintgestionBilling::getEntityChanges($since);
        $moved     = PluginPrintgestionBilling::getEntityChanges($since, 'Contract');
        $contracts = [];
        foreach (array_chunk(array_values(array_unique(array_column($lost, 0))), 500) as $chunk) {
            foreach ($DB->request(['SELECT' => ['id', 'entities_id', 'is_recursive'], 'FROM' => 'glpi_contracts', 'WHERE' => ['id' => $chunk]]) as $row) {
                $contracts[(int) $row['id']] = $row;
            }
        }
        foreach ($lost as [$id, $printer]) {
            $moves[$id][$printer] = self::endedByTransfer($moves[$id][$printer], $changes[$printer] ?? [], static function (int $entity, string $day) use ($id, $contracts, $moved): bool {
                if (!isset($contracts[$id])) {
                    return false;
                }
                // Entité du contrat ce soir-là : il a pu être déplacé depuis, ou avec l'imprimante.
                $later = array_filter($moved[$id] ?? [], static fn(array $change): bool => substr((string) $change['date'], 0, 10) > $day);
                $own   = $later === [] ? (int) $contracts[$id]['entities_id'] : (int) current($later)['old'];
                return PluginPrintgestionContractrate::visibleFrom([['entities_id' => $own] + $contracts[$id]], $entity, self::ancestors($entity)) !== [];
            });
        }
        return $moves;
    }

    /**
     * Imprimantes qui parlent encore pour un contrat qui n'en a plus : celles qui y étaient depuis un jour donné, sinon les dernières
     * parties. Supprimée définitivement sans avoir été déliée, son départ n'est écrit nulle part : elle ne parle que si aucune autre n'est
     * partie après son arrivée.
     *
     * @return array contracts_id => printers_id[]
     */
    private static function lastPrinters(array $contracts_ids, string $since): array {
        return array_map(static function (array $sites) use ($since): array {
            $last  = static fn(array $site): string => $site['to'] ?? '9999-12-31';
            $dated = array_filter($sites, static fn(array $site): bool => $site['to'] !== null);
            if ($dated !== [] && max(array_column($dated, 'to')) >= max(array_merge([''], array_column(array_diff_key($sites, $dated), 'seen')))) {
                $sites = $dated;
            }
            $from = $sites === [] ? '' : min($since, max(array_map($last, $sites)));
            return array_values(array_unique(array_column(array_filter($sites, static fn(array $site): bool => $last($site) >= $from), 'id')));
        }, $contracts_ids === [] ? [] : self::presence($contracts_ids, true));
    }

    /**
     * Jours où une imprimante a été liée (règle sans base) : liste de [du (vide : depuis toujours), jour de son départ (null : toujours là)].
     *
     * @param array $moves [jour, liée (vrai) ou déliée (faux), …], du plus ancien au plus récent
     * @param bool  $now   liée aujourd'hui
     */
    public static function linkedSpans(array $moves, bool $now): array {
        $out  = [];
        $from = $moves === [] || !$moves[0][1] ? '' : null;
        $day  = '';
        foreach ($moves as [$day, $added]) {
            if ($added) {
                $from ??= $day;
            } elseif ($from !== null) {
                $out[] = [$from, $day];
                $from  = null;
            }
        }
        return $now ? array_merge($out, [[$from ?? $day, null]]) : $out;
    }

    /**
     * Client qui reçoit les forfaits de ces contrats, jour par jour : comme les pages, ils restent à l'ancien client jusqu'à la veille
     * d'un transfert (du contrat ou de ses imprimantes), et suivent les imprimantes du contrat ce jour-là (presence()). Réglage
     * « changement de client » coupé : le client d'aujourd'hui ; un contrat qui n'a plus d'imprimante reste à celui de la dernière.
     *
     * @param array $contracts contrats (id, entities_id ; 'span' : [du, au], sinon toute la période)
     * @return array contracts_id => liste de [du, au, entité]
     */
    public static function clientsOf(array $contracts, string $start, string $end): array {
        $ids   = array_values(array_unique(array_map('intval', array_column($contracts, 'id'))));
        $split = PluginPrintgestionBilling::getSettings()['split_entity'];
        $sites = $split ? self::presence($ids) : array_map(static fn(array $printers): array => array_map(
            static fn(int $id, int $entity): array => ['id' => $id, 'entity' => $entity, 'from' => '', 'seen' => '', 'to' => null], array_keys($printers), $printers), self::printersOf($ids));
        $empty = $split ? [] : array_fill_keys(array_diff($ids, array_keys($sites)), true);
        $sites += $empty === [] ? [] : self::presence(array_keys($empty));
        // Contrat vide au début de la période : le client de ses dernières imprimantes se lit le jour de leur départ, pas aujourd'hui
        // (elles sont peut-être au stock).
        $since = $start;
        foreach ($sites as $list) {
            if (array_filter($list, static fn(array $site): bool => $site['from'] <= $start && ($site['to'] === null || $site['to'] >= $start)) === []) {
                $since = min($since, max(array_merge([''], array_filter(array_column($list, 'to'), static fn(?string $day): bool => $day !== null && $day < $start))) ?: $start);
            }
        }
        $moves = $split || $empty !== []
            ? ['Contract' => $split ? PluginPrintgestionBilling::getEntityChanges($start, 'Contract') : [], 'Printer' => PluginPrintgestionBilling::getEntityChanges($since)] : [];
        $out   = [];
        foreach ($contracts as $contract) {
            $id       = (int) $contract['id'];
            $out[$id] = self::clientParts($contract, $sites[$id] ?? [], $split || isset($empty[$id]) ? $moves : [], ...($contract['span'] ?? [$start, $end]));
        }
        return $out;
    }

    /**
     * Client d'un contrat, jour par jour (règle sans base) : liste de [du, au, entité].
     *
     * @param array $sites ses imprimantes (presence())
     * @param array $moves changements d'entité : ['Contract' => …, 'Printer' => …] (PluginPrintgestionBilling::getEntityChanges())
     */
    private static function clientParts(array $contract, array $sites, array $moves, string $start, string $end): array {
        $own  = PluginPrintgestionBillingcounters::entityParts((int) $contract['entities_id'], $moves['Contract'][(int) $contract['id']] ?? [], $start, $end);
        $cuts = array_column($own, 0);
        foreach ($sites as $key => $site) {
            $sites[$key]['parts'] = PluginPrintgestionBillingcounters::entityParts($site['entity'], $moves['Printer'][$site['id']] ?? [], min($start, $site['to'] ?? $start), max($end, $site['seen']));
            $cuts = array_merge($cuts, [$site['from']], $site['to'] === null ? [] : [date('Y-m-d', strtotime($site['to'] . ' +1 day'))], array_column($sites[$key]['parts'], 0));
        }
        $at  = static fn(array $parts, string $day): int => (int) current(array_filter($parts, static fn(array $part): bool => $part[1] >= $day))[2];
        $out = [];
        foreach (PluginPrintgestionBillingcounters::split($start, $end, $cuts) as [$from, $to]) {
            $here = array_filter($sites, static fn(array $site): bool => $site['from'] <= $from && ($site['to'] === null || $site['to'] >= $from));
            if ($here === []) {
                // Aucune ce jour-là : la dernière partie dit encore qui est le client. Un rapport déjà envoyé reste donc vrai quand la
                // remplaçante arrive.
                $gone = array_filter($sites, static fn(array $site): bool => $site['to'] !== null && $site['to'] < $from);
                $day  = $gone === [] ? '' : max(array_column($gone, 'to'));
                $here = array_filter($gone, static fn(array $site): bool => $site['to'] === $day);
            }
            if ($here === []) {
                // Aucune avant non plus : la prochaine à arriver.
                $later = array_filter($sites, static fn(array $site): bool => $site['from'] > $from);
                $next  = $later === [] ? '' : min(array_column($later, 'from'));
                $here  = array_filter($later, static fn(array $site): bool => $site['from'] === $next);
            }
            // Une imprimante partie : son client du dernier jour, pas celui d'après (retour au stock).
            $client = self::clientOf($at($own, $from), array_map(static fn(array $site): int => $at($site['parts'], min($site['to'] ?? '9999', max($from, $site['seen']))), $here), [self::class, 'ancestors']);
            $last   = count($out) - 1;
            if ($last >= 0 && $out[$last][2] === $client) {
                $out[$last][1] = $to;
            } else {
                $out[] = [$from, $to, $client];
            }
        }
        return $out;
    }

    /** Client qui reçoit aujourd'hui les forfaits de ces contrats (id, entities_id) : contracts_id => entité. */
    private static function clientsToday(array $contracts): array {
        $today = date('Y-m-d');
        return array_map(static fn(array $parts): int => $parts[0][2],
            $contracts === [] ? [] : self::clientsOf(array_map(static fn(array $contract): array => ['span' => [$today, $today]] + $contract, $contracts), $today, $today));
    }

    /** Entités parentes d'une entité, sans elle-même (GLPI rend la racine comme parente d'elle-même), lues une fois. */
    private static function ancestors(int $entity): array {
        static $known = [];
        return $known[$entity] ??= function_exists('getAncestorsOf') ? array_values(array_diff(array_map('intval', getAncestorsOf('glpi_entities', $entity)), [$entity])) : [];
    }

    // ── Facturation ────────────────────────────────────────────────────────────

    /**
     * Lignes de facturation des forfaits sur une période, même forme que celles des imprimantes
     * (PluginPrintgestionBilling::computeForPeriod()), sans imprimante ni page : une par forfait, une de plus si son montant
     * ou son client change en cours de période.
     *
     * @param array $allowed entités demandées (PluginPrintgestionBilling::allowedEntities()) : entities_id => true
     */
    public static function linesFor(string $start, string $end, array $allowed): array {
        global $DB;

        $fees = $allowed === [] || $end < $start ? [] : array_filter(self::of(), static fn(int $id): bool => $id > 0, ARRAY_FILTER_USE_KEY);
        if ($fees === []) {
            return [];
        }
        $contracts = [];
        foreach (array_chunk(array_keys($fees), 500) as $chunk) {
            foreach ($DB->request([
                'SELECT' => ['id', 'name', 'begin_date', 'duration', 'renewal', 'entities_id', 'is_recursive'],
                'FROM'   => 'glpi_contracts',
                'WHERE'  => ['id' => $chunk, 'is_deleted' => 0, 'is_template' => 0],
            ]) as $row) {
                $span = isset($fees[(int) $row['id']]) ? PluginPrintgestionContractrate::inForceSpan($row, $start, $end) : null;
                if ($span !== null) {
                    $contracts[(int) $row['id']] = $row + ['span' => $span];
                }
            }
        }
        if ($contracts === []) {
            return [];
        }
        $clients = self::clientsOf($contracts, $start, $end);
        $prorata = PluginPrintgestionBilling::getSettings()['prorate_price'];
        $rows    = [];
        foreach ($contracts as $id => $contract) {
            foreach ($fees[$id] as $versions) {
                $parts = [];
                foreach ($clients[$id] as [$from, $to, $client]) {
                    foreach (self::clip($versions, $from, $to) as $version) {
                        $parts[] = $version + ['client' => $client];
                    }
                }
                $whole = $prorata ? [] : self::monthsWithoutProrata($parts);
                foreach ($parts as $key => $version) {
                    $months = $prorata ? PluginPrintgestionPeriod::monthsInForce($version['from'], $version['to']) : (float) $whole[$key];
                    $price  = PluginPrintgestionPrinterrate::contractPriceFor($version['amount'], $months);
                    if ($price > 0 && isset($allowed[$version['client']])) {
                        $rows[] = self::line($contract, $version['client'], $version, $months, $price, $start, $end);
                    }
                }
            }
        }
        $names = [];
        foreach (array_chunk(array_values(array_unique(array_column($rows, 'entities_id'))), 500) as $chunk) {
            foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_entities', 'WHERE' => ['id' => $chunk]]) as $entity) {
                $names[(int) $entity['id']] = (string) $entity['completename'];
            }
        }
        return array_map(static fn(array $row): array => ['entity_name' => $names[$row['entities_id']] ?? ''] + $row, $rows);
    }

    /** Une ligne de forfait. contractfees_id : la version facturée (0 ou absent sur la ligne d'une imprimante). */
    private static function line(array $contract, int $client, array $version, float $months, float $price, string $start, string $end): array {
        $name = trim((string) $contract['name']);
        return [
            'contractfees_id'      => $version['id'],
            'fee_root'             => $version['root'],
            'fee_name'             => $version['name'],
            'printers_id'          => 0,
            'printer_name'         => '',
            'serial'               => '',
            'entities_id'          => $client,
            'contracts_id'         => (int) $contract['id'],
            'contract_name'        => $name !== '' ? $name : '#' . (int) $contract['id'],
            'period_start'         => $version['from'],
            'period_end'           => $version['to'],
            'segment_label'        => $version['from'] > $start || $version['to'] < $end ? PluginPrintgestionPeriod::describe($version['from'], $version['to']) : '',
            'pages_nb'             => 0,
            'pages_color'          => 0,
            'start_nb'             => 0,
            'end_nb'               => 0,
            'start_color'          => 0,
            'end_color'            => 0,
            'start_date'           => '',
            'end_date'             => '',
            'last_reading'         => null,
            'rate_nb'              => 0.0,
            'rate_color'           => 0.0,
            'nb_own'               => false,
            'color_own'            => false,
            'pages_cost'           => 0.0,
            'contract_price'       => $version['amount'],
            'months'               => $months,
            'contract_price_total' => $price,
            'total_cost'           => $price,
            'is_deleted'           => false,
            'flags'                => [],
            'flags_codes'          => '',
            'flags_text'           => '',
            'to_check'             => false,
        ];
    }

    /**
     * Lignes sans les imprimantes écartées d'un envoi programmé. Un forfait reste tant qu'une imprimante de son contrat reste ;
     * toutes écartées, c'est le contrat entier qui n'est pas voulu. Contrat qui n'a plus d'imprimante : ses dernières en décident
     * (deux envois pour un client ne comptent pas tous les deux le même forfait). Jamais eu d'imprimante : il garde le sien.
     *
     * @param int[] $excluded imprimantes
     */
    public static function withoutPrinters(array $rows, array $excluded): array {
        if ($excluded === []) {
            return $rows;
        }
        $contracts = array_values(array_unique(array_map('intval', array_column(array_filter($rows, [self::class, 'isLine']), 'contracts_id'))));
        // Une imprimante du rapport compte même jetée depuis, ou retirée du contrat depuis : ses pages y sont, le forfait aussi. Pas pour
        // le seul relevé du jour de son retrait : le contrat n'a plus un jour avec elle.
        $printers = array_filter($rows, static fn(array $row): bool => !self::isLine($row));
        $present  = array_fill_keys(array_map('intval', array_column($printers, 'printers_id')), true);
        $kept     = array_column(array_filter($printers, static fn(array $row): bool => empty($row['closing']) && !in_array((int) $row['printers_id'], $excluded, true)), 'contracts_id', 'contracts_id');
        $links    = self::links($contracts);
        $decide   = array_map(static fn(array $states): array => array_keys(($states[0] ?? $states[1]) + array_intersect_key($states[1] ?? [], $present)), $links)
            + array_filter(self::lastPrinters(array_values(array_diff($contracts, array_keys($links))), min(array_column($rows, 'period_start') ?: [''])));
        $dropped  = array_diff_key(array_filter($decide, static fn(array $printers): bool => array_diff($printers, $excluded) === []), $kept);
        return array_values(array_filter($rows, static fn(array $row): bool => self::isLine($row)
            ? !isset($dropped[(int) $row['contracts_id']])
            : !in_array((int) $row['printers_id'], $excluded, true)));
    }

    /**
     * Ce que l'auteur d'un envoi programmé doit savoir des forfaits de ses contrats : facturés à un autre client que celui de
     * l'envoi, ils n'y sont pas ; avec plusieurs envois pour le même client, chacun les compte en entier.
     *
     * @param int[] $checked  imprimantes de l'envoi
     * @param int[] $excluded imprimantes décochées
     * @param int[] $scope    entités de l'envoi
     * @param bool  $several  le client a un autre envoi
     * @return string[]
     */
    public static function scheduleNotes(array $checked, array $excluded, array $scope, bool $several): array {
        global $DB;

        $fees   = self::of();
        $linked = $fees === [] ? [] : self::printersOf(array_keys($fees));
        $former = $several ? self::lastPrinters(array_values(array_diff(array_keys($fees), array_keys($linked))), date('Y-m-d')) : [];
        $asked  = [];
        foreach (array_keys($fees) as $id) {
            $printers = array_keys($linked[$id] ?? []);
            // Aucune imprimante à cocher : rien ne retire ce forfait d'un envoi, chacun le compte en entier. Sauf ses dernières, décochées.
            $alone = array_intersect($printers, array_merge($checked, $excluded)) === [];
            if ($alone ? $several && (($former[$id] ?? []) === [] || array_diff($former[$id], $excluded) !== []) : array_intersect($printers, $checked) !== []) {
                $asked[$id] = $alone;
            }
        }
        // Contrats et clients lus en une fois : le nombre de requêtes ne dépend pas du parc.
        $contracts = [];
        foreach (array_chunk(array_keys($asked), 500) as $chunk) {
            foreach ($DB->request(['FROM' => 'glpi_contracts', 'WHERE' => ['id' => $chunk, 'is_deleted' => 0, 'is_template' => 0]]) as $contract) {
                if (isset($asked[(int) $contract['id']]) && self::coveredDays([$contract], $fees, date('Y-m-d'), '9999-12-31') !== []) {
                    $contracts[(int) $contract['id']] = $contract;
                }
            }
        }
        $clients = self::clientsToday($contracts);
        $out     = [];
        foreach (array_intersect_key($asked, $contracts) as $id => $alone) {
            $name   = PluginPrintgestionContractrate::shownName($contracts[$id]);
            $client = $clients[$id];
            if (!in_array($client, $scope, true)) {
                if ($alone) {
                    continue;
                }
                $out[] = sprintf(__('Le forfait du contrat « %1$s » est facturé à %2$s : il n\'est pas dans ce rapport.', 'printgestion'), $name,
                    Session::haveAccessToEntity($client) ? '« ' . Dropdown::getDropdownName('glpi_entities', $client) . ' »' : __('un autre client', 'printgestion'));
            } elseif ($several && ($alone || array_intersect(array_keys($linked[$id]), $excluded) !== [])) {
                $out[] = sprintf(__('Le forfait du contrat « %s » est compté en entier dans ce rapport : ne le facturez pas une seconde fois depuis un autre envoi.', 'printgestion'), $name);
            }
        }
        return $out;
    }

    /** Ligne d'un forfait (et non d'une imprimante) ? */
    public static function isLine(array $row): bool {
        return (int) ($row['contractfees_id'] ?? 0) > 0;
    }

    /** « Forfait Maintenance », sans répéter le mot quand le nom commence déjà par lui. */
    public static function label(string $name): string {
        return preg_match('/^forfait/iu', $name) ? $name : sprintf(__('Forfait %s', 'printgestion'), $name);
    }

    // ── Jamais sur le contrat et sur l'imprimante ──────────────────────────────

    /** Suites de jours réunies quand elles se touchent, dans l'ordre : liste de ['from', 'to' (null : sans fin), …]. */
    private static function joined(array $spans): array {
        usort($spans, static fn(array $a, array $b): int => $a['from'] <=> $b['from']);
        $out = [];
        foreach ($spans as $span) {
            $last = count($out) - 1;
            if ($last >= 0 && ($out[$last]['to'] === null || $span['from'] <= date('Y-m-d', strtotime($out[$last]['to'] . ' +1 day')))) {
                $out[$last]['to'] = $out[$last]['to'] === null || $span['to'] === null ? null : max($out[$last]['to'], $span['to']);
            } else {
                $out[] = $span;
            }
        }
        return $out;
    }

    /**
     * Jours, à partir d'une date, où un contrat a au moins un forfait : liste de ['from', 'to']. 'to' null : sans fin, ou jusqu'à la
     * fin d'un contrat qui n'est pas terminé (il peut être prolongé, et son forfait avec lui).
     */
    private static function feeSpans(array $contract, array $fees, string $from): array {
        $end = PluginPrintgestionContractrate::inForceSpan($contract, $from, '9999-12-31')[1] ?? '';
        return self::joined(array_map(static fn(array $days): array => ['from' => $days[0], 'to' => $days[1] === $end && $end >= date('Y-m-d') ? null : $days[1]],
            self::coveredDays([$contract], $fees, $from, '9999-12-31')));
    }

    /**
     * Jours, à partir d'une date, où un contrat de l'imprimante a un forfait : liste de ['from', 'to' (null : sans fin), 'contract' (son
     * nom)]. Le forfait propre à l'imprimante ne vaut pas ces jours-là.
     */
    public static function pausesFor(int $printers_id, int $entities_id, string $from): array {
        $contracts = PluginPrintgestionContractrate::visibleContracts($printers_id, $entities_id);
        $fees      = $contracts === [] ? [] : self::of(array_column($contracts, 'id'));
        $out       = [];
        foreach ($fees === [] ? [] : $contracts as $contract) {
            foreach (self::feeSpans($contract, $fees, $from) as $span) {
                $out[] = $span + ['contract' => PluginPrintgestionContractrate::shownName($contract)];
            }
        }
        return self::joined($out);
    }

    /**
     * Date proposée pour un forfait propre à l'imprimante : le 1er du mois, sinon le premier jour sans forfait du contrat ; null
     * quand le contrat en a un aujourd'hui, sans fin.
     */
    public static function freeDay(int $printers_id, int $entities_id): ?string {
        $free  = static function (string $day) use ($printers_id, $entities_id): ?string {
            $first = self::pausesFor($printers_id, $entities_id, $day)[0] ?? null;
            return match (true) {
                $first === null || $first['from'] > $day => $day,
                $first['to'] === null                    => null,
                default                                  => date('Y-m-d', strtotime($first['to'] . ' +1 day')),
            };
        };
        $today = date('Y-m-d');
        $day   = $free($today);
        return $day === $today ? $free(date('Y-m-01')) : $day;
    }

    /**
     * Imprimantes liées à ce contrat qui ont leur propre forfait un des jours donnés (contrat en cours) : id => ['name' (vide quand
     * l'utilisateur ne voit pas l'imprimante), 'to' (dernier jour de ce forfait, null : sans fin)].
     */
    public static function printersWithFee(array $contract, string $from, ?string $to = null): array {
        $span = PluginPrintgestionContractrate::inForceSpan($contract, $from, $to ?? '9999-12-31');
        $out  = [];
        foreach ($span === null ? [] : self::ownFees((int) $contract['id']) as $id => $printer) {
            $days = array_filter($printer['spans'], static fn(array $own): bool => ($own['from'] === null || $own['from'] <= $span[1]) && ($own['to'] === null || $own['to'] >= $span[0]));
            if ($days !== []) {
                $out[$id] = ['name' => $printer['name'], 'to' => end($days)['to']];
            }
        }
        return $out;
    }

    /** Imprimantes liées à ce contrat qui ont leur propre forfait : id => ['name' (vide : pas visible), 'spans' (Printerrate::priceSpans())]. */
    private static function ownFees(int $contracts_id): array {
        global $DB;

        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['p.id', 'p.name', 'p.entities_id'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_printers AS p',
            'INNER JOIN' => ['glpi_contracts_items AS ci' => ['ON' => ['ci' => 'items_id', 'p' => 'id', ['AND' => ['ci.itemtype' => 'Printer']]]]],
            'WHERE'      => ['ci.contracts_id' => $contracts_id, 'p.is_deleted' => 0, 'p.is_template' => 0],
            'ORDER'      => ['p.name', 'p.id'],
        ]) as $row) {
            $id    = (int) $row['id'];
            $spans = PluginPrintgestionPrinterrate::priceSpans(PluginPrintgestionPrinterrate::getOverrideVersions($id));
            if ($spans !== [] && in_array($contracts_id, array_map('intval', array_column(PluginPrintgestionContractrate::visibleContracts($id, (int) $row['entities_id']), 'id')), true)) {
                $out[$id] = ['name' => PluginPrintgestionSecurity::canAccessPrinter($id) ? ((string) $row['name'] !== '' ? (string) $row['name'] : '#' . $id) : '', 'spans' => $spans];
            }
        }
        return $out;
    }

    /** Phrase d'un refus ou d'un avertissement : les imprimantes nommées (les premières), les autres comptées. */
    private static function describePrinters(array $printers): string {
        $names = array_slice(array_values(array_filter(array_column($printers, 'name'), static fn(string $name): bool => $name !== '')), 0, self::NAMES_SHOWN);
        $more  = count($printers) - count($names);
        $text  = implode(', ', array_map(static fn(string $name): string => '« ' . $name . ' »', $names));
        if ($more > 0) {
            $text .= ($text !== '' ? ' ' . __('et', 'printgestion') . ' ' : '') . sprintf(_n('%d autre imprimante', '%d autres imprimantes', $more, 'printgestion'), $more);
        }
        return $text;
    }

    // ── Écriture ───────────────────────────────────────────────────────────────

    /** Date saisie : null si vide, false si elle n'existe pas. */
    private static function parseDay(string $raw): string|null|false {
        return trim($raw) === '' ? null : PluginPrintgestionPrinterrate::parseFrom($raw);
    }

    /** Nom et montant saisis : ['name', 'amount', 'errors']. */
    private static function parseFee(string $raw_name, string $raw_amount): array {
        $name   = mb_substr(trim(preg_replace('/\s+/u', ' ', $raw_name) ?? ''), 0, 100);
        $amount = PluginPrintgestionPrinterrate::parsePrice($raw_amount);
        $errors = [];
        if ($name === '') {
            $errors[] = __('Donnez un nom au forfait (Maintenance, Easy Print…) : il est écrit sur la facturation.', 'printgestion');
        }
        if ($amount === null || $amount === false || $amount <= 0) {
            $errors[] = __('Montant : un nombre au-dessus de 0, 2 décimales au plus.', 'printgestion');
        }
        return ['name' => $name, 'amount' => (float) $amount, 'errors' => $errors];
    }

    /**
     * Un autre forfait du contrat porte déjà ce nom les mêmes jours : en ajouter un second les additionnerait, alors qu'on
     * voulait sans doute changer son montant.
     */
    private static function nameTaken(array $fees, string $name, int $except, string $from, ?string $to): bool {
        foreach ($fees as $root => $versions) {
            foreach ($root === $except ? [] : self::clip($versions, $from, $to ?? '9999-12-31') as $version) {
                if (mb_strtolower($version['name']) === mb_strtolower($name)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Des jours où le contrat n'a plus de forfait (repoussé, arrêté plus tôt, supprimé) : le forfait propre à une imprimante, arrêté la
     * veille ou repris le lendemain pour lui laisser la place, ne se prolonge pas seul. La phrase à afficher, vide s'il n'y en a pas.
     *
     * @param ?string $until dernier de ces jours (null : sans fin)
     */
    private static function stoppedNote(array $contract, string $day, ?string $until): string {
        $day = max($day, substr((string) $contract['begin_date'], 0, 10));
        if (($until !== null && $until < $day) || self::coveredDays([$contract], self::of([(int) $contract['id']]), $day, $day) !== []) {
            return '';
        }
        $eve  = date('Y-m-d', strtotime($day . ' -1 day'));
        $next = $until === null ? null : date('Y-m-d', strtotime($until . ' +1 day'));
        $by   = [];
        foreach (self::ownFees((int) $contract['id']) as $id => $printer) {
            $on      = array_filter($printer['spans'], static fn(array $span): bool => ($span['from'] === null || $span['from'] <= $day) && ($span['to'] === null || $span['to'] >= $day));
            $resumed = min(array_filter(array_column($printer['spans'], 'from'), static fn(?string $from): bool => $from > $day) ?: [null]);
            if ($on === [] && (in_array($eve, array_column($printer['spans'], 'to'), true) || ($next !== null && $resumed === $next))) {
                $by[(string) $resumed][$id] = $printer;
            }
        }
        $out = [];
        foreach ($by as $resumed => $printers) {
            $out[] = sprintf(match (true) {
                $resumed === ''            => __('Le forfait saisi sur %1$s reste arrêté au %4$s : à reprendre sur l\'imprimante si besoin.', 'printgestion'),
                $resumed > date('Y-m-d')   => __('Le forfait saisi sur %1$s n\'est pas compté du %2$s au %3$s : pour le compter, enregistrez-le sur l\'imprimante à partir du %2$s.', 'printgestion'),
                // Déjà repris : la date seule ne change pas un forfait en cours (Printerrate::saveFor()).
                default                    => __('Le forfait saisi sur %1$s n\'est pas compté du %2$s au %3$s : pour le compter, videz-le sur l\'imprimante à partir du %2$s, puis remettez-le à la même date.', 'printgestion'),
            }, self::describePrinters($printers), Html::convDate($day), $resumed === '' ? '' : Html::convDate(date('Y-m-d', strtotime($resumed . ' -1 day'))), Html::convDate($eve));
        }
        return implode(' ', $out);
    }

    /** Refus quand une imprimante du contrat a déjà son propre forfait ces jours-là, chaîne vide sinon. */
    private static function printerRefusal(array $contract, string $from, ?string $to): string {
        $printers = self::printersWithFee($contract, $from, $to);
        if ($printers === []) {
            return '';
        }
        $ends = array_column($printers, 'to');
        return in_array(null, $ends, true)
            ? sprintf(__('Rien enregistré : un forfait est déjà saisi sur %s, il serait compté deux fois. Retirez-le d\'abord dans l\'onglet « Coût à la page » de l\'imprimante.', 'printgestion'), self::describePrinters($printers))
            : sprintf(__('Rien enregistré : un forfait était saisi sur %1$s jusqu\'au %2$s, il serait compté deux fois. Faites commencer celui du contrat le %3$s.', 'printgestion'), self::describePrinters($printers),
                Html::convDate(max($ends)), Html::convDate(date('Y-m-d', strtotime(max($ends) . ' +1 day'))));
    }

    /**
     * Écrit dans l'historique du contrat, et fait recalculer la Facturation. Jamais de montant dans l'historique : il se lit sans le
     * droit de voir les tarifs. $detail : le montant, pour le journal du plugin.
     */
    private static function done(int $contracts_id, string $text, string $detail = ''): void {
        Log::history($contracts_id, Contract::class, [0, '', 'Print Gestion : ' . $text], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        PluginPrintgestionLogger::info('facturation', sprintf('Contrat %1$d, utilisateur %2$d : %3$s%4$s', $contracts_id, (int) Session::getLoginUserID(), $text, $detail !== '' ? ' (' . $detail . ')' : ''));
        PluginPrintgestionBilling::invalidateCache();
    }

    /** Un forfait en plus, à partir d'une date (le 1er du mois en cours si vide), jusqu'à une date ou sans fin. @return string[] erreurs */
    public static function addFee(Contract $contract, string $raw_name, string $raw_amount, string $raw_from, string $raw_to): array {
        global $DB;

        ['name' => $name, 'amount' => $amount, 'errors' => $errors] = self::parseFee($raw_name, $raw_amount);
        $from = PluginPrintgestionPrinterrate::parseFrom($raw_from);
        $to   = self::parseDay($raw_to);
        if ($from === false || $to === false) {
            $errors[] = __('Dates : une date valide, ou vide.', 'printgestion');
        } elseif ($to !== null && $to < $from) {
            $errors[] = __('La fin est avant le début.', 'printgestion');
        }
        if ($errors !== []) {
            return $errors;
        }
        if (!self::ready()) {
            return [__('Forfaits indisponibles : la base n\'est pas à jour (détail dans le journal printgestion).', 'printgestion')];
        }
        $id = (int) $contract->getID();
        if (self::nameTaken(self::of([$id])[$id] ?? [], $name, 0, $from, $to)) {
            return [sprintf(__('Rien enregistré : ce contrat a déjà un forfait « %s ». Pour changer son montant, utilisez « Modifier » ; pour un forfait en plus, donnez un autre nom.', 'printgestion'), $name)];
        }
        $refusal = self::printerRefusal($contract->fields, $from, $to);
        if ($refusal !== '') {
            return [$refusal];
        }
        $DB->insert(self::TABLE, PluginPrintgestionEntityscope::forContract($id) + [
            'contracts_id'  => $id,
            'version_of'    => 0,
            'name'          => $name,
            'amount'        => $amount,
            'date_start'    => $from,
            'date_end'      => $to,
            'users_id'      => (int) Session::getLoginUserID(),
            'date_creation' => date('Y-m-d H:i:s'),
        ]);
        self::done($id, sprintf(__('forfait « %1$s » ajouté, %2$s.', 'printgestion'), $name, PluginPrintgestionContractrate::describeDates($from, $to)), PluginPrintgestionBilling::formatMoney($amount) . '/mois');
        return [];
    }

    /** Un forfait de ce contrat : ses versions telles qu'en base et telles qu'elles s'appliquent, null s'il n'existe plus. */
    private static function find(int $contracts_id, int $root): ?array {
        global $DB;

        if ($root <= 0 || !self::ready()) {
            return null;
        }
        $rows = iterator_to_array($DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['contracts_id' => $contracts_id, 'OR' => ['id' => $root, 'version_of' => $root]],
            'ORDER' => ['date_start', 'id'],
        ]), false);
        $first = current(array_filter($rows, static fn(array $row): bool => (int) $row['id'] === $root && (int) $row['version_of'] === 0));
        return $first === false ? null : [
            'rows'     => $rows,
            'versions' => self::timeline($rows),
            'name'     => (string) $first['name'],
            'from'     => substr((string) $first['date_start'], 0, 10),
            'to'       => ($first['date_end'] ?? null) ? substr((string) $first['date_end'], 0, 10) : null,
        ];
    }

    private static function gone(): array {
        return [__('Ce forfait n\'existe plus sur ce contrat : rien n\'a changé.', 'printgestion')];
    }

    /** Jour jusqu'auquel « Modifier » remplace les changements déjà faits ; ceux qui sont prévus après restent. */
    private static function replacedUntil(array $versions, string $today): string {
        return max($today, self::shownVersion($versions, $today)['from'] ?? $today);
    }

    /**
     * Nouveau nom ou nouveau montant d'un forfait à partir d'une date : les jours d'avant gardent les leurs, les changements déjà
     * faits depuis cette date sont remplacés, ceux qui sont prévus plus tard restent. Une date avant le début du forfait
     * l'avance ; la date seule, sur un forfait pas encore commencé, le repousse. Un nouveau nom vaut aussi pour les changements prévus.
     *
     * @param ?string $note rendu : ce que l'utilisateur doit savoir en plus (stoppedNote())
     * @return string[] erreurs
     */
    public static function changeFee(Contract $contract, int $root, string $raw_name, string $raw_amount, string $raw_from, ?bool &$unchanged = null, ?string &$note = null): array {
        global $DB;

        $unchanged = false;
        $note      = '';
        $id        = (int) $contract->getID();
        $fee       = self::find($id, $root);
        if ($fee === null) {
            return self::gone();
        }
        ['name' => $name, 'amount' => $amount, 'errors' => $errors] = self::parseFee($raw_name, $raw_amount);
        $from = PluginPrintgestionPrinterrate::parseFrom($raw_from);
        if ($from === false) {
            $errors[] = __('À partir du : une date valide.', 'printgestion');
        } elseif ($fee['to'] !== null && $from > $fee['to']) {
            $errors[] = sprintf(__('Ce forfait s\'arrête le %s : changez d\'abord sa fin.', 'printgestion'), Html::convDate($fee['to']));
        }
        if ($errors !== []) {
            return $errors;
        }
        $today    = date('Y-m-d');
        $before   = self::clip($fee['versions'], $from, $from)[0] ?? null;
        $same     = $before !== null && $before['name'] === $name && abs($before['amount'] - $amount) < 0.005;
        $until    = self::replacedUntil($fee['versions'], $today);
        $day      = static fn(array $row): string => substr((string) $row['date_start'], 0, 10);
        $replaced = array_values(array_map(static fn(array $row): int => (int) $row['id'],
            array_filter($fee['rows'], static fn(array $row): bool => (int) $row['version_of'] === $root && $day($row) > $from && $day($row) <= $until)));
        // Le début du forfait bouge : plus tôt, ou plus tard quand il n'a pas commencé et que seule la date change.
        $moved = $from < $fee['from'] || ($same && $from > $fee['from'] && $fee['from'] > $today && $before['id'] === $root);
        if ($same && !$moved && $replaced === []) {
            $unchanged = true;
            return [];
        }
        if ($from < $fee['from']) {
            $refusal = self::printerRefusal($contract->fields, $from, date('Y-m-d', strtotime($fee['from'] . ' -1 day')));
            if ($refusal !== '') {
                return [$refusal];
            }
        }
        if (self::nameTaken(self::of([$id])[$id] ?? [], $name, $root, $from, $fee['to'])) {
            return [sprintf(__('Rien enregistré : ce contrat a déjà un autre forfait « %s ».', 'printgestion'), $name)];
        }
        $old    = $before['name'] ?? $fee['name'];
        $values = ['name' => $name, 'amount' => $amount, 'users_id' => (int) Session::getLoginUserID()];
        $row    = $moved ? $root : (int) (current(array_filter($fee['rows'], static fn(array $row): bool => $day($row) === $from))['id'] ?? 0);
        // Un seul bloc : jamais un changement retiré sans celui qui le remplace.
        $DB->beginTransaction();
        try {
            if ($row > 0) {
                $DB->update(self::TABLE, $values + ($moved ? ['date_start' => $from] : []), ['id' => $row]);
            } elseif (!$same) {
                $DB->insert(self::TABLE, PluginPrintgestionEntityscope::forContract($id) + $values + [
                    'contracts_id'  => $id,
                    'version_of'    => $root,
                    'date_start'    => $from,
                    'date_creation' => date('Y-m-d H:i:s'),
                ]);
            }
            if ($replaced !== []) {
                $DB->delete(self::TABLE, ['id' => $replaced]);
            }
            if ($old !== $name) {
                $DB->update(self::TABLE, ['name' => $name], ['version_of' => $root, 'name' => $old, 'date_start' => ['>', $from]]);
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            PluginPrintgestionLogger::error('facturation', sprintf('Contrat %1$d : forfait %2$d non modifié.', $id, $root), $e);
            return [__('Forfait non enregistré : rien n\'a changé (détail dans le journal printgestion).', 'printgestion')];
        }
        $note = $moved && $from > $fee['from'] ? self::stoppedNote($contract->fields, $fee['from'], date('Y-m-d', strtotime($from . ' -1 day'))) : '';
        self::done($id, sprintf(__('forfait « %1$s » modifié à partir du %2$s.', 'printgestion'), $old === $name ? $name : $old . ' » → « ' . $name, Html::convDate($from)),
            ($before === null ? '' : PluginPrintgestionBilling::formatMoney($before['amount']) . '/mois → ') . PluginPrintgestionBilling::formatMoney($amount) . '/mois');
        return [];
    }

    /** Dernier jour facturé d'un forfait ; vide : sans fin. $note : voir changeFee(). @return string[] erreurs */
    public static function endFee(Contract $contract, int $root, string $raw_to, ?string &$note = null): array {
        global $DB;

        $note = '';
        $id   = (int) $contract->getID();
        $fee  = self::find($id, $root);
        if ($fee === null) {
            return self::gone();
        }
        $to = self::parseDay($raw_to);
        if ($to === false) {
            return [__('Dernier jour facturé : une date valide, ou vide pour ne pas l\'arrêter.', 'printgestion')];
        }
        if ($to !== null && $to < $fee['from']) {
            return [sprintf(__('Ce forfait commence le %s : pour le retirer complètement, utilisez « Supprimer ».', 'printgestion'), Html::convDate($fee['from']))];
        }
        if ($fee['to'] !== null && ($to === null || $to > $fee['to'])) {
            // Repris plus longtemps : les jours ajoutés suivent les mêmes règles qu'un forfait nouveau.
            $since = date('Y-m-d', strtotime($fee['to'] . ' +1 day'));
            $name  = $fee['versions'] === [] ? $fee['name'] : $fee['versions'][count($fee['versions']) - 1]['name'];
            if (self::nameTaken(self::of([$id])[$id] ?? [], $name, $root, $since, $to)) {
                return [sprintf(__('Rien enregistré : ce contrat a déjà un autre forfait « %s » après cette date.', 'printgestion'), $name)];
            }
            $refusal = self::printerRefusal($contract->fields, $since, $to);
            if ($refusal !== '') {
                return [$refusal];
            }
        }
        $DB->update(self::TABLE, ['date_end' => $to], ['id' => $root]);
        $note = $to === null || ($fee['to'] !== null && $to >= $fee['to']) ? '' : self::stoppedNote($contract->fields, date('Y-m-d', strtotime($to . ' +1 day')), $fee['to']);
        self::done($id, $to === null
            ? sprintf(__('forfait « %s » sans date de fin.', 'printgestion'), $fee['name'])
            : sprintf(__('forfait « %1$s » arrêté, dernier jour facturé le %2$s.', 'printgestion'), $fee['name'], Html::convDate($to)));
        return [];
    }

    /** Retire un forfait et tous ses montants, comme s'il n'avait jamais été saisi. $note : voir changeFee(). @return string[] erreurs */
    public static function deleteFee(Contract $contract, int $root, ?string &$note = null): array {
        global $DB;

        $note = '';
        $id  = (int) $contract->getID();
        $fee = self::find($id, $root);
        if ($fee === null) {
            return self::gone();
        }
        $DB->delete(self::TABLE, ['contracts_id' => $id, 'OR' => ['id' => $root, 'version_of' => $root]]);
        $note = self::stoppedNote($contract->fields, $fee['from'], $fee['to']);
        self::done($id, sprintf(__('forfait « %s » supprimé.', 'printgestion'), $fee['name']), implode(' ; ', array_map(static fn(array $version): string =>
            PluginPrintgestionBilling::formatMoney($version['amount']) . '/mois ' . PluginPrintgestionContractrate::describeDates($version['from'], $version['to']), $fee['versions'])));
        return [];
    }

    /** Annule un changement de montant : celui d'avant reprend. La première version se retire avec le forfait. @return string[] erreurs */
    public static function deleteChange(Contract $contract, int $version_id): array {
        global $DB;

        $id  = (int) $contract->getID();
        $row = $version_id > 0 && self::ready()
            ? $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $version_id, 'contracts_id' => $id, 'version_of' => ['>', 0]]])->current()
            : null;
        if (!is_array($row)) {
            return self::gone();
        }
        $DB->delete(self::TABLE, ['id' => $version_id]);
        self::done($id, sprintf(__('forfait « %1$s », changement du %2$s annulé.', 'printgestion'), (string) $row['name'], Html::convDate(substr((string) $row['date_start'], 0, 10))),
            PluginPrintgestionBilling::formatMoney((float) $row['amount']) . '/mois');
        return [];
    }

    /** Contrat supprimé définitivement : ses forfaits partent avec lui (hook item_purge). */
    public static function forContract(CommonDBTM $contract): void {
        global $DB;

        $id = (int) $contract->getID();
        if ($id > 0 && self::ready()) {
            $DB->delete(self::TABLE, ['contracts_id' => $id]);
        }
    }

    // ── Écran : onglet « Coûts » du contrat ────────────────────────────────────

    private static function esc($value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /** Version montrée d'un forfait : celle du jour, sinon la prochaine, sinon la dernière. */
    private static function shownVersion(array $versions, string $today): ?array {
        foreach ($versions as $version) {
            if ($version['to'] === null || $version['to'] >= $today) {
                return $version;
            }
        }
        return $versions === [] ? null : $versions[count($versions) - 1];
    }

    private static function field(string $id, string $label, string $input, string $hint = ''): string {
        return "<div class='mb-3'><label class='form-label' for='{$id}'>" . self::esc($label) . PluginPrintgestionUi::hint($hint) . "</label>{$input}</div>";
    }

    /** Champs du nom et du montant. */
    private static function feeFields(string $id, string $name, ?float $amount): string {
        return self::field($id . '-name', __('Nom', 'printgestion'),
                "<input type='text' class='form-control' id='{$id}-name' name='name' maxlength='100' required value='" . self::esc($name) . "' placeholder='" . self::esc(__('Maintenance, Easy Print…', 'printgestion')) . "'>",
                __('Écrit sur la facturation et dans le fichier Excel.', 'printgestion'))
            . self::field($id . '-amount', __('Montant (€/mois)', 'printgestion'),
                "<input type='text' inputmode='decimal' class='form-control' id='{$id}-amount' name='amount' required value='" . self::esc($amount === null ? '' : number_format($amount, 2, ',', '')) . "'>");
    }

    private static function dateField(string $id, string $name, string $label, ?string $value, bool $required, string $hint): string {
        return self::field($id . '-' . $name, $label, "<input type='date' class='form-control' id='{$id}-{$name}' name='{$name}' value='" . self::esc((string) $value) . "'" . ($required ? ' required' : '') . '>', $hint);
    }

    /** Formulaire d'une action (front/contractfee.form.php) : ses champs, un seul bouton. */
    private static function form(int $contracts_id, int $fee, string $action, string $fields, string $button): string {
        return "<form method='post' action='" . self::esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/contractfee.form.php') . "'>" . $fields
            . Html::hidden('contracts_id', ['value' => $contracts_id]) . Html::hidden('fee', ['value' => $fee])
            . "<div class='text-end'><button type='submit' name='" . self::esc($action) . "' value='1' class='btn btn-primary'>" . self::esc($button) . '</button></div>'
            . Html::closeForm(false);
    }

    /** Suppression : un bouton, une confirmation. */
    private static function deleteButton(int $contracts_id, int $fee, string $action, string $label, string $confirm): string {
        return "<form method='post' class='d-inline' action='" . self::esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/contractfee.form.php') . "'>"
            . Html::hidden('contracts_id', ['value' => $contracts_id]) . Html::hidden('fee', ['value' => $fee])
            . "<button type='submit' name='" . self::esc($action) . "' value='1' class='btn btn-sm btn-outline-danger' onclick='return confirm(" . self::esc(json_encode($confirm, JSON_HEX_APOS | JSON_HEX_QUOT)) . ")'>"
            . self::esc($label) . '</button>' . Html::closeForm(false);
    }

    /** Modifier, Arrêter, Supprimer : un bouton par action, chacun sa fenêtre. */
    private static function actions(int $contracts_id, int $root, array $versions, array $shown, string $today): string {
        $first = $versions[0]['from'];
        $last  = $versions[count($versions) - 1];
        $ended = $last['to'] !== null && $last['to'] < $today;
        $id    = 'pg-fee-' . $root;
        $html  = '';
        if (!$ended) {
            $next  = current(array_filter($versions, static fn(array $v): bool => $v['from'] > self::replacedUntil($versions, $today)));
            $date  = max(date('Y-m-01', strtotime($today)), $shown['from']);
            $note  = $next === false ? '' : "<div class='alert alert-info py-2 mb-3'>" . self::esc(sprintf(__('Un changement est déjà prévu le %s : il reste prévu.', 'printgestion'), Html::convDate($next['from']))) . '</div>';
            $html .= PluginPrintgestionUi::modalButton(__('Modifier', 'printgestion'), PluginPrintgestionContractfee::label($shown['name']),
                self::form($contracts_id, $root, 'change_fee', $note . self::feeFields($id . '-change', $shown['name'], $shown['amount'])
                    . self::dateField($id . '-change', 'date_start', __('À partir du', 'printgestion'), $date, true,
                        __('Les jours d\'avant gardent leur montant. Une date passée recalcule les périodes depuis cette date, et remplace les changements faits depuis.', 'printgestion')), __('Enregistrer', 'printgestion')),
                ['icon' => 'ti ti-pencil', 'size' => 'modal-md']) . ' ';
        }
        $html .= PluginPrintgestionUi::modalButton($ended ? __('Changer la fin', 'printgestion') : __('Arrêter', 'printgestion'), PluginPrintgestionContractfee::label($shown['name']),
            self::form($contracts_id, $root, 'end_fee', self::dateField($id . '-end', 'date_end', __('Dernier jour facturé', 'printgestion'),
                $last['to'] ?? max(date('Y-m-t', strtotime($today)), $first), false, __('Compris. Vide : le forfait continue sans fin.', 'printgestion')), __('Enregistrer', 'printgestion')),
            ['icon' => 'ti ti-player-stop', 'size' => 'modal-md']) . ' ';
        return $html . self::deleteButton($contracts_id, $root, 'delete_fee', __('Supprimer', 'printgestion'),
            sprintf(__('Supprimer « %s » comme s\'il n\'avait jamais existé ? Les périodes déjà facturées seront recalculées sans lui. Pour qu\'il cesse à une date, utilisez « Arrêter ».', 'printgestion'), $shown['name']));
    }

    /** Tous les montants des forfaits qui en ont changé, repliés ; un changement s'y annule. */
    private static function history(int $contracts_id, array $fees, bool $canedit): string {
        $entries = [];
        foreach ($fees as $root => $versions) {
            foreach (count($versions) > 1 ? array_reverse($versions) : [] as $version) {
                $entries[] = [
                    'name'   => self::esc($version['name']),
                    'amount' => self::esc(PluginPrintgestionBilling::formatMoney($version['amount'])),
                    'dates'  => self::esc(PluginPrintgestionContractrate::describeDates($version['from'], $version['to'])),
                    'action' => !$canedit || $version['id'] === $root ? '' : self::deleteButton($contracts_id, $version['id'], 'delete_change', __('Annuler ce changement', 'printgestion'),
                        sprintf(__('Annuler le changement du %s ? Le montant d\'avant reprend.', 'printgestion'), Html::convDate($version['from']))),
                ];
            }
        }
        if ($entries === []) {
            return '';
        }
        return PluginPrintgestionUi::foldedNote(sprintf(__('Historique des montants (%d)', 'printgestion'), count($entries)), PluginPrintgestionUi::datatable(
            ['name' => __('Nom', 'printgestion'), 'amount' => __('Montant/mois', 'printgestion'), 'dates' => __('Période', 'printgestion')] + ($canedit ? ['action' => ''] : []),
            $entries,
            ['name' => 'raw_html', 'amount' => 'raw_html', 'dates' => 'raw_html', 'action' => 'raw_html']
        ));
    }

    /** Client qui reçoit les forfaits de ce contrat, pour le dire à l'écran ; vide si l'utilisateur ne voit pas ce client. */
    private static function clientName(Contract $contract): string {
        $client = self::clientsToday([$contract->fields])[(int) $contract->fields['id']];
        return Session::haveAccessToEntity($client) ? (string) Dropdown::getDropdownName('glpi_entities', $client) : '';
    }

    /** Carte « Forfaits mensuels » : un par ligne, leur total, à qui ils sont facturés. */
    public static function renderCard(Contract $contract, bool $canedit): string {
        if (!self::ready()) {
            return '';
        }
        $id    = (int) $contract->getID();
        $today = date('Y-m-d');
        $fees  = array_filter(self::of([$id])[$id] ?? []);
        $rank  = static function (array $versions) use ($today): int {
            $last = $versions[count($versions) - 1]['to'];
            return $last !== null && $last < $today ? 2 : ($versions[0]['from'] > $today ? 1 : 0);
        };
        uasort($fees, static fn(array $a, array $b): int => [$rank($a), $a[0]['from'], $a[0]['id']] <=> [$rank($b), $b[0]['from'], $b[0]['id']]);

        $total   = 0.0;
        $entries = [];
        foreach ($fees as $root => $versions) {
            $shown = self::shownVersion($versions, $today);
            $muted = $rank($versions) === 0 ? '' : 'text-muted';
            $total += $muted === '' ? $shown['amount'] : 0.0;
            $dates  = self::esc(PluginPrintgestionContractrate::describeDates($shown['from'], $shown['to']));
            foreach ($versions as $version) {
                if ($version['from'] > $shown['from'] && $version['from'] > $today) {
                    $dates .= "<div class='small'>" . self::esc(sprintf(__('puis %1$s/mois à partir du %2$s', 'printgestion'), PluginPrintgestionBilling::formatMoney($version['amount']), Html::convDate($version['from']))) . '</div>';
                }
            }
            $entries[] = [
                'name'   => "<span class='{$muted}'>" . self::esc($shown['name']) . '</span>',
                'amount' => "<span class='{$muted}'>" . self::esc(PluginPrintgestionBilling::formatMoney($shown['amount'])) . '</span>',
                'dates'  => "<span class='{$muted}'>{$dates}</span>",
                'action' => $canedit ? "<span class='text-nowrap'>" . self::actions($id, (int) $root, $versions, $shown, $today) . '</span>' : '',
            ];
        }

        // Une imprimante a encore son propre forfait le dernier jour du contrat : en ajouter un ici le compterait deux fois, le bouton n'est pas proposé.
        $span    = PluginPrintgestionContractrate::inForceSpan($contract->fields, $today, '9999-12-31');
        $blocked = $span === null ? [] : self::printersWithFee($contract->fields, $span[1]);
        $add     = !$canedit || $blocked !== [] ? '' : PluginPrintgestionUi::modalButton(__('Ajouter un forfait', 'printgestion'), __('Ajouter un forfait mensuel', 'printgestion'),
            self::form($id, 0, 'add_fee', self::feeFields('pg-fee-add', '', null)
                . self::dateField('pg-fee-add', 'date_start', __('À partir du', 'printgestion'), date('Y-m-01'), true, __('Une date passée recalcule les périodes depuis cette date.', 'printgestion'))
                . self::dateField('pg-fee-add', 'date_end', __('Jusqu\'au (facultatif)', 'printgestion'), null, false, __('Dernier jour facturé. Vide : sans fin.', 'printgestion')), __('Ajouter', 'printgestion')),
            ['icon' => 'ti ti-plus', 'size' => 'modal-md', 'class' => 'btn btn-sm btn-primary']);

        $html = "<div class='card h-100'><div class='card-header'><h3 class='card-title mb-0'>" . self::esc(__('Forfaits mensuels', 'printgestion'))
            . PluginPrintgestionUi::hint(__('Facturés en plus des pages, une seule fois pour tout le contrat, quel que soit le nombre d\'imprimantes. Plusieurs forfaits s\'additionnent. Mois entamé : au prorata des jours (réglage).', 'printgestion'))
            . "</h3><div class='ms-auto d-flex align-items-center gap-2'>"
            . ($total > 0 ? "<strong>" . self::esc(sprintf(__('Total : %s/mois', 'printgestion'), PluginPrintgestionBilling::formatMoney($total))) . '</strong>' : '')
            . $add . "</div></div><div class='card-body'>";
        if ($blocked !== []) {
            $link  = PluginPrintgestionConfig::isFeatureEnabled('cout') && Session::haveRight('plugin_printgestion_billing', READ) && Printer::canView()
                ? array_key_first(array_filter($blocked, static fn(array $printer): bool => $printer['name'] !== '')) : null;
            $html .= PluginPrintgestionUi::statusRow('warning', sprintf(__('Un forfait est déjà saisi sur %s : à retirer avant d\'en mettre un ici.', 'printgestion'), self::describePrinters($blocked)),
                $link === null ? '' : "<a class='btn btn-sm btn-outline-secondary' href='" . self::esc(Printer::getFormURLWithID($link) . '&forcetab=' . urlencode('PluginPrintgestionPrinterCostsTab$1')) . "'>"
                    . self::esc(__('Ouvrir l\'imprimante', 'printgestion')) . '</a>');
        }
        if ($entries === []) {
            return $html . "<div class='text-muted text-center'>" . self::esc(__('Aucun forfait', 'printgestion')) . '</div></div></div>';
        }
        $columns = ['name' => __('Nom', 'printgestion'), 'amount' => __('Montant/mois', 'printgestion'), 'dates' => __('Période', 'printgestion')] + ($canedit ? ['action' => __('Action', 'printgestion')] : []);
        $client  = self::clientName($contract);
        return $html . "<div data-pg-noclick='1'>" . PluginPrintgestionUi::datatable($columns, $entries, array_fill_keys(array_keys($columns), 'raw_html')) . '</div>'
            . ($client === '' ? '' : "<div class='text-muted small mt-2'>" . self::esc(sprintf(__('Facturé à : %s', 'printgestion'), $client)) . '</div>')
            . self::history($id, $fees, $canedit) . '</div></div>';
    }

    /**
     * Forfaits des contrats d'une imprimante, pour son onglet « Coût à la page » : contracts_id => ['name', 'amount' (par mois,
     * aujourd'hui, sinon au premier jour à venir ; null : contrat que l'utilisateur ne voit pas), 'from' (null : dès aujourd'hui), 'to'
     * (dernier jour où il en a un, null : sans fin)].
     */
    public static function summaryFor(int $printers_id, int $entities_id): array {
        $today     = date('Y-m-d');
        $contracts = PluginPrintgestionContractrate::visibleContracts($printers_id, $entities_id);
        $fees      = $contracts === [] ? [] : self::of(array_column($contracts, 'id'));
        $out       = [];
        foreach ($fees === [] ? [] : $contracts as $contract) {
            $span = self::feeSpans($contract, $fees, $today)[0] ?? null;
            if ($span === null) {
                continue;
            }
            $day    = $span['from'];
            $amount = 0.0;
            foreach ($fees[(int) $contract['id']] as $versions) {
                $amount += self::clip($versions, $day, $day)[0]['amount'] ?? 0.0;
            }
            $out[(int) $contract['id']] = ['name' => PluginPrintgestionContractrate::linkedNames($printers_id, $entities_id)[(int) $contract['id']] ?? '',
                'amount' => Session::haveAccessToEntity((int) $contract['entities_id'], !empty($contract['is_recursive'])) ? $amount : null, 'from' => $day > $today ? $day : null, 'to' => $span['to']];
        }
        return $out;
    }
}
