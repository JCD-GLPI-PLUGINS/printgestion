<?php
/**
 * PluginPrintgestionProbekey — la sonde parle à GLPI (1.0.3).
 *
 * Jusqu'à la 1.0.2, rien ne remontait d'un PC sonde après son installation : la tâche de mise à jour posée ce
 * jour-là portait la version visée écrite en dur (une sonde posée en 1.20 restait en 1.20 pour toujours), passait par
 * winget (absent de Windows Server) ou GitHub, une fois par mois, sans rattrapage, et GLPI n'en savait jamais rien.
 *
 * Désormais un script de sonde (resources/sonde/printgestion-sonde.pl, lancé avec le perl de GLPI Agent) appelle
 * front/probe.php toutes les trente minutes et au démarrage du PC. GLPI lui répond :
 *  - la nuit (3 h sur le PC, ou au premier passage après une nuit manquée) : faut-il mettre l'agent à jour, vers
 *    quelle version — celle que ce serveur distribue, vérifiée, téléchargée depuis lui (ni winget ni GitHub) ;
 *  - au rythme des relevés de l'entité (bloc 4) : les imprimantes dont il faut lire l'état
 *    (PluginPrintgestionPrinterstatus).
 * Le PC rend compte de ce qu'il a fait : mise à jour réussie, déjà à jour, reportée (agent occupé) ou en échec, avec
 * la cause. C'est ce que montrent la liste des sondes et la fiche de chaque sonde.
 *
 * La clé : propre à chaque sonde, tirée ici au hasard (32 octets) le jour de l'enregistrement, rendue une seule fois au
 * PC qui la range dans un fichier lisible par le seul compte système. La base n'en garde que l'empreinte SHA-256,
 * comme un mot de passe. Elle n'ouvre que ce dont la sonde a besoin : sa consigne, l'installeur officiel de son
 * système, son script, et l'écriture de ses comptes rendus et de ses relevés.
 *
 * L'enregistrement échange la clé temporaire du fichier d'installation, ou de la consigne d'une sonde déjà posée
 * (PluginPrintgestionAgenttoken::USAGE_ENROLL) : sept jours, un seul PC, un seul enregistrement réussi.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionProbekey extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_deploiement';

    /** Script de sonde livré avec le plugin, mot pour mot celui que reçoivent les PC. */
    const SCRIPT = 'resources/sonde/printgestion-sonde.pl';

    /** Sans nouvelles de la sonde depuis ce délai : signalé (liste des sondes, carte Santé, onglet Alertes). */
    const STALE_DAYS = 3;

    /** Marge sur le rythme des relevés : le script passe toutes les 30 minutes, à quelques minutes près. */
    const STATUS_MARGIN = 900;

    /**
     * Imprimantes confiées à un passage, au plus : le script lit chacune en une à trois secondes et s'arrête à vingt
     * minutes ; les autres attendent le passage suivant (roulement, les moins récemment lues d'abord).
     */
    const STATUS_MAX_PRINTERS = 300;

    /** Le relevé part en morceaux de cette taille : un envoi reste petit, même pour une sonde qui suit tout un site. */
    const STATUS_CHUNK = 100;

    const STATE_UPTODATE    = 'uptodate';
    const STATE_SENT        = 'sent';
    const STATE_DONE        = 'done';
    const STATE_FAILED      = 'failed';
    const STATE_BUSY        = 'busy';
    const STATE_MANUAL      = 'manual';
    const STATE_NOINSTALLER = 'noinstaller';

    /** Script du PC comparé à celui du serveur (scriptState()). */
    const SCRIPT_NONE    = 'none';
    const SCRIPT_OK      = 'ok';
    const SCRIPT_PENDING = 'pending';
    const SCRIPT_LATE    = 'late';

    /**
     * Temps laissé au PC pour changer de script, depuis le premier passage où le nouveau lui a été proposé (secondes) :
     * il le télécharge à ce passage, le met en place au suivant, trente minutes plus tard ; un passage manqué est toléré.
     */
    const SCRIPT_GRACE = 4500;

    static function getTypeName($nb = 0) {
        return _n('Clé de sonde', 'Clés de sondes', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_probekeys';
        }
        return parent::getTable($classname);
    }

    private static function now(): string {
        return date('Y-m-d H:i:s');
    }

    // ── Script de sonde ────────────────────────────────────────────────────────

    /** Contenu du script de sonde, tel qu'il part sur les PC (LF). */
    public static function getScript(): string {
        $path = PLUGIN_PRINTGESTION_DIR . '/' . self::SCRIPT;
        $text = is_file($path) ? (string) file_get_contents($path) : '';
        return str_replace("\r\n", "\n", $text);
    }

    /** Empreinte SHA-256 du script tel qu'il part sur les PC : un PC dont le script diffère reçoit celui-ci. */
    public static function getScriptSha(): string {
        return hash('sha256', self::getScript());
    }

    /** Révision du script (constante SONDE_VERSION) : un PC qui en porte une plus ancienne reçoit la nouvelle. */
    public static function getScriptVersion(): int {
        return preg_match('/use constant SONDE_VERSION => (\d+);/', self::getScript(), $m) ? (int) $m[1] : 0;
    }

    /**
     * Ce que la clé retient du script annoncé par le PC, à son enregistrement et à chaque passage, sans base : son
     * empreinte, et, s'il diffère de celui du serveur (plus ancien, ou retouché sous le même numéro), l'empreinte
     * proposée (sonde_due_sha) et la date du premier passage où elle l'a été. Un script d'avant la révision 3 ne donne
     * que son numéro.
     *
     * @param array $row ligne de la clé avant ce passage ([] : enregistrement)
     */
    public static function scriptFields(array $row, array $payload, int $server_version, string $server_sha, string $now): array {
        $pc_sha = strtolower((string) ($payload['sonde_sha'] ?? ''));
        $pc_sha = preg_match('/^[0-9a-f]{64}$/', $pc_sha) === 1 ? $pc_sha : null;
        if ($server_version <= (int) ($payload['sonde'] ?? 0) && ($pc_sha === null || $pc_sha === $server_sha)) {
            return ['sonde_sha' => $pc_sha, 'sonde_due_sha' => null, 'sonde_old_since' => null];
        }
        // Le délai court depuis la première proposition de CE script : le serveur en change, il repart de zéro.
        $since = (string) ($row['sonde_due_sha'] ?? '') === $server_sha ? (string) ($row['sonde_old_since'] ?? '') : '';
        return ['sonde_sha' => $pc_sha, 'sonde_due_sha' => $server_sha, 'sonde_old_since' => $since !== '' ? $since : $now];
    }

    /**
     * Le script du PC est-il celui du serveur ? Calculé à la lecture, jamais rangé : dès que le script du serveur
     * change, toutes les sondes passent « en attente », sans rien écrire ni attendre leur passage. « En retard » :
     * ce même script a été proposé, et le PC est repassé plus de SCRIPT_GRACE secondes après avec un autre. Une sonde
     * muette garde donc son état.
     *
     * Même règle en SQL pour les listes : scriptStateSql(). Une modification ici se fait aussi là-bas.
     */
    public static function scriptState(?array $row, string $server_sha): string {
        if ($row === null) {
            return self::SCRIPT_NONE;
        }
        if ((string) ($row['sonde_sha'] ?? '') === $server_sha) {
            return self::SCRIPT_OK;
        }
        $since = (int) strtotime((string) ($row['sonde_old_since'] ?? ''));
        $last  = (int) strtotime((string) ($row['last_contact'] ?? ''));
        return (string) ($row['sonde_due_sha'] ?? '') === $server_sha && $since > 0 && $last > $since + self::SCRIPT_GRACE
            ? self::SCRIPT_LATE
            : self::SCRIPT_PENDING;
    }

    /**
     * scriptState() pour le moteur de recherche. $table : nom protégé de la table jointe (« TABLE » est remplacé par
     * GLPI dans un calcul). UNIX_TIMESTAMP() des deux dates, écrites par PHP : le fuseau de la base n'y change rien.
     *
     * Colonnes de la 1.0.5 pas encore posées (mise à jour en cours, base occupée) : rien n'est encore su des scripts,
     * comme pour une clé jamais repassée. La liste des sondes et celle des agents s'affichent quand même.
     */
    public static function scriptStateSql(string $server_sha, string $table = 'TABLE'): string {
        if (!self::hasScriptColumns()) {
            return sprintf("CASE WHEN %s.`id` IS NULL THEN '%s' ELSE '%s' END", $table, self::SCRIPT_NONE, self::SCRIPT_PENDING);
        }
        return sprintf(
            "CASE WHEN %1\$s.`id` IS NULL THEN '%3\$s' WHEN %1\$s.`sonde_sha` = '%2\$s' THEN '%4\$s'"
                . " WHEN %1\$s.`sonde_due_sha` = '%2\$s' AND UNIX_TIMESTAMP(%1\$s.`last_contact`) > UNIX_TIMESTAMP(%1\$s.`sonde_old_since`) + %7\$d THEN '%6\$s'"
                . " ELSE '%5\$s' END",
            $table,
            $server_sha,
            self::SCRIPT_NONE,
            self::SCRIPT_OK,
            self::SCRIPT_PENDING,
            self::SCRIPT_LATE,
            self::SCRIPT_GRACE
        );
    }

    /** Colonnes sonde_* de la table des clés en place (la dernière posée fait foi). */
    private static function hasScriptColumns(): bool {
        global $DB;

        return PluginPrintgestionProbeevent::ensureSchema()
            || ($DB->tableExists(self::getTable()) && $DB->fieldExists(self::getTable(), 'sonde_old_since', false));
    }

    /**
     * Filtre « Script de sonde est / n'est pas » (hook addWhere) : GLPI compare ces deux recherches à la colonne, jamais
     * au calcul de l'option. Chaîne vide pour toute autre recherche ou valeur : le moteur natif continue.
     *
     * Recherche de texte (« Éléments visualisés contient … ») : la colonne n'y compte pas. Le moteur y comparerait le code
     * interne de l'état (« none », « late »), que personne ne voit : chercher « one » sortait toutes les sondes sans
     * script. $not dit alors déjà le sens de la recherche : GLPI l'inverse pour « ne contient pas » avant d'appeler le hook.
     */
    public static function scriptWhereSql(string $state, string $searchtype, bool $not): string {
        if (in_array($searchtype, ['contains', 'notcontains'], true)) {
            return $not ? '1 = 1' : '1 = 0';
        }
        if (!isset(self::getScriptLabels()[$state]) || !in_array($searchtype, ['equals', 'notequals'], true)) {
            return '';
        }
        return '(' . self::scriptStateSql(self::getScriptSha(), '`' . self::getTable() . '`') . ') '
            . (($searchtype === 'equals') !== $not ? '=' : '<>') . " '" . $state . "'";
    }

    /** État du script : libellé et classe de pastille. */
    public static function getScriptLabels(): array {
        return [
            self::SCRIPT_OK      => [__('À jour', 'printgestion'), 'bg-green text-green-fg'],
            self::SCRIPT_PENDING => [__('En attente du prochain passage', 'printgestion'), 'bg-blue text-blue-fg'],
            self::SCRIPT_LATE    => [__('En retard', 'printgestion'), 'bg-orange text-orange-fg'],
            self::SCRIPT_NONE    => [__('Pas de script', 'printgestion'), 'bg-secondary text-secondary-fg'],
        ];
    }

    /**
     * Pastille « Script de sonde », la même dans les listes, l'onglet de l'entité et la fiche. En bulle : le dernier
     * passage et, pour un script en retard, pourquoi.
     *
     * @param ?array $row last_contact et last_ip de la clé
     */
    public static function scriptBadge(string $state, int $agents_id, ?array $row): string {
        if ($state === self::SCRIPT_NONE && ($pending = self::findPending($agents_id)) !== null) {
            // Script enregistré par le PC, clé pas encore reliée à cet agent : elle l'est au prochain passage.
            [$state, $row] = [self::SCRIPT_PENDING, $pending];
        }
        [$label, $class] = self::getScriptLabels()[$state] ?? [$state, 'bg-secondary text-secondary-fg'];
        $detail = $state === self::SCRIPT_NONE ? '' : self::lastPassText((array) $row);
        if ($state === self::SCRIPT_LATE) {
            $detail = (self::getScriptReasons()[$agents_id]
                ?? __('Le PC repasse avec son ancien script, sans dire pourquoi : « Reposer le script de sonde » sur la fiche de la sonde.', 'printgestion')) . ' ' . $detail;
        }
        $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        return "<span class='badge {$class}'" . ($detail !== '' ? " title='" . $esc($detail) . "'" : '') . '>' . $esc($label) . '</span>'
            . ($state === self::SCRIPT_LATE ? PluginPrintgestionUi::hint($detail) : '');
    }

    /** Raisons d'un script qui ne se remplace pas, par agent (lues une fois par requête). */
    private static ?array $script_reasons = null;

    /**
     * Erreur ouverte du script, ou nouvelle version remise en arrière par le lanceur : agents_id => message, la plus
     * récente. Une seule lecture pour toute la page, jamais une par ligne.
     */
    private static function getScriptReasons(): array {
        global $DB;

        if (self::$script_reasons === null) {
            self::$script_reasons = [];
            if (PluginPrintgestionProbeevent::ensureSchema()) {
                foreach ($DB->request([
                    'SELECT' => ['agents_id', 'message'],
                    'FROM'   => PluginPrintgestionProbeevent::TABLE,
                    'WHERE'  => ['agents_id' => ['>', 0], 'date_end' => null, 'OR' => [['source' => 'script'], ['source' => 'lanceur', 'code' => 'retour_arriere']]],
                    'ORDER'  => ['date_last'],
                ]) as $event) {
                    self::$script_reasons[(int) $event['agents_id']] = (string) $event['message'];
                }
            }
        }
        return self::$script_reasons;
    }

    /** Adresse que le script appelle : la page sans session du plugin, sur l'URL de l'application GLPI. */
    public static function getEndpointUrl(): string {
        return rtrim(PluginPrintgestionAgentdeploy::getServerUrl()['url'], '/') . '/plugins/printgestion/front/probe.php';
    }

    /** Contenu de sonde.cfg, écrit par le fichier d'installation à côté du script. */
    public static function buildConfig(string $computer_expr = ''): string {
        return (string) json_encode([
            'endpoint' => self::getEndpointUrl(),
            'computer' => $computer_expr,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // ── Clés ───────────────────────────────────────────────────────────────────

    /**
     * Nom de PC tel qu'il est enregistré, d'où qu'il vienne (récupération, enregistrement, compte rendu) : lisible par la
     * base même si ses octets sont mal formés, borné, et sans les caractères que l'installation retire de sonde.cfg
     * (guillemets, barres inverses, retours à la ligne). Le script de sonde d'un Mac encode ses accents deux fois
     * (« ZoÃ© » pour « Zoé ») : remis à l'endroit, sinon ce serait un autre PC que celui du fichier d'installation.
     */
    public static function normalizeComputer(string $computer): string {
        $name = mb_scrub($computer, 'UTF-8');
        if (preg_match('/^[\x{00}-\x{FF}]+$/Du', $name) === 1) {
            $bytes = (string) mb_convert_encoding($name, 'ISO-8859-1', 'UTF-8');
            // Un nom écrit une seule fois en UTF-8 ne donne pas ici de l'UTF-8 lisible ; sans accent, rien ne change.
            $name  = mb_check_encoding($bytes, 'UTF-8') ? $bytes : $name;
        }
        return mb_substr(trim((string) preg_replace('/[\r\n"\\\\]+/', '', $name)), 0, 255);
    }

    /**
     * Est-ce le même PC ? Deux noms égaux sous cette forme : sans casse ni domaine. Un nom avec des espaces est celui d'un Mac
     * (« MacBook Pro 14.5 de X ») : son point n'annonce pas un domaine. Jamais raccourci, à la différence de
     * shortName() : deux Mac ne diffèrent souvent que par la fin.
     */
    public static function pcKey(string $computer): string {
        $name = mb_strtolower(self::normalizeComputer($computer));
        return str_contains($name, ' ') ? $name : explode('.', $name)[0];
    }

    /**
     * Nom court d'un PC, pour comparer le nom envoyé par le script à ceux que GLPI connaît de l'agent : sans la date
     * que GLPI Agent ajoute à son deviceid (-2026-12-21-12-45-32), sans le domaine, en minuscules, 15 caractères
     * (COMPUTERNAME de Windows est tronqué à 15 quand le nom complet est plus long).
     */
    public static function shortName(string $name): string {
        $name = (string) preg_replace('/-\d{4}(-\d{2}){5}$/', '', self::normalizeComputer($name));
        return mb_substr(mb_strtolower(explode('.', $name)[0]), 0, 15);
    }

    /** Noms courts d'un agent : son nom, son deviceid et le nom de son ordinateur (vides retirés, sans doublon). */
    public static function agentShortNames(array $agent_fields, string $computer_name = ''): array {
        if ($computer_name === '') {
            $computer_name = PluginPrintgestionAgentsetting::getHostName($agent_fields);
        }
        $names = array_map([self::class, 'shortName'], [(string) ($agent_fields['name'] ?? ''), (string) ($agent_fields['deviceid'] ?? ''), $computer_name]);
        return array_values(array_unique(array_filter($names, static fn(string $n): bool => $n !== '')));
    }

    /** La sonde d'une clé, ou null. La clé arrive en clair dans l'en-tête, seule son empreinte est cherchée. */
    public static function authenticate(string $key): ?array {
        global $DB;

        if (preg_match('/^[0-9a-f]{64}$/', $key) !== 1) {
            return null;
        }
        $row = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['key_hash' => hash('sha256', $key)],
            'LIMIT' => 1,
        ])->current();
        return is_array($row) ? $row : null;
    }

    /**
     * Le PC qui s'enregistre est-il celui de la sonde pour laquelle le fichier a été fait ? Vrai pour un fichier
     * d'installation (aucune sonde désignée) ou une sonde supprimée depuis. Reconnu par son deviceid, sinon par son nom
     * (celui de l'agent, de son deviceid ou de son ordinateur ; nom court, 15 caractères : COMPUTERNAME est tronqué).
     */
    public static function isExpectedPc(array $token, array $payload): bool {
        $agents_id = (int) ($token['agents_id'] ?? 0);
        $agent     = new Agent();
        if ($agents_id <= 0 || !$agent->getFromDB($agents_id)) {
            return true;
        }
        $deviceid = trim((string) ($payload['deviceid'] ?? ''));
        $computer = self::normalizeComputer((string) ($payload['computer'] ?? ''));
        if ($deviceid !== '' && strcasecmp($deviceid, (string) $agent->fields['deviceid']) === 0) {
            return true;
        }
        if ($computer === '') {
            return true; // l'enregistrement le refusera lui-même (nom du PC absent)
        }
        return in_array(self::shortName($computer), self::agentShortNames($agent->fields), true);
    }

    /**
     * Enregistre une sonde contre une clé temporaire déjà vérifiée : la clé de la sonde est tirée ici et rendue une
     * fois. Une sonde déjà enregistrée pour ce PC dans cette entité est remplacée : une réinstallation n'en laisse pas
     * deux.
     *
     * @param ?array $info en sortie : ['entities_id', 'agents_id' (0 : agent pas encore connu)], pour la réponse au PC
     * @return ?string la clé en clair, ou null si rien n'a pu être écrit
     */
    public static function enroll(array $token, array $payload, string $ip, ?array &$info = null): ?string {
        global $DB;

        $info        = null;
        $entities_id = (int) ($token['entities_id'] ?? 0);
        $computer    = self::normalizeComputer((string) ($payload['computer'] ?? ''));
        if ($computer === '') {
            return null;
        }
        $platform = self::cleanPlatform((string) ($payload['platform'] ?? ''));
        $asset    = self::cleanAsset((string) ($payload['asset'] ?? ''), $platform);
        $key      = bin2hex(random_bytes(32));
        $agents_id = (int) ($token['agents_id'] ?? 0);
        if ($agents_id <= 0) {
            $agents_id = self::findAgent($entities_id, $computer, (string) ($payload['deviceid'] ?? ''));
        }

        // Une réinstallation sur ce PC remplace sa clé : même agent, ou même nom dans l'entité quand l'ancienne clé n'a
        // pas d'agent ou ne donne plus de nouvelles. Un autre PC vivant qui porte le même nom (deux sites d'un même
        // client) garde la sienne ; si c'était bien ce PC, sa clé fantôme tombe dès que la nouvelle retrouve l'agent.
        $old_ids = [];
        $stale   = time() - self::STALE_DAYS * DAY_TIMESTAMP;
        foreach ($DB->request(['SELECT' => ['id', 'agents_id', 'last_contact'], 'FROM' => self::getTable(), 'WHERE' => ['entities_id' => $entities_id, 'computer' => $computer]]) as $old) {
            $silent = empty($old['last_contact']) || (int) strtotime((string) $old['last_contact']) < $stale;
            if ((int) $old['agents_id'] === 0 || (int) $old['agents_id'] === $agents_id || $silent) {
                $old_ids[] = (int) $old['id'];
            }
        }
        if ($agents_id > 0) {
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => self::getTable(), 'WHERE' => ['agents_id' => $agents_id]]) as $old) {
                $old_ids[] = (int) $old['id'];
            }
        }
        $old_ids = array_values(array_unique($old_ids));
        if ($old_ids !== []) {
            $DB->delete(self::getTable(), ['id' => $old_ids]);
        }
        $now    = self::now();
        $script = PluginPrintgestionProbeevent::ensureSchema()
            ? self::scriptFields([], $payload, self::getScriptVersion(), self::getScriptSha(), $now)
            : [];
        $ok     = $DB->insert(self::getTable(), $script + [
            'entities_id'   => $entities_id,
            'agents_id'     => $agents_id,
            'computer'      => $computer,
            'platform'      => $platform,
            'asset'         => $asset,
            'key_hash'      => hash('sha256', $key),
            'auto_update'   => !empty($payload['auto']) ? 1 : 0,
            'update_now'    => !empty($token['now']) ? 1 : 0,
            'sonde_version' => max(0, (int) ($payload['sonde'] ?? 0)),
            'agent_version' => self::cleanVersion((string) ($payload['agent'] ?? '')),
            'last_contact'  => $now,
            'last_ip'       => mb_substr($ip, 0, 45),
            'users_id'      => (int) ($token['users_id'] ?? 0),
            'date_creation' => $now,
            'date_mod'      => $now,
        ]);
        if ($ok) {
            // L'installation a abouti : ses erreurs se referment, celles des clés remplacées passent à la nouvelle.
            $new_id = (int) $DB->insertId();
            PluginPrintgestionProbeevent::moveToKey($old_ids, $new_id);
            PluginPrintgestionProbecommand::moveToKey($old_ids, $new_id, $agents_id);
            PluginPrintgestionProbeevent::onEnroll(['id' => $new_id, 'agents_id' => $agents_id, 'entities_id' => $entities_id, 'computer' => $computer]);
            $info = ['entities_id' => $entities_id, 'agents_id' => $agents_id];
            if ($agents_id > 0) {
                self::agentHistory($agents_id, sprintf(__('Script de sonde enregistré par le PC « %s ».', 'printgestion'), $computer));
            }
        }
        return $ok ? $key : null;
    }

    private static function cleanPlatform(string $platform): string {
        return in_array($platform, ['windows', 'linux', 'macos'], true) ? $platform : '';
    }

    private static function cleanAsset(string $asset, string $platform): string {
        $assets = array_keys(PluginPrintgestionAgentdeploy::getAssets());
        if (in_array($asset, $assets, true)) {
            return $asset;
        }
        return $platform === 'macos' ? 'macos-x86_64' : $platform;
    }

    private static function cleanVersion(string $version): ?string {
        $version = PluginPrintgestionAgentsetting::normalizeVersion($version);
        return PluginPrintgestionAgentsetting::isValidVersion($version) ? $version : null;
    }

    private static function store(int $id, array $fields): void {
        global $DB;

        $DB->update(self::getTable(), $fields + ['date_mod' => self::now()], ['id' => $id]);
    }

    // ── Ce que GLPI répond à la sonde ─────────────────────────────────────────

    /**
     * Réponse au passage d'une sonde : la mise à jour à faire (la nuit, ou tout de suite si demandée), les imprimantes
     * à relever, et le script plus récent s'il y en a un. Met à jour ce que GLPI sait du PC.
     */
    public static function hello(array $row, array $payload, string $ip): array {
        global $DB;

        // Le PC vérifie une nouvelle adresse de GLPI avant de l'écrire : rien d'autre ne se fait ici (aucune commande
        // remise, aucun relevé demandé, rien d'enregistré). Le passage, lui, a lieu par l'adresse en cours.
        if (!empty($payload['probe_only'])) {
            return ['ok' => true, 'endpoint' => self::getEndpointUrl()];
        }

        $id       = (int) $row['id'];
        $platform = self::cleanPlatform((string) ($payload['platform'] ?? '')) ?: (string) $row['platform'];
        $asset    = self::cleanAsset((string) ($payload['asset'] ?? ''), $platform);
        $agent    = self::cleanVersion((string) ($payload['agent'] ?? ''));
        $computer = self::normalizeComputer((string) ($payload['computer'] ?? '')) ?: (string) $row['computer'];
        $night    = !empty($payload['night']);
        $now      = self::now();

        $entities_id  = (int) $row['entities_id'];
        $agents_id    = (int) $row['agents_id'];
        $deviceid     = mb_substr(trim((string) ($payload['deviceid'] ?? '')), 0, 255);
        $agent_found  = false;
        $agent_row    = $agents_id > 0 ? self::getAgentRow($agents_id) : null;
        if ($agent_row !== null && $deviceid !== '' && (string) $agent_row['deviceid'] !== '' && !self::sameDevice((string) $agent_row['deviceid'], $deviceid)) {
            // Le PC dit un autre identifiant que l'agent rattaché : rattachement fait sur le nom (homonyme d'un autre
            // site) ou agent réinstallé. Son propre agent, s'il existe dans l'arbre de l'entité, prend la place ;
            // l'ancien garde ses clés.
            $own = self::findAgentByDeviceid($entities_id, $deviceid);
            if ($own > 0 && $own !== $agents_id) {
                PluginPrintgestionLogger::info('probe', sprintf('Sonde %1$s (entité %2$d) : rattachée à l\'agent %3$d, celui de son identifiant, au lieu de l\'agent %4$d.', $computer, $entities_id, $own, $agents_id));
                self::agentHistory($agents_id, sprintf(__('Script de sonde du PC « %1$s » détaché de cet agent : ce PC a son propre agent (n° %2$d).', 'printgestion'), $computer, $own));
                self::moveKeyEvents($id, $agents_id, $own);
                $agents_id   = $own;
                $agent_row   = self::getAgentRow($own);
                $agent_found = $agent_row !== null;
            }
        }
        if ($agent_row === null) {
            $agents_id = self::findAgent($entities_id, $computer, $deviceid);
            if ($agents_id <= 0) {
                // Ni deviceid ni nom exact dans l'entité : le seul agent de même nom court dans l'entité elle-même
                // (nom tronqué à 15 caractères, domaine), sans autre script vivant ni autre identifiant que celui du PC.
                $agents_id = self::findAgentByName($entities_id, $computer, $id, $deviceid);
            }
            $agent_row   = $agents_id > 0 ? self::getAgentRow($agents_id) : null;
            $agent_found = $agent_row !== null;
            $agents_id   = $agent_found ? $agents_id : 0;
        }
        $agent_entity = $agent_row !== null ? (int) $agent_row['entities_id'] : null;
        if ($agent_found) {
            // Une clé par agent : celle d'une pose précédente sur ce PC (nom changé entre deux fichiers d'installation)
            // ne donnera plus de nouvelles ; ses erreurs passent à celle-ci, et elle s'en va. Seulement quand le PC est
            // reconnu par son identifiant : un rattachement sur le nom seul ne supprime jamais la clé d'un homonyme
            // (PC éteint depuis trois jours sur un autre site).
            if (self::sameDevice((string) $agent_row['deviceid'], $deviceid)) {
                self::dropGhosts($agents_id, $id);
            }
            PluginPrintgestionLogger::info('probe', sprintf('Sonde %1$s (entité %2$d) rattachée à l\'agent %3$d au passage du script.', $computer, $entities_id, $agents_id));
            self::agentHistory($agents_id, sprintf(__('Script de sonde du PC « %s » rattaché à cet agent, au passage du script.', 'printgestion'), $computer));
        }
        $fields = [
            'agents_id'     => $agents_id,
            'computer'      => $computer,
            'platform'      => $platform,
            'asset'         => $asset,
            'agent_version' => $agent,
            'sonde_version' => max(0, (int) ($payload['sonde'] ?? 0)),
            'last_contact'  => $now,
            'last_ip'       => mb_substr($ip, 0, 45),
        ];
        if ($agent_entity !== null && $agent_entity !== $entities_id) {
            // La clé suit l'entité de son agent (agent transféré, TAG déplacé, PC inventorié ailleurs que le fichier
            // d'installation) : rythme des relevés, erreurs de la sonde et commandes se rangent chez le bon client.
            $fields['entities_id'] = $agent_entity;
            PluginPrintgestionProbeevent::moveEntity($id, $agents_id, $agent_entity);
            PluginPrintgestionProbecommand::moveEntity($id, $agent_entity);
            PluginPrintgestionLogger::info('probe', sprintf('Sonde %1$s : clé passée de l\'entité %2$d à l\'entité %3$d, celle de son agent %4$d.', $computer, $entities_id, $agent_entity, $agents_id));
            $entities_id = $agent_entity;
        }

        // L'adresse de GLPI, à chaque passage : un serveur renommé ou déplacé se dit ici, et le PC la vérifie (un appel
        // réussi à la nouvelle adresse) avant de l'écrire dans sa configuration.
        $response = ['ok' => true, 'update' => null, 'status' => ['due' => false], 'target' => PluginPrintgestionAgentsetting::getTargetVersion(),
            'endpoint' => self::getEndpointUrl()];

        // Mise à jour : la version du parc, la nuit si l'automatique est posé, ou tout de suite sur demande. Un
        // installeur envoyé il y a moins de deux heures attend son compte rendu : jamais deux téléchargements de suite.
        $target    = PluginPrintgestionAgentsetting::getTargetVersion();
        $now_asked = (int) $row['update_now'] === 1;
        $pending   = (string) ($row['update_state'] ?? '') === self::STATE_SENT
            && !empty($row['update_date']) && (int) strtotime((string) $row['update_date']) > time() - 2 * HOUR_TIMESTAMP;
        $sent_to   = (string) ($row['update_to'] ?? '');
        if ((string) ($row['update_state'] ?? '') === self::STATE_SENT && $agent !== null && $sent_to !== '' && version_compare($agent, $sent_to, '==')) {
            // Le PC repasse et son agent est dans la version envoyée : la mise à jour a réussi, seul son compte rendu
            // s'est perdu en route (PC éteint, dossier effacé). Le dire maintenant, pas dans deux heures.
            $fields += ['update_state' => self::STATE_DONE, 'update_message' => null, 'update_date' => $now, 'update_now' => 0, 'check_date' => $now];
            $response['check'] = self::STATE_UPTODATE;
        } elseif (($night || $now_asked) && !$pending) {
            $fields['check_date'] = $now;
            if ($agent !== null && $target !== '' && version_compare($agent, $target, '==')) {
                $fields += ['update_state' => self::STATE_UPTODATE, 'update_message' => null, 'update_date' => $now, 'update_now' => 0];
                $response['check'] = self::STATE_UPTODATE;
            } elseif ((int) $row['auto_update'] !== 1 && !$now_asked) {
                $fields += ['update_state' => self::STATE_MANUAL, 'update_message' => null, 'update_date' => $now, 'update_to' => $target];
                $response['check'] = self::STATE_MANUAL;
            } else {
                $installer = $asset !== '' ? PluginPrintgestionAgentdeploy::getCachedInstaller(true, $asset) : null;
                if ($installer === null) {
                    $fields += ['update_state' => self::STATE_NOINSTALLER, 'update_date' => $now, 'update_to' => $target,
                        'update_message' => sprintf('installeur %s %s absent du serveur', $asset, $target)];
                    $response['check'] = self::STATE_NOINSTALLER;
                } elseif (!PluginPrintgestionAgentdeploy::takeInstallerSlot($now_asked, isset($payload['catchup']) ? !empty($payload['catchup']) : null,
                    PluginPrintgestionAgentdeploy::isCheckOverdue(isset($row['check_date']) ? (string) $row['check_date'] : null, time()))) {
                    // Gros parc (parcsrv) : rattrapage de journée ou quota de la tranche atteint. Rien n'est remis ni noté :
                    // la sonde redemande à un passage suivant de la nuit ; une sonde en retard de vérification (PC
                    // éteint toutes les nuits) n'est pas gardée pour la nuit, seulement retenue par le quota.
                    unset($fields['check_date']);
                } else {
                    $response['update'] = [
                        'version'  => (string) $installer['version'],
                        'sha256'   => strtolower((string) $installer['sha256']),
                        'size'     => (int) $installer['size'],
                        'file'     => basename((string) $installer['path']),
                        'addlocal' => PluginPrintgestionAgentdeploy::ADDLOCAL,
                    ];
                    // La demande « maintenant » reste posée jusqu'au compte rendu : un agent occupé la fait rejouer
                    // au passage suivant, une mise à jour de la nuit attend la nuit suivante.
                    $fields += ['update_state' => self::STATE_SENT, 'update_date' => $now, 'update_from' => $agent,
                        'update_to' => (string) $installer['version'], 'update_message' => null];
                }
            }
        } elseif (empty($row['check_date']) && !$pending && $agent !== null && $target !== '' && version_compare($agent, $target, '==')) {
            // Sonde jamais vérifiée dont l'agent est déjà dans la version du parc (posée de jour sur un PC qui gardait
            // l'état d'une pose précédente) : rien à faire, autant le dire tout de suite plutôt qu'à la nuit. Un agent
            // en retard, lui, attend la nuit : « Poser le script de sonde » ne lance pas de mise à jour en journée.
            $fields += ['check_date' => $now, 'update_state' => self::STATE_UPTODATE, 'update_message' => null, 'update_date' => $now];
            $response['check'] = self::STATE_UPTODATE;
        }

        // Relevé d'état (erreurs, alertes, écran, consommables) : au rythme des erreurs de l'entité (toutes les heures
        // par défaut, réglage à côté de la fréquence des relevés), seulement pour une sonde qui suit des imprimantes. Les
        // imprimantes dues, les moins récemment lues d'abord, et pas plus que ce qu'un passage peut lire : un gros parc
        // se lit par roulement, d'un passage à l'autre.
        $no_printer = false;
        if ($agents_id > 0) {
            $hours    = PluginPrintgestionCollectfrequency::getErrorHoursForEntity($entities_id);
            $printers = PluginPrintgestionPrinterstatus::getPrintersForProbe($agents_id, $hours * HOUR_TIMESTAMP - self::STATUS_MARGIN, self::STATUS_MAX_PRINTERS, $no_printer);
            if (!empty($printers)) {
                $response['status'] = ['due' => true, 'printers' => $printers, 'interval' => $hours * HOUR_TIMESTAMP, 'chunk' => self::STATUS_CHUNK];
                // Première demande depuis le dernier relevé reçu : le veilleur de GLPI saura qu'il est attendu.
                $asked = (string) ($row['status_asked'] ?? '');
                if (PluginPrintgestionProbeevent::ensureSchema() && ($asked === '' || $asked <= (string) ($row['status_date'] ?? ''))) {
                    $fields['status_asked'] = $now;
                }
            }
        } else {
            $no_printer = true;
        }
        if ($no_printer && PluginPrintgestionProbeevent::ensureSchema()) {
            // Plus aucune imprimante à relever (déplacées, exclues, sonde sans agent) : plus de relevé attendu.
            $fields['status_asked'] = null;
        }

        // Script différent de celui du serveur (plus récent, ou retouché sous le même numéro) : le PC le télécharge, le
        // contrôle et le met en place lui-même. Un ancien script ne donne que son numéro.
        $version = self::getScriptVersion();
        $sha     = self::getScriptSha();
        $script  = self::scriptFields($row, $payload, $version, $sha, $now);
        if ($script['sonde_due_sha'] !== null) {
            $response['sonde'] = ['version' => $version, 'sha256' => $sha, 'size' => strlen(self::getScript())];
        }
        if (PluginPrintgestionProbeevent::ensureSchema()) {
            $fields += $script;
        }

        // Ce que GLPI sait de la sonde, pour son journal (script 4) : il n'en écrit une ligne que quand cela change.
        // Numéros seulement, jamais de noms : le journal peut être lu sur le PC du client. Un ancien script l'ignore.
        // Couverture encore inconnue (calcul en cours, aucune copie) : rien à en dire à ce passage.
        if ($agents_id <= 0 || !PluginPrintgestionAgentalert::isCoverageUnknown()) {
            $response['etat'] = self::buildState($agents_id, $entities_id, $no_printer);
        }

        // Commandes demandées depuis GLPI (test d'une imprimante, capture, journal…) : remises à ce passage.
        $commands = PluginPrintgestionProbecommand::takePending(array_merge($row, ['agents_id' => $agents_id, 'entities_id' => $entities_id]));
        if ($commands !== []) {
            $response['commands'] = $commands;
        }

        // TAG de l'entité changé dans GLPI : le script le pose à la place de l'ancien (1.0.5). Un script plus ancien se
        // met d'abord à jour.
        $tag = $agent_row !== null && $fields['sonde_version'] >= PluginPrintgestionTagrename::SCRIPT_MIN
            ? PluginPrintgestionTagrename::getOrder($entities_id, $agent_row['tag'], $agents_id) : null;
        if ($tag !== null) {
            $response['tag'] = $tag;
        }

        self::store($id, $fields);

        // Erreurs de la sonde : ce qui est réglé se referme ; un installeur absent du serveur en est une.
        $probe = array_merge($row, $fields);
        PluginPrintgestionProbeevent::onHello($probe, $payload, $agent_found, $tag !== null);
        $owner = PluginPrintgestionProbeevent::fromProbekey($probe);
        if ($no_printer) {
            PluginPrintgestionProbeevent::resolve($owner, 'releve');
        }
        match ($response['check'] ?? ($response['update'] !== null ? self::STATE_SENT : '')) {
            self::STATE_UPTODATE    => PluginPrintgestionProbeevent::resolve($owner, 'maj'),
            self::STATE_SENT        => PluginPrintgestionProbeevent::resolve($owner, 'maj', ['installeur']),
            self::STATE_NOINSTALLER => PluginPrintgestionProbeevent::raise($owner, 'maj', 'installeur',
                sprintf(__('Installeur de GLPI Agent %1$s (%2$s) absent du serveur GLPI : la mise à jour ne peut pas se faire (page « Installeur GLPI Agent », récupérer la version).', 'printgestion'), $target, $asset)),
            default                 => null,
        };
        return $response;
    }

    /**
     * L'agent de la sonde : par son deviceid, exact (le script le lit dans le fichier d'état de l'agent), sinon par le
     * nom du PC dans l'entité — sous Windows le nom court (COMPUTERNAME) est tronqué à 15 caractères quand le nom
     * complet est plus long, et l'agent déclare le nom complet. Par le nom, jamais un agent qui porte un autre
     * deviceid que celui du PC.
     */
    public static function findAgent(int $entities_id, string $computer, string $deviceid): int {
        $deviceid = trim($deviceid);
        $agents_id = self::findAgentByDeviceid($entities_id, $deviceid);
        return $agents_id > 0 ? $agents_id : PluginPrintgestionRaccordement::findAgentByComputer($entities_id, $computer, $deviceid);
    }

    /**
     * L'agent de ce deviceid dans l'entité de la sonde et ses sous-entités seulement : la clé d'une sonde ouvre les
     * imprimantes de son agent (adresses, identifiants SNMP), jamais celles d'un agent d'un autre client, même avec son
     * deviceid. 0 si aucun.
     */
    private static function findAgentByDeviceid(int $entities_id, string $deviceid): int {
        global $DB;

        $deviceid = trim($deviceid);
        if ($deviceid === '' || mb_strlen($deviceid) > 255) {
            return 0;
        }
        $row = $DB->request(['SELECT' => ['id'], 'FROM' => Agent::getTable(), 'WHERE' => [
            'deviceid'    => $deviceid,
            'entities_id' => array_values(array_map('intval', getSonsOf(Entity::getTable(), $entities_id))),
        ], 'LIMIT' => 1])->current();
        return is_array($row) ? (int) $row['id'] : 0;
    }

    /** Entité, deviceid et TAG d'un agent, ou null s'il n'existe plus. */
    private static function getAgentRow(int $agents_id): ?array {
        global $DB;

        $row = $DB->request(['SELECT' => ['entities_id', 'deviceid', 'tag'], 'FROM' => Agent::getTable(), 'WHERE' => ['id' => $agents_id], 'LIMIT' => 1])->current();
        return is_array($row) ? ['entities_id' => (int) $row['entities_id'], 'deviceid' => (string) ($row['deviceid'] ?? ''), 'tag' => (string) ($row['tag'] ?? '')] : null;
    }

    /** Même PC d'après le deviceid : les deux connus et égaux (sans tenir compte de la casse, comme la base). */
    public static function sameDevice(string $agent_deviceid, string $pc_deviceid): bool {
        $agent_deviceid = trim($agent_deviceid);
        $pc_deviceid    = trim($pc_deviceid);
        return $agent_deviceid !== '' && $pc_deviceid !== '' && mb_strtolower($agent_deviceid) === mb_strtolower($pc_deviceid);
    }

    /**
     * Agent candidat pour le nom du PC, d'après son deviceid : retenu si l'un des deux est inconnu, écarté s'ils
     * diffèrent (un autre PC du même nom).
     */
    public static function deviceAllows(string $agent_deviceid, string $pc_deviceid): bool {
        return trim($agent_deviceid) === '' || trim($pc_deviceid) === '' || self::sameDevice($agent_deviceid, $pc_deviceid);
    }

    /** Agents de ces entités au nom court du PC : agents_id => deviceid ; null si trop nombreux pour conclure. */
    private static function nameCandidates(array $entities, string $computer, ?string $created_since = null): ?array {
        global $DB;

        $short = self::shortName($computer);
        // Préfixe pour le LIKE sans ses caractères spéciaux ; la comparaison exacte se fait ensuite en PHP.
        $prefix = (string) preg_split('/[%_\\\\]/', $short)[0];
        $entities = array_values(array_unique(array_map('intval', $entities)));
        if ($short === '' || $prefix === '' || $entities === []) {
            return [];
        }
        $like  = ['LIKE', $prefix . '%'];
        $where = [
            'a.entities_id' => $entities,
            'OR'            => ['a.name' => $like, 'a.deviceid' => $like, 'c.name' => $like],
        ];
        if ($created_since !== null) {
            // glpi_agents n'a pas de date de création : celle de la fiche de l'ordinateur, créée par le premier
            // inventaire du PC (heure du serveur).
            $where['a.itemtype']      = Computer::class;
            $where['c.date_creation'] = ['>=', $created_since];
        }
        $rows = iterator_to_array($DB->request([
            'SELECT'    => ['a.id', 'a.name', 'a.deviceid', 'a.itemtype', 'c.name AS computer_name'],
            'FROM'      => Agent::getTable() . ' AS a',
            'LEFT JOIN' => [Computer::getTable() . ' AS c' => ['ON' => ['a' => 'items_id', 'c' => 'id']]],
            'WHERE'     => $where,
            'LIMIT'     => self::NAME_CANDIDATES_MAX,
        ]), false);
        return self::matchNameRows($rows, $computer, self::NAME_CANDIDATES_MAX);
    }

    /** Agents lus au plus pour un nom : au-delà, trop d'homonymes pour conclure. */
    const NAME_CANDIDATES_MAX = 50;

    /**
     * Agents dont le nom court (nom, deviceid, nom de l'ordinateur pour un agent d'ordinateur) est celui du PC, sans
     * base : agents_id => deviceid ; null quand la lecture a atteint sa limite (homonymes trop nombreux, jamais un choix).
     *
     * @param array[] $rows lignes ['id', 'name', 'deviceid', 'itemtype', 'computer_name']
     */
    public static function matchNameRows(array $rows, string $computer, int $limit): ?array {
        if (count($rows) >= $limit) {
            return null;
        }
        $short = self::shortName($computer);
        $found = [];
        foreach ($rows as $row) {
            $computer_name = (string) ($row['itemtype'] ?? '') === Computer::class ? (string) ($row['computer_name'] ?? '') : '';
            $names = array_map([self::class, 'shortName'], [(string) ($row['name'] ?? ''), (string) ($row['deviceid'] ?? ''), $computer_name]);
            if ($short !== '' && in_array($short, $names, true)) {
                $found[(int) $row['id']] = (string) ($row['deviceid'] ?? '');
            }
        }
        return $found;
    }

    /** Le seul candidat, s'il n'a pas déjà un autre script de sonde vivant ; 0 sinon (jamais un choix entre deux). */
    private static function uniqueCandidate(?array $found, int $except_key): int {
        if ($found === null || count($found) !== 1) {
            return 0;
        }
        $agents_id = (int) array_key_first($found);
        // Un autre script vivant sur cet agent : c'est sans doute un autre PC du même nom (deux sites d'un client).
        $alive = countElementsInTable(self::getTable(), [
            'agents_id'    => $agents_id,
            'NOT'          => ['id' => $except_key],
            'last_contact' => ['>=', date('Y-m-d H:i:s', time() - self::STALE_DAYS * DAY_TIMESTAMP)],
        ]);
        return $alive > 0 ? 0 : $agents_id;
    }

    /**
     * Le seul agent de l'entité de la clé (elle seule, jamais ses sous-entités : deux sites d'un client, ou deux
     * clients sous un revendeur, ont souvent un « PC-ACCUEIL ») dont le nom court (nom, deviceid ou nom de
     * l'ordinateur) est celui du PC, qui ne porte pas un autre deviceid que celui du PC, et qui n'a pas déjà un script
     * de sonde vivant ; 0 si aucun ou plusieurs. Un PC rangé dans une sous-entité se retrouve par son deviceid
     * (findAgent()) ou, dès son inventaire, par onAgentChange().
     *
     * @param int    $except_key clé qui cherche son agent (sa propre ligne ne compte pas comme un autre script)
     * @param string $deviceid   deviceid envoyé par le PC ('' : inconnu)
     */
    public static function findAgentByName(int $entities_id, string $computer, int $except_key = 0, string $deviceid = ''): int {
        $found = self::nameCandidates([$entities_id], $computer);
        if ($found !== null) {
            $found = array_filter($found, static fn(string $agent_deviceid): bool => self::deviceAllows($agent_deviceid, $deviceid));
        }
        return self::uniqueCandidate($found, $except_key);
    }

    /**
     * L'agent auquel une clé encore sans agent peut être rattachée sans son deviceid (hook de l'inventaire, liste des
     * clés en attente) : le seul de son nom dans l'entité exacte de la clé ; sinon, dans ses sous-entités, le seul de
     * son nom dont l'ordinateur est apparu dans GLPI pour ce PC (fiche créée après la clé, à KEY_AGENT_MARGIN près :
     * premier inventaire d'un PC neuf) — jamais un ancien homonyme d'un autre site, jamais depuis la racine, qui
     * couvrirait tout GLPI. 0 si aucun ou plusieurs.
     */
    public static function agentForUnlinkedKey(array $key): int {
        $entities_id = (int) ($key['entities_id'] ?? 0);
        $computer    = (string) ($key['computer'] ?? '');
        $key_id      = (int) ($key['id'] ?? 0);
        $found       = self::nameCandidates([$entities_id], $computer);
        if ($found === []) {
            $since = self::subEntitySince($entities_id, isset($key['date_creation']) ? (string) $key['date_creation'] : null);
            if ($since === null) {
                return 0;
            }
            $sons  = array_values(array_diff(array_map('intval', getSonsOf(Entity::getTable(), $entities_id)), [$entities_id]));
            $found = self::nameCandidates($sons, $computer, $since);
        }
        return self::uniqueCandidate($found, $key_id);
    }

    /** Marge sur la date de la clé : la fiche d'un PC neuf peut être créée juste avant (inventaire lancé par la pose). */
    const KEY_AGENT_MARGIN = 3600;

    /**
     * Date de création de fiche ordinateur à partir de laquelle un agent d'une sous-entité peut être celui d'une clé
     * sans agent (format de la base), ou null quand la recherche ne doit pas descendre : clé de la racine (tout GLPI),
     * date de la clé inconnue.
     */
    public static function subEntitySince(int $key_entities_id, ?string $key_created): ?string {
        $created = $key_created === null || $key_created === '' ? false : strtotime($key_created);
        if ($key_entities_id <= 0 || $created === false || $created <= 0) {
            return null;
        }
        return date('Y-m-d H:i:s', $created - self::KEY_AGENT_MARGIN);
    }

    /** Erreurs ouvertes d'une clé rattachée au mauvais agent : elles suivent la clé vers l'agent de son PC. */
    private static function moveKeyEvents(int $key_id, int $from_agents_id, int $to_agents_id): void {
        global $DB;

        try {
            if (PluginPrintgestionProbeevent::ensureSchema()) {
                $DB->update(PluginPrintgestionProbeevent::TABLE, ['agents_id' => $to_agents_id, 'date_mod' => self::now()],
                    ['probekeys_id' => $key_id, 'agents_id' => $from_agents_id, 'date_end' => null]);
                PluginPrintgestionProbeevent::syncView($from_agents_id);
                PluginPrintgestionProbeevent::syncView($to_agents_id);
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probe', sprintf('Erreurs de la clé %1$d non passées de l\'agent %2$d à l\'agent %3$d.', $key_id, $from_agents_id, $to_agents_id), $e);
        }
    }

    /** Clés d'un agent autres que la sienne : une pose précédente sur ce PC. Supprimées, leurs erreurs reprises. */
    private static function dropGhosts(int $agents_id, int $id): void {
        global $DB;

        $ghosts = array_map(static fn(array $r): int => (int) $r['id'], iterator_to_array($DB->request([
            'SELECT' => ['id'], 'FROM' => self::getTable(), 'WHERE' => ['agents_id' => $agents_id, 'NOT' => ['id' => $id]],
        ]), false));
        if ($ghosts !== []) {
            $DB->delete(self::getTable(), ['id' => $ghosts]);
            PluginPrintgestionProbeevent::moveToKey($ghosts, $id);
            PluginPrintgestionProbecommand::moveToKey($ghosts, $id, $agents_id);
        }
    }

    /**
     * Clé enregistrée avant le premier inventaire du PC (agent encore inconnu) : rattachée dès que GLPI crée ou met à
     * jour l'agent (hook item_add / item_update de Agent, inventaire reçu), sans attendre le passage suivant du script.
     * Seulement une clé vivante, sans agent, de l'entité de l'agent ou d'une entité parente, au même nom court, et dans
     * les deux sens sans ambiguïté : l'agent est le seul de ce nom dans l'entité de la clé, ou, dans une sous-entité, le
     * seul de ce nom dont l'ordinateur vient d'apparaître dans GLPI (agentForUnlinkedKey()). La table des clés ne garde
     * pas de deviceid : un ancien homonyme d'un autre site n'est jamais pris, et aucune autre clé n'est supprimée ici ;
     * le passage suivant du script corrige par le deviceid. Jamais d'exception : un inventaire n'échoue pas à cause du
     * plugin.
     */
    public static function onAgentChange(CommonDBTM $item): void {
        global $DB;

        // Même événement : le TAG que l'agent envoie maintenant est peut-être celui que sa sonde devait prendre (1.0.5).
        PluginPrintgestionTagrename::onAgentChange($item);
        try {
            $agents_id = (int) $item->getID();
            if ($agents_id <= 0 || !PluginPrintgestionConfig::isFeatureEnabled('deploiement') || !$DB->tableExists(self::getTable())) {
                return;
            }
            $keys = self::getUnlinkedKeys();
            if ($keys === []) {
                return;
            }
            $entity = (int) ($item->fields['entities_id'] ?? 0);
            $tree   = array_merge([$entity], array_map('intval', array_values(getAncestorsOf(Entity::getTable(), $entity))));
            $names  = self::agentShortNames($item->fields);
            $match  = array_values(array_filter($keys, static fn(array $k): bool => in_array((int) $k['entities_id'], $tree, true)
                && in_array(self::shortName((string) $k['computer']), $names, true)));
            if (count($match) !== 1 || self::agentForUnlinkedKey($match[0]) !== $agents_id) {
                return;
            }
            $key = $match[0];
            self::store((int) $key['id'], ['agents_id' => $agents_id]);
            PluginPrintgestionProbeevent::attachToAgent((int) $key['id'], $agents_id);
            PluginPrintgestionLogger::info('probe', sprintf('Sonde %1$s (entité %2$d) rattachée à l\'agent %3$d dès son inventaire.', (string) $key['computer'], (int) $key['entities_id'], $agents_id));
            self::agentHistory($agents_id, sprintf(__('Script de sonde du PC « %s » rattaché à cet agent, dès son inventaire.', 'printgestion'), (string) $key['computer']));
            self::$pending = null;
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probe', 'Rattachement d\'une clé de sonde à son agent (inventaire) non fait : il se fera au passage du script.', $e);
        }
    }

    /** Clés sans agent qui donnent encore des nouvelles : en attente de leur agent. Peu nombreuses. */
    private static function getUnlinkedKeys(): array {
        global $DB;

        return iterator_to_array($DB->request([
            'SELECT' => ['id', 'entities_id', 'computer', 'date_creation', 'last_contact'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['agents_id' => 0, 'last_contact' => ['>=', date('Y-m-d H:i:s', time() - self::STALE_DAYS * DAY_TIMESTAMP)]],
            'ORDER'  => ['last_contact DESC'],
            'LIMIT'  => 200,
        ]), false);
    }

    /** Clés en attente de rattachement, par agent (calculé une fois par requête) : agents_id => ligne de la clé. */
    private static ?array $pending = null;

    private static function getPendingByAgent(): array {
        global $DB;

        if (self::$pending !== null) {
            return self::$pending;
        }
        self::$pending = [];
        if (!$DB->tableExists(self::getTable())) {
            return self::$pending;
        }
        foreach (self::getUnlinkedKeys() as $key) {
            $agents_id = self::agentForUnlinkedKey($key);
            // Clés triées de la plus récente à la plus ancienne : la plus récente l'emporte.
            if ($agents_id > 0 && !isset(self::$pending[$agents_id])) {
                self::$pending[$agents_id] = $key;
            }
        }
        return self::$pending;
    }

    /**
     * Clé déjà enregistrée par le PC de cet agent mais pas encore rattachée (premier inventaire en cours, PC rangé
     * dans une sous-entité) : le prochain passage du script la rattache. Null sinon.
     */
    public static function findPending(int $agents_id): ?array {
        return $agents_id > 0 ? (self::getPendingByAgent()[$agents_id] ?? null) : null;
    }

    /**
     * Bloc « etat » de la réponse au PC : agent, entité, imprimantes suivies et, s'il n'y en a aucune, la raison en
     * une ligne courte (numéros d'entités seulement), calculée au plus une fois par heure et par sonde.
     */
    private static function buildState(int $agents_id, int $entities_id, bool $no_printer): array {
        $state = ['agent' => $agents_id, 'entite' => $entities_id, 'suivies' => 0, 'raison' => '', 'texte' => ''];
        if ($agents_id <= 0) {
            return $state;
        }
        try {
            $state['suivies'] = count(PluginPrintgestionAgentalert::getScriptPrinters($agents_id));
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probe', sprintf('Imprimantes suivies par la sonde (agent %d) non comptées pour sa réponse.', $agents_id), $e);
        }
        if ($no_printer) {
            [$state['raison'], $state['texte']] = self::getZeroReason($agents_id);
        }
        return $state;
    }

    /** Raison du zéro imprimante pour le journal du PC : [code, texte court], en cache GLPI une heure par sonde. */
    private static function getZeroReason(int $agents_id): array {
        global $GLPI_CACHE;

        $cache_key = 'printgestion_probe_zero_' . $agents_id;
        try {
            $cached = $GLPI_CACHE->get($cache_key);
            if (is_array($cached) && isset($cached['code'], $cached['short'])) {
                return [(string) $cached['code'], (string) $cached['short']];
            }
            $reason = PluginPrintgestionEntityscope::zeroReason($agents_id);
            $code   = $reason === null ? '' : (string) preg_replace('/[^a-z_]/', '', (string) ($reason['code'] ?? ''));
            $short  = $reason === null ? '' : self::pcText((string) ($reason['short'] ?? ''), 200);
            $GLPI_CACHE->set($cache_key, ['code' => $code, 'short' => $short], HOUR_TIMESTAMP);
            return [$code, $short];
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probe', sprintf('Raison du zéro imprimante non calculée pour la sonde (agent %d) : réponse envoyée sans elle.', $agents_id), $e);
            return ['', ''];
        }
    }

    /** Texte envoyé au journal du PC : une ligne, sans caractère de contrôle, borné. */
    public static function pcText(string $text, int $max): string {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        return mb_substr((string) preg_replace('/ {2,}/', ' ', $text), 0, $max);
    }

    /**
     * Ligne de l'onglet Historique de l'agent (natif GLPI). Hors session (passage du script, inventaire), l'heure
     * courante que lit le journal natif est posée ici si GLPI ne l'a pas fait. Jamais d'exception.
     */
    public static function agentHistory(int $agents_id, string $message): void {
        if ($agents_id <= 0) {
            return;
        }
        try {
            if (!isset($_SESSION['glpi_currenttime'])) {
                $_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');
            }
            Log::history($agents_id, Agent::class, [0, '', mb_substr($message, 0, 255)], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probe', sprintf('Ligne d\'historique de l\'agent %d non écrite.', $agents_id), $e);
        }
    }

    /** Compte rendu d'une mise à jour : réussie, en échec, ou reportée (agent occupé). */
    public static function recordResult(array $row, array $payload): void {
        $outcome = (string) ($payload['outcome'] ?? '');
        $state   = match ($outcome) {
            'done'   => self::STATE_DONE,
            'busy'   => self::STATE_BUSY,
            default  => self::STATE_FAILED,
        };
        $to      = self::cleanVersion((string) ($payload['to'] ?? ''));
        $from    = self::cleanVersion((string) ($payload['from'] ?? ''));
        $message = mb_substr(self::composeMessage($payload), 0, 255);
        $fields  = [
            'update_state'   => $state,
            'update_message' => $message !== '' ? $message : null,
            'update_from'    => $from,
            'update_to'      => $to,
            'update_date'    => self::now(),
            'last_contact'   => self::now(),
        ];
        if ($state === self::STATE_DONE && $to !== null) {
            $fields['agent_version'] = $to;
        }
        // Réussie ou en échec : la demande « maintenant » est servie. Reportée (agent occupé) : elle reste posée.
        if ($state !== self::STATE_BUSY) {
            $fields['update_now'] = 0;
        }
        self::store((int) $row['id'], $fields);
        // Erreurs de la sonde : un échec en est une, jusqu'à la mise à jour réussie ; l'attente d'un compte rendu cesse.
        $owner = PluginPrintgestionProbeevent::fromProbekey($row);
        PluginPrintgestionProbeevent::resolve($owner, 'maj', ['sans_compte_rendu', 'compte_rendu']);
        if ($state === self::STATE_FAILED) {
            PluginPrintgestionProbeevent::raise($owner, 'maj', (string) ($payload['reason'] ?? '') !== '' ? (string) $payload['reason'] : 'echec',
                sprintf(__('Mise à jour de GLPI Agent %1$s → %2$s en échec : %3$s', 'printgestion'), $from ?? '?', $to ?? '?', $message !== '' ? $message : __('cause inconnue', 'printgestion')),
                trim((string) ($payload['details'] ?? '')));
        } elseif ($state === self::STATE_DONE) {
            PluginPrintgestionProbeevent::resolve($owner, 'maj');
        }
        PluginPrintgestionLogger::info('probe', sprintf(
            'Sonde %1$s (entité %2$d) : mise à jour %3$s → %4$s : %5$s%6$s.',
            (string) $row['computer'],
            (int) $row['entities_id'],
            $from ?? '?',
            $to ?? '?',
            $state,
            $message !== '' ? ' (' . $message . ')' : ''
        ));
    }

    /**
     * Cause d'un report ou d'un échec, en français : le PC envoie une cause codée et ses valeurs (son journal, lui,
     * reste en ASCII). Une cause inconnue (ancien script) garde le texte du PC.
     */
    public static function composeMessage(array $payload): string {
        $raw = trim((string) ($payload['message'] ?? ''));
        return match ((string) ($payload['reason'] ?? '')) {
            'unreachable' => __('agent injoignable sur son interface locale : nouvel essai la nuit suivante', 'printgestion'),
            'busy'        => __('agent en plein travail : nouvel essai la nuit suivante', 'printgestion'),
            'msi_busy'    => __('une autre installation est en cours sur ce PC (Windows Installer occupé) : nouvel essai la nuit suivante', 'printgestion'),
            'interrupted' => __('installation interrompue (PC redémarré ou éteint pendant qu\'elle se faisait) : elle est retentée d\'elle-même, trois fois au plus', 'printgestion'),
            'reboot'      => __('installeur passé, Windows demande un redémarrage du PC pour finir : la version est revérifiée la nuit suivante', 'printgestion'),
            'download'    => sprintf(__('téléchargement de l\'installeur refusé ou interrompu (%s)', 'printgestion'), (string) ($payload['status'] ?? '?')),
            'incomplete'  => sprintf(__('téléchargement de l\'installeur incomplet (%s) : coupure du réseau ou disque plein sur le PC, nouvel essai la nuit suivante', 'printgestion'), (string) ($payload['status'] ?? '?')),
            'checksum'    => __('fichier reçu différent de celui vérifié par GLPI (empreinte) : refusé, rien n\'a été installé', 'printgestion'),
            'files'       => __('le PC n\'a pas pu écrire la commande d\'installation (disque plein, droits du dossier) : rien n\'a été installé', 'printgestion'),
            'install'     => sprintf(__('code de l\'installeur %1$s, version constatée %2$s', 'printgestion'), (string) ($payload['code'] ?? '?'), ($payload['found'] ?? '') !== '' ? (string) $payload['found'] : __('inconnue', 'printgestion'))
                . (trim((string) ($payload['details'] ?? '')) !== '' ? ' — ' . trim((string) $payload['details']) : ''),
            default       => $raw,
        };
    }

    /** Relevé reçu (son dernier morceau) : date et volume, pour la fiche de la sonde. */
    public static function recordStatus(array $row, int $printers, int $read): void {
        self::store((int) $row['id'], [
            'status_date'     => self::now(),
            'status_printers' => $printers,
            'status_read'     => $read,
            'last_contact'    => self::now(),
        ]);
    }

    /** Morceau intermédiaire d'un relevé : la sonde est vivante, le relevé n'est pas fini. */
    public static function touch(array $row): void {
        self::store((int) $row['id'], ['last_contact' => self::now()]);
    }

    // ── Ce que voit l'écran ────────────────────────────────────────────────────

    /** Lignes des sondes enregistrées, par agent. */
    public static function getForAgents(array $agents_ids): array {
        global $DB;

        $ids = array_values(array_filter(array_map('intval', $agents_ids)));
        if (empty($ids) || !$DB->tableExists(self::getTable())) {
            return [];
        }
        $out = [];
        // Deux clés sur un agent (rattachement sur le nom seul, l'autre clé n'est pas supprimée) : la plus récemment
        // vue l'emporte.
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['agents_id' => $ids], 'ORDER' => ['last_contact', 'id']]) as $row) {
            $out[(int) $row['agents_id']] = $row;
        }
        return $out;
    }

    public static function getForAgent(int $agents_id): ?array {
        return self::getForAgents([$agents_id])[$agents_id] ?? null;
    }

    /** Sonde sans nouvelles depuis STALE_DAYS jours. */
    public static function isStale(array $row): bool {
        $last = empty($row['last_contact']) ? 0 : (int) strtotime((string) $row['last_contact']);
        return $last < time() - self::STALE_DAYS * DAY_TIMESTAMP;
    }

    /**
     * Ce que dit la colonne « Dernière vérification » et la fiche : [niveau (ok|info|warning|danger), texte court, détail].
     */
    public static function describe(?array $row, ?array $pending = null): array {
        if ($row === null && $pending !== null) {
            // Le PC a enregistré son script, GLPI ne connaît pas encore son agent (premier inventaire en cours) : rien à
            // faire, et surtout pas reposer le script.
            return ['info', sprintf(__('Script enregistré à %s, rattachement au prochain passage', 'printgestion'), self::shortTime((string) ($pending['date_creation'] ?? ''))),
                sprintf(__('Le PC « %s » a enregistré le script de sonde ; GLPI le relie à cet agent à son prochain passage (trente minutes au plus) ou au prochain inventaire du PC. Rien à faire.', 'printgestion'), (string) ($pending['computer'] ?? ''))];
        }
        if ($row === null) {
            return ['warning', __('Ancien mécanisme', 'printgestion'), __('Cette sonde n\'a pas encore le script de sonde de la 1.0.3 : sa mise à jour, si elle a été posée, vise la version écrite le jour de l\'installation. Sur la fiche de la sonde, « Poser le script de sonde » fabrique un fichier à lancer une fois sur ce PC (relancer le fichier d\'installation de l\'entité fait de même) : ensuite tout se fait seul.', 'printgestion')];
        }
        $date = empty($row['update_date']) ? '' : Html::convDateTime((string) $row['update_date']);
        $to   = (string) ($row['update_to'] ?? '');
        if (self::isStale($row)) {
            return ['danger', sprintf(__('Sans nouvelles depuis le %s', 'printgestion'), Html::convDateTime((string) $row['last_contact'])),
                sprintf(__('Le script de sonde n\'a pas appelé GLPI depuis %d jours : PC éteint, script retiré, ou serveur GLPI injoignable depuis ce PC.', 'printgestion'), self::STALE_DAYS)];
        }
        return match ((string) ($row['update_state'] ?? '')) {
            self::STATE_UPTODATE    => ['ok', sprintf(__('À jour (%s)', 'printgestion'), $date), ''],
            self::STATE_DONE        => ['ok', sprintf(__('Mise à jour réussie (%s)', 'printgestion'), $date), sprintf(__('GLPI Agent %1$s → %2$s.', 'printgestion'), (string) ($row['update_from'] ?? '?'), $to)],
            self::STATE_SENT        => ['info', sprintf(__('Mise à jour en cours (%s)', 'printgestion'), $date), sprintf(__('Installeur %s envoyé à la sonde : le compte rendu arrive à la fin de l\'installation.', 'printgestion'), $to)],
            self::STATE_BUSY        => ['info', sprintf(__('Reportée, agent occupé (%s)', 'printgestion'), $date), (string) ($row['update_message'] ?? '')],
            self::STATE_MANUAL      => ['info', sprintf(__('À faire à la main (%s)', 'printgestion'), $date), sprintf(__('Mise à jour automatique non posée sur ce PC : version %s disponible, bouton « Mettre à jour maintenant ».', 'printgestion'), $to)],
            self::STATE_NOINSTALLER => ['warning', sprintf(__('Installeur absent (%s)', 'printgestion'), $date), (string) ($row['update_message'] ?? '')],
            self::STATE_FAILED      => ['danger', sprintf(__('Échec de la mise à jour (%s)', 'printgestion'), $date), (string) ($row['update_message'] ?? '')],
            default                 => ['info', __('Pas encore vérifiée', 'printgestion'), __('La première vérification a lieu la nuit (3 h sur le PC) ou au premier passage du script.', 'printgestion')],
        };
    }

    /** Heure seule pour aujourd'hui, date et heure sinon. */
    private static function shortTime(string $datetime): string {
        if ($datetime === '') {
            return '?';
        }
        return substr($datetime, 0, 10) === date('Y-m-d') ? substr($datetime, 11, 5) : (string) Html::convDateTime($datetime);
    }

    /** « Dernier passage du script : le … depuis … » : distingue un silence normal d'une tâche arrêtée. */
    public static function lastPassText(array $row): string {
        if (empty($row['last_contact'])) {
            return __('Dernier passage du script : aucun connu.', 'printgestion');
        }
        $ip = trim((string) ($row['last_ip'] ?? ''));
        return $ip !== ''
            ? sprintf(__('Dernier passage du script : %1$s, depuis %2$s.', 'printgestion'), Html::convDateTime((string) $row['last_contact']), $ip)
            : sprintf(__('Dernier passage du script : %s.', 'printgestion'), Html::convDateTime((string) $row['last_contact']));
    }

    /** Icône et couleur d'un niveau de describe(). */
    public static function levelIcon(string $level): string {
        return match ($level) {
            'ok'      => 'ti ti-circle-check text-success',
            'danger'  => 'ti ti-alert-circle text-danger',
            'warning' => 'ti ti-alert-triangle text-warning',
            default   => 'ti ti-info-circle text-info',
        };
    }

    /** Colonnes « Dernière vérification » et « Script de sonde » des listes d'agents (Agentview::OPTION_CHECK, OPTION_SCRIPT). */
    static function getSpecificValueToDisplay($field, $values, array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'sonde_sha') {
            // La valeur est l'état calculé par le moteur (scriptStateSql()), pas l'empreinte.
            return self::scriptBadge((string) ($values['sonde_sha'] ?? ''), (int) ($options['raw_data']['id'] ?? 0), $values);
        }
        if ($field === 'update_state') {
            $row = null;
            if ((string) ($values['update_state'] ?? '') !== '' || (string) ($values['last_contact'] ?? '') !== '') {
                $row = [
                    'update_state'   => (string) ($values['update_state'] ?? ''),
                    'update_date'    => $values['update_date'] ?? null,
                    'update_to'      => $values['update_to'] ?? null,
                    'update_from'    => $values['update_from'] ?? null,
                    'update_message' => $values['update_message'] ?? null,
                    'last_contact'   => $values['last_contact'] ?? null,
                ];
            }
            // Sans clé : celle que le PC a peut-être déjà enregistrée, en attente de rattachement (ligne de la liste
            // des agents : son identifiant est celui de l'agent).
            $pending = $row === null ? self::findPending((int) ($options['raw_data']['id'] ?? 0)) : null;
            [$level, $text, $detail] = self::describe($row, $pending);
            return "<span title='" . htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') . "'><i class='" . self::levelIcon($level) . " me-1'></i>"
                . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . "</span>";
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    /** Liste de choix du filtre « Script de sonde ». */
    static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = []) {
        if ($field === 'sonde_sha') {
            $options['display'] = false;
            $options['value']   = is_array($values) ? ($values[$field] ?? '') : $values;
            return Dropdown::showFromArray($name, array_map(static fn(array $label): string => $label[0], self::getScriptLabels()), $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /**
     * Sondes en difficulté : mise à jour en échec, sans nouvelles, ou erreur rencontrée (1.0.3 : installation,
     * lanceur, script, agent, relevé… — PluginPrintgestionProbeevent), une ligne par sonde, ses erreurs ouvertes dans
     * « events ». Pour la carte Santé et l'onglet Alertes ; entités données, ou toutes.
     */
    public static function getProblems(?array $entities = null): array {
        global $DB;

        if (!$DB->tableExists(self::getTable())) {
            return [];
        }
        $where = ['OR' => [
            'update_state'   => self::STATE_FAILED,
            'last_contact'   => ['<', date('Y-m-d H:i:s', time() - self::STALE_DAYS * DAY_TIMESTAMP)],
        ]];
        if ($entities !== null) {
            $where = ['AND' => [$where, ['entities_id' => $entities]]];
        }
        $out      = [];
        $by_agent = [];
        $by_key   = [];
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => $where, 'ORDER' => ['last_contact']]) as $row) {
            $out[] = $row + ['events' => []];
            if ((int) $row['agents_id'] > 0) {
                $by_agent[(int) $row['agents_id']] = array_key_last($out);
            }
            $by_key[(int) $row['id']] = array_key_last($out);
        }
        $open    = PluginPrintgestionProbeevent::getAllOpen($entities);
        $missing = array_values(array_diff(array_keys($open), array_keys($by_agent)));
        if ($missing !== []) {
            foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['agents_id' => $missing]]) as $row) {
                $out[] = $row + ['events' => []];
                $by_agent[(int) $row['agents_id']] = array_key_last($out);
            }
        }
        foreach ($open as $agents_id => $events) {
            if (isset($by_agent[$agents_id])) {
                $out[$by_agent[$agents_id]]['events'] = $events;
                continue;
            }
            // Sonde sans clé (script jamais posé : installation en échec) : ce que l'erreur sait d'elle.
            $out[] = [
                'id'           => 0,
                'agents_id'    => $agents_id,
                'entities_id'  => (int) $events[0]['entities_id'],
                'computer'     => (string) $events[0]['computer'],
                'last_contact' => (string) $events[0]['date_last'],
                'update_state' => null,
                'events'       => $events,
            ];
        }
        // Sondes que GLPI n'a pas encore rattachées à un agent : leurs erreurs aussi, sous le nom du PC.
        foreach (PluginPrintgestionProbeevent::getOpenWithoutAgent($entities) as $orphan) {
            $key_id = (int) $orphan['probekeys_id'];
            if ($key_id > 0 && isset($by_key[$key_id])) {
                $out[$by_key[$key_id]]['events'] = array_merge($out[$by_key[$key_id]]['events'], $orphan['events']);
                continue;
            }
            $row = $key_id > 0 ? $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $key_id], 'LIMIT' => 1])->current() : null;
            $out[] = (is_array($row) ? $row : [
                'id'           => 0,
                'agents_id'    => 0,
                'entities_id'  => $orphan['entities_id'],
                'computer'     => $orphan['computer'],
                'last_contact' => (string) $orphan['events'][0]['date_last'],
                'update_state' => null,
            ]) + ['events' => $orphan['events']];
        }
        return $out;
    }

    /** Ce qui ne va pas sur une sonde de getProblems(), en une ligne. */
    public static function problemText(array $row): string {
        $events = (array) ($row['events'] ?? []);
        if ($events !== []) {
            return PluginPrintgestionProbeevent::summarize($events[0])
                . (count($events) > 1 ? ' ' . sprintf(__('(et %d autre(s))', 'printgestion'), count($events) - 1) : '');
        }
        return self::describe($row)[1];
    }

    /**
     * Ligne de la carte « Santé de la configuration » : sondes en échec ou sans nouvelles (rouge), sondes encore sur
     * l'ancien mécanisme (bleu, à faire une fois), sinon tout va bien.
     */
    public static function getHealthCheck(): array {
        global $DB;

        $esc      = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $problems = self::getProblems();
        $lines    = [];
        foreach (array_slice($problems, 0, 10) as $row) {
            $lines[] = $esc((string) $row['computer'] . ' — ' . self::problemText($row));
        }
        // Sondes connues de GLPI (vue des sondes) sans clé : l'ancien mécanisme, encore à remplacer — sauf celles dont
        // le PC a déjà enregistré son script, en attente de rattachement (rien à faire).
        $old = 0;
        if ($DB->tableExists(PluginPrintgestionAgentview::getTable())) {
            $without_key = array_map(static fn(array $r): int => (int) $r['agents_id'], iterator_to_array($DB->request([
                'SELECT'    => ['v.agents_id'],
                'FROM'      => PluginPrintgestionAgentview::getTable() . ' AS v',
                'LEFT JOIN' => [self::getTable() . ' AS k' => ['ON' => ['v' => 'agents_id', 'k' => 'agents_id']]],
                'WHERE'     => ['v.is_probe' => 1, 'k.id' => null],
            ]), false));
            $old = count(array_diff($without_key, array_keys(self::getPendingByAgent())));
        }
        // Clés refusées (PC qui appelle avec une clé que ce GLPI ne connaît pas) : à adopter depuis la fiche de la sonde.
        $refused = self::getRefused();
        foreach (array_slice($refused, 0, 5) as $entry) {
            $agents_id = self::findAgentForRefused($entry);
            $line      = $esc(sprintf(__('Clé refusée : PC « %1$s » depuis %2$s, dernier appel le %3$s', 'printgestion'),
                (string) $entry['computer'], (string) $entry['ip'], Html::convDateTime(date('Y-m-d H:i:s', (int) $entry['last']))));
            $lines[]   = $agents_id > 0
                ? $line . " — <a href='" . $esc(PluginPrintgestionAgentsetting::getPageURL($agents_id)) . "'>" . $esc(__('fiche de la sonde', 'printgestion')) . "</a>"
                : $line;
        }
        $notes = [];
        if ($old > 0) {
            $notes[] = sprintf(_n('%d sonde encore sur l\'ancien mécanisme : relancer une fois son fichier d\'installation, ou « Poser le script de sonde » depuis sa fiche.', '%d sondes encore sur l\'ancien mécanisme : relancer une fois leur fichier d\'installation, ou « Poser le script de sonde » depuis leur fiche.', $old, 'printgestion'), $old);
        }
        if ($refused !== []) {
            $notes[] = sprintf(_n('%d PC appelle avec une clé de sonde inconnue de ce GLPI : « Adopter » sur la fiche de sa sonde.', '%d PC appellent avec une clé de sonde inconnue de ce GLPI : « Adopter » sur la fiche de leur sonde.', count($refused), 'printgestion'), count($refused));
        }
        if ($problems !== []) {
            $state  = PluginPrintgestionConfighealth::STATE_ERROR;
            $status = sprintf(_n('%d sonde en erreur (installation, script, agent, mise à jour, relevé) ou sans nouvelles.', '%d sondes en erreur (installation, script, agent, mise à jour, relevé) ou sans nouvelles.', count($problems), 'printgestion'), count($problems));
        } elseif ($notes !== []) {
            $state  = PluginPrintgestionConfighealth::STATE_INFO;
            $status = implode(' ', $notes);
        } else {
            $state  = PluginPrintgestionConfighealth::STATE_OK;
            $status = __('Toutes les sondes rendent compte à GLPI.', 'printgestion');
        }
        return [
            'key'    => 'probe_script',
            'group'  => 'recommended',
            'label'  => __('Sondes : mise à jour et relevé d\'état', 'printgestion'),
            'state'  => $state,
            'status' => $status,
            'breaks' => __('Une sonde dont la mise à jour échoue reste sur une ancienne version de GLPI Agent ; une sonde en erreur ou sans nouvelles ne relève plus l\'état de ses imprimantes (erreurs, alertes), parfois plus rien du tout.', 'printgestion'),
            'fix'    => __('Collecte SNMP / Déploiement Agent → Sondes : colonne « Erreurs de la sonde », carte « Erreurs de la sonde » de chaque sonde (où, pourquoi, depuis quand)', 'printgestion'),
            'url'    => PluginPrintgestionAgentsetting::getPageURL(),
            'detail' => implode('<br>', $lines),
        ];
    }

    /** « Mettre à jour maintenant » : au prochain passage du script, sans attendre la nuit. */
    public static function askUpdateNow(int $agents_id): bool {
        global $DB;

        $row = self::getForAgent($agents_id);
        if ($row === null) {
            return false;
        }
        $fields = ['update_now' => 1, 'date_mod' => self::now()];
        if ((string) ($row['update_state'] ?? '') === self::STATE_SENT) {
            // Installeur déjà envoyé, sans compte rendu : redemandé exprès, il repart au passage suivant au lieu
            // d'attendre deux heures. Pendant une installation le PC n'appelle pas : jamais deux à la fois.
            $fields += ['update_state' => '', 'update_message' => null];
        }
        return (bool) $DB->update(self::getTable(), $fields, ['id' => (int) $row['id']]);
    }

    /** Mise à jour automatique allumée ou coupée pour une sonde, sans rien relancer sur le PC. */
    public static function setAutoUpdate(int $agents_id, bool $auto): bool {
        global $DB;

        $row = self::getForAgent($agents_id);
        if ($row === null) {
            return false;
        }
        return (bool) $DB->update(self::getTable(), ['auto_update' => $auto ? 1 : 0, 'date_mod' => self::now()], ['id' => (int) $row['id']]);
    }

    /** Agent supprimé de GLPI : sa clé reste, sans agent, jusqu'à ce que le PC revienne ou se taise trente jours. */
    public static function detachAgent(int $agents_id): void {
        global $DB;

        if ($agents_id > 0 && $DB->tableExists(self::getTable())) {
            $DB->update(self::getTable(), ['agents_id' => 0, 'date_mod' => self::now()], ['agents_id' => $agents_id]);
        }
    }

    /** Une sonde retirée (fichier de retrait) : sa clé ne vaut plus rien. */
    public static function revoke(int $entities_id, string $computer, int $agents_id = 0): void {
        global $DB;

        if (!$DB->tableExists(self::getTable())) {
            return;
        }
        $computer = self::normalizeComputer($computer);
        if ($computer !== '') {
            $DB->delete(self::getTable(), ['entities_id' => $entities_id, 'computer' => $computer]);
            PluginPrintgestionProbeevent::closeAll($entities_id, $computer);
        }
        if ($agents_id > 0) {
            $DB->delete(self::getTable(), ['agents_id' => $agents_id]);
            PluginPrintgestionProbeevent::closeAll(0, '', $agents_id);
        }
    }

    // ── Clés refusées ──────────────────────────────────────────────────────────

    /** Clés inconnues vues par front/probe.php : liste courte dans la configuration du plugin (pas de table). */
    const REFUSED_LIST = 'probe_refused_keys';

    /** Clés refusées gardées, au plus, et leur durée (jours). */
    const REFUSED_MAX  = 40;
    const REFUSED_DAYS = 30;

    /** Écritures concurrentes de la liste : nouvel essai, au plus ce nombre de fois. */
    const REFUSED_TRIES = 3;

    /** Sonde dont le script se tait depuis ce délai (secondes) : sa clé peut être remplacée par une clé refusée. */
    const ADOPT_SILENCE = 2 * HOUR_TIMESTAMP;

    /**
     * Appel avec une clé que ce GLPI ne connaît pas (sonde retirée, base restaurée, clé d'une autre installation) :
     * une ligne dans printgestion.log par clé et par heure au plus, avec le nombre de refus entre deux lignes. Le
     * passage d'un PC (a=hello) dit son nom et son deviceid : la clé est notée, une fois par heure, pour qu'un
     * administrateur puisse l'adopter depuis la fiche de la sonde. Jamais d'exception : la réponse reste un 403.
     */
    public static function noteRefused(string $key, string $action, array $payload, string $from): void {
        global $GLPI_CACHE;

        try {
            $valid     = preg_match('/^[0-9a-f]{64}$/', $key) === 1;
            $hash      = $valid ? hash('sha256', $key) : '';
            $cache_key = 'printgestion_probe_refus_' . ($valid ? substr($hash, 0, 32) : 'invalide');
            $now       = time();
            $seen      = $GLPI_CACHE->get($cache_key);
            if (!is_array($seen) || $now - (int) ($seen['logged'] ?? 0) >= HOUR_TIMESTAMP) {
                $between = is_array($seen) ? (int) ($seen['count'] ?? 0) : 0;
                PluginPrintgestionLogger::warning('probe', sprintf(
                    'Appel de sonde « %1$s » refusé : %2$s (sonde retirée, ou clé d\'une autre installation)%3$s (depuis %4$s).',
                    $action,
                    $valid ? sprintf('clé inconnue %s', substr($hash, 0, 8)) : 'clé absente ou mal formée',
                    $between > 0 ? sprintf(' ; %d autre(s) refus de cette clé depuis la ligne précédente', $between) : '',
                    $from
                ));
                $seen = ['logged' => $now, 'count' => 0];
            } else {
                $seen['count'] = (int) ($seen['count'] ?? 0) + 1;
            }
            $GLPI_CACHE->set($cache_key, $seen, 2 * DAY_TIMESTAMP);
            if ($valid && trim((string) ($payload['computer'] ?? '')) !== '') {
                $list_key = 'printgestion_probe_refus_liste_' . substr($hash, 0, 32);
                if (!$GLPI_CACHE->get($list_key)) {
                    self::rememberRefused($hash, $payload, $from);
                    $GLPI_CACHE->set($list_key, 1, HOUR_TIMESTAMP);
                }
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probe', 'Clé de sonde refusée non notée.', $e);
        }
    }

    /** Une clé refusée ajoutée à la liste, ou mise à jour (dernier appel, adresse). */
    private static function rememberRefused(string $hash, array $payload, string $from): void {
        $clean = static fn(string $text, int $max): string => mb_substr(trim((string) preg_replace('/[^\x20-\x7E]+/', '', $text)), 0, $max);
        $now   = time();
        for ($try = 0; $try < self::REFUSED_TRIES; $try++) {
            $state = PluginPrintgestionAgenttoken::readList(self::REFUSED_LIST);
            $list  = self::pruneRefused($state['list']);
            $old   = null;
            foreach ($list as $i => $entry) {
                if ((string) $entry['hash'] === $hash) {
                    $old = $entry;
                    unset($list[$i]);
                }
            }
            $platform = self::cleanPlatform((string) ($payload['platform'] ?? ''));
            $list[] = [
                'hash'     => $hash,
                'computer' => $clean((string) ($payload['computer'] ?? ''), 60),
                'deviceid' => $clean((string) ($payload['deviceid'] ?? ''), 255),
                'platform' => $platform,
                'asset'    => self::cleanAsset($clean((string) ($payload['asset'] ?? ''), 20), $platform),
                'agent'    => self::cleanVersion((string) ($payload['agent'] ?? '')) ?? '',
                'sonde'    => max(0, (int) ($payload['sonde'] ?? 0)),
                'ip'       => $clean($from, 45),
                'first'    => (int) ($old['first'] ?? $now),
                'last'     => $now,
                'count'    => (int) ($old['count'] ?? 0) + 1,
            ];
            usort($list, static fn(array $a, array $b): int => (int) $b['last'] <=> (int) $a['last']);
            if (PluginPrintgestionAgenttoken::writeList(self::REFUSED_LIST, $state, array_slice($list, 0, self::REFUSED_MAX))) {
                return;
            }
        }
        PluginPrintgestionLogger::error('probe', sprintf('Clé de sonde refusée du PC %s non gardée pour adoption (écritures concurrentes).', $clean((string) ($payload['computer'] ?? ''), 60)));
    }

    /** Entrées bien formées et de moins de REFUSED_DAYS jours. */
    private static function pruneRefused(array $list): array {
        $cutoff = time() - self::REFUSED_DAYS * DAY_TIMESTAMP;
        return array_values(array_filter($list, static fn($e): bool => is_array($e)
            && preg_match('/^[0-9a-f]{64}$/', (string) ($e['hash'] ?? '')) === 1
            && (int) ($e['last'] ?? 0) >= $cutoff));
    }

    /** Clés refusées encore récentes (dernier appel depuis moins de STALE_DAYS jours), les plus récentes d'abord. */
    public static function getRefused(): array {
        $cutoff = time() - self::STALE_DAYS * DAY_TIMESTAMP;
        $list   = array_values(array_filter(
            self::pruneRefused(PluginPrintgestionAgenttoken::readList(self::REFUSED_LIST)['list']),
            static fn(array $e): bool => (int) $e['last'] >= $cutoff
        ));
        usort($list, static fn(array $a, array $b): int => (int) $b['last'] <=> (int) $a['last']);
        return $list;
    }

    /** Agent de GLPI qui porte le deviceid d'une clé refusée, ou 0. */
    private static function findAgentForRefused(array $entry): int {
        global $DB;

        $deviceid = (string) ($entry['deviceid'] ?? '');
        if ($deviceid === '') {
            return 0;
        }
        $row = $DB->request(['SELECT' => ['id'], 'FROM' => Agent::getTable(), 'WHERE' => ['deviceid' => $deviceid], 'LIMIT' => 1])->current();
        return is_array($row) ? (int) $row['id'] : 0;
    }

    /** Adopter une clé : administrateur du plugin et droit Déploiement en modification. */
    public static function canAdopt(): bool {
        return Session::haveRight('plugin_printgestion_config', UPDATE) && Session::haveRight(self::$rightname, UPDATE);
    }

    /** Un autre agent de GLPI, tous clients confondus, porte-t-il ce nom court ? Le nom seul ne désigne alors aucun PC. */
    private static function isNameShared(string $short, int $agents_id): bool {
        global $DB;

        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $short) . '%';
        foreach ($DB->request([
            'FROM'  => Agent::getTable(),
            'WHERE' => ['NOT' => ['id' => $agents_id], 'OR' => [['name' => ['LIKE', $like]], ['deviceid' => ['LIKE', $like]]]],
        ]) as $row) {
            if (in_array($short, self::agentShortNames($row), true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Clés refusées qui peuvent devenir celle de cet agent : même PC (deviceid ; sans deviceid, nom court qu'aucun autre
     * agent ne porte, et aucune clé en place), et l'agent n'a pas de script vivant — pas de clé, ou une clé muette depuis ADOPT_SILENCE alors que la clé refusée a parlé après.
     */
    public static function getAdoptableForAgent(array $agent_fields): array {
        $current  = self::getForAgent((int) ($agent_fields['id'] ?? 0));
        $deviceid = (string) ($agent_fields['deviceid'] ?? '');
        $names    = self::agentShortNames($agent_fields);
        $out      = [];
        foreach (self::getRefused() as $entry) {
            $short   = self::shortName((string) $entry['computer']);
            $same_pc = ($deviceid !== '' && strcasecmp((string) $entry['deviceid'], $deviceid) === 0)
                || ((string) $entry['deviceid'] === '' && $current === null && in_array($short, $names, true) && !self::isNameShared($short, (int) ($agent_fields['id'] ?? 0)));
            if (!$same_pc) {
                continue;
            }
            if ($current !== null) {
                $last = empty($current['last_contact']) ? 0 : (int) strtotime((string) $current['last_contact']);
                if ($last > time() - self::ADOPT_SILENCE || (int) $entry['last'] <= $last) {
                    continue;
                }
            }
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * « Adopter » : la clé refusée devient celle de la sonde de cet agent (une clé muette de cet agent est remplacée,
     * ses erreurs reprises). Le PC n'a rien à refaire : son prochain passage est accepté. Droits, entité et
     * conditions revérifiés ici.
     *
     * @return array ['ok' => bool, 'message' => string]
     */
    public static function adopt(int $agents_id, string $hash): array {
        global $DB;

        $no = static fn(string $message): array => ['ok' => false, 'message' => $message];
        if (!PluginPrintgestionConfig::isFeatureEnabled('deploiement') || !self::canAdopt()) {
            return $no(__('Réservé aux administrateurs de Print Gestion (droit Déploiement en modification).', 'printgestion'));
        }
        $agent = new Agent();
        if ($agents_id <= 0 || !$agent->getFromDB($agents_id) || !Session::haveAccessToEntity((int) $agent->fields['entities_id'])) {
            return $no(__('Sonde introuvable ou hors de vos entités.', 'printgestion'));
        }
        $entry = null;
        foreach (self::getAdoptableForAgent($agent->fields) as $candidate) {
            if (hash_equals((string) $candidate['hash'], $hash)) {
                $entry = $candidate;
            }
        }
        if ($entry === null) {
            return $no(__('Cette clé ne peut plus être adoptée ici (déjà adoptée, trop ancienne, ou la sonde a repris contact).', 'printgestion'));
        }
        if (countElementsInTable(self::getTable(), ['key_hash' => $hash]) > 0) {
            return $no(__('Cette clé est déjà celle d\'une sonde.', 'printgestion'));
        }
        $current = self::getForAgent($agents_id);
        $now     = self::now();
        $ok      = $DB->insert(self::getTable(), [
            'entities_id'   => (int) $agent->fields['entities_id'],
            'agents_id'     => $agents_id,
            'computer'      => self::normalizeComputer((string) $entry['computer']),
            'platform'      => (string) $entry['platform'],
            'asset'         => (string) $entry['asset'],
            'key_hash'      => $hash,
            'auto_update'   => $current !== null ? (int) $current['auto_update'] : 1,
            'update_now'    => 0,
            'sonde_version' => (int) $entry['sonde'],
            'agent_version' => (string) $entry['agent'] !== '' ? (string) $entry['agent'] : null,
            'last_contact'  => date('Y-m-d H:i:s', (int) $entry['last']),
            'last_ip'       => (string) $entry['ip'],
            'users_id'      => (int) Session::getLoginUserID(),
            'date_creation' => $now,
            'date_mod'      => $now,
        ]);
        if (!$ok) {
            return $no(__('Clé non enregistrée.', 'printgestion'));
        }
        $new_id = (int) $DB->insertId();
        if ($current !== null) {
            // La clé muette de cet agent s'en va ; ses erreurs et ses commandes en attente passent à la clé adoptée.
            $DB->delete(self::getTable(), ['id' => (int) $current['id']]);
            PluginPrintgestionProbeevent::moveToKey([(int) $current['id']], $new_id);
            PluginPrintgestionProbecommand::moveToKey([(int) $current['id']], $new_id, $agents_id);
        }
        PluginPrintgestionProbeevent::attachToAgent($new_id, $agents_id);
        for ($try = 0; $try < self::REFUSED_TRIES; $try++) {
            $state = PluginPrintgestionAgenttoken::readList(self::REFUSED_LIST);
            $list  = array_values(array_filter(self::pruneRefused($state['list']), static fn(array $e): bool => (string) $e['hash'] !== $hash));
            if (PluginPrintgestionAgenttoken::writeList(self::REFUSED_LIST, $state, $list)) {
                break;
            }
        }
        self::$pending = null;
        PluginPrintgestionLogger::info('probe', sprintf('Clé refusée du PC %1$s (depuis %2$s, clé %3$s) adoptée par %4$s : elle devient celle de l\'agent %5$d%6$s.',
            (string) $entry['computer'], (string) $entry['ip'], substr($hash, 0, 8), getUserName((int) Session::getLoginUserID()), $agents_id,
            $current !== null ? sprintf(', à la place de la clé muette n° %d', (int) $current['id']) : ''));
        self::agentHistory($agents_id, sprintf(__('Clé de sonde du PC « %1$s » (adresse %2$s) adoptée : le script reprend à son prochain passage.', 'printgestion'),
            (string) $entry['computer'], (string) $entry['ip']));
        return ['ok' => true, 'message' => sprintf(__('Clé adoptée : le PC « %s » est de nouveau accepté à son prochain passage (trente minutes au plus).', 'printgestion'), (string) $entry['computer'])];
    }

    /** URL de l'action « Adopter ». */
    public static function getAdoptURL(): string {
        return PLUGIN_PRINTGESTION_WEBDIR . '/front/probekey.php';
    }

    /**
     * Carte « Clé refusée » de la page d'une sonde : le PC de cet agent appelle GLPI avec une clé inconnue. Rien si
     * aucune clé ne peut être adoptée ici, ou sans le droit de l'adopter.
     */
    public static function showRefusedForAgent(Agent $agent): void {
        if (!self::canAdopt()) {
            return;
        }
        $entries = self::getAdoptableForAgent($agent->fields);
        if ($entries === []) {
            return;
        }
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        echo "<div class='card mb-3' id='pg-probe-refused'><div class='card-status-start bg-warning'></div><div class='card-header d-flex align-items-center gap-2'>"
            . "<i class='ti ti-key-off text-warning'></i><h3 class='card-title mb-0'>" . $esc(__('Clé de sonde refusée', 'printgestion')) . "</h3><div class='ms-auto'>"
            . PluginPrintgestionUi::infoButton(__('Clé de sonde refusée', 'printgestion'),
                '<p>' . $esc(__('Le PC de cette sonde appelle GLPI avec une clé que ce GLPI ne connaît pas (sonde retirée puis revenue, base restaurée, clé d\'une autre installation) : rien ne lui est confié.', 'printgestion')) . '</p>'
                . '<p>' . $esc(__('« Adopter » fait de cette clé celle de la sonde : son prochain passage est accepté, rien à lancer sur le PC. Vérifiez l\'adresse : c\'est celle du PC qui appelle.', 'printgestion')) . '</p>')
            . "</div></div><div class='card-body'>";
        foreach ($entries as $entry) {
            echo "<form method='post' action='" . $esc(self::getAdoptURL()) . "' class='d-flex flex-wrap align-items-center gap-2 mb-2'>"
                . Html::hidden('agents_id', ['value' => (int) $agent->getID()])
                . Html::hidden('key', ['value' => (string) $entry['hash']])
                . "<span>" . $esc(sprintf(__('PC « %1$s », depuis %2$s : refusé depuis le %3$s, dernier appel le %4$s.', 'printgestion'),
                    (string) $entry['computer'], (string) $entry['ip'], Html::convDateTime(date('Y-m-d H:i:s', (int) $entry['first'])),
                    Html::convDateTime(date('Y-m-d H:i:s', (int) $entry['last'])))) . "</span>"
                . "<button type='submit' name='adopt' value='1' data-pg-submit-once='1' class='btn btn-sm btn-primary'><i class='ti ti-key me-1'></i>"
                . $esc(__('Adopter', 'printgestion')) . "</button>"
                . Html::closeForm(false);
        }
        echo "</div></div>";
    }

    static function uninstall(Migration $migration) {
        return true;
    }
}
