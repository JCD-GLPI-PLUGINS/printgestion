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
 * L'enregistrement consomme une clé à usage unique du fichier d'installation, ou de la consigne d'une sonde déjà
 * posée (PluginPrintgestionAgenttoken::USAGE_ENROLL) : vingt-quatre heures, une fois.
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

    /** Nom de PC ramené à sa forme comparable : celle que l'inventaire de l'agent enregistre. */
    public static function normalizeComputer(string $computer): string {
        return mb_substr(trim($computer), 0, 255);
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
        $short = static fn(string $name): string => mb_substr(mb_strtolower(explode('.', (string) preg_replace('/-\d{4}(-\d{2}){5}$/', '', trim($name)))[0]), 0, 15);
        foreach ([(string) $agent->fields['name'], (string) $agent->fields['deviceid'], PluginPrintgestionAgentsetting::getHostName($agent->fields)] as $name) {
            if ($name !== '' && $short($name) === $short($computer)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Enregistre une sonde contre une clé à usage unique déjà consommée : la clé de la sonde est tirée ici et rendue une
     * fois. Une sonde déjà enregistrée pour ce PC dans cette entité est remplacée : une réinstallation n'en laisse pas
     * deux.
     *
     * @return ?string la clé en clair, ou null si rien n'a pu être écrit
     */
    public static function enroll(array $token, array $payload, string $ip): ?string {
        global $DB;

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
        $now = self::now();
        $ok  = $DB->insert(self::getTable(), [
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
            PluginPrintgestionProbeevent::onEnroll(['id' => $new_id, 'agents_id' => $agents_id, 'entities_id' => $entities_id, 'computer' => $computer]);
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

        $agents_id   = (int) $row['agents_id'];
        $agent_found = false;
        if ($agents_id <= 0 || !self::agentExists($agents_id)) {
            $agents_id   = self::findAgent((int) $row['entities_id'], $computer, (string) ($payload['deviceid'] ?? ''));
            $agent_found = $agents_id > 0;
        }
        if ($agent_found) {
            // Une clé par agent : celle d'une pose précédente sur ce PC (nom changé entre deux fichiers d'installation)
            // ne donnera plus de nouvelles ; ses erreurs passent à celle-ci, et elle s'en va.
            $ghosts = array_map(static fn(array $r): int => (int) $r['id'], iterator_to_array($DB->request([
                'SELECT' => ['id'], 'FROM' => self::getTable(), 'WHERE' => ['agents_id' => $agents_id, 'NOT' => ['id' => $id]],
            ]), false));
            if ($ghosts !== []) {
                $DB->delete(self::getTable(), ['id' => $ghosts]);
                PluginPrintgestionProbeevent::moveToKey($ghosts, $id);
            }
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
            $hours    = PluginPrintgestionCollectfrequency::getErrorHoursForEntity((int) $row['entities_id']);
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
        $pc_sha  = strtolower((string) ($payload['sonde_sha'] ?? ''));
        if ($version > (int) ($payload['sonde'] ?? 0) || (preg_match('/^[0-9a-f]{64}$/', $pc_sha) === 1 && $pc_sha !== $sha)) {
            $response['sonde'] = ['version' => $version, 'sha256' => $sha, 'size' => strlen(self::getScript())];
        }

        // Commandes demandées depuis GLPI (test d'une imprimante, capture, journal…) : remises à ce passage.
        $commands = PluginPrintgestionProbecommand::takePending(array_merge($row, ['agents_id' => $agents_id]));
        if ($commands !== []) {
            $response['commands'] = $commands;
        }

        self::store($id, $fields);

        // Erreurs de la sonde : ce qui est réglé se referme ; un installeur absent du serveur en est une.
        $probe = array_merge($row, $fields);
        PluginPrintgestionProbeevent::onHello($probe, $payload, $agent_found);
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
     * complet est plus long, et l'agent déclare le nom complet.
     */
    public static function findAgent(int $entities_id, string $computer, string $deviceid): int {
        global $DB;

        $deviceid = trim($deviceid);
        if ($deviceid !== '' && mb_strlen($deviceid) <= 255) {
            // Dans l'entité de la sonde et ses sous-entités seulement : la clé d'une sonde ouvre les imprimantes de son
            // agent (adresses, identifiants SNMP), jamais celles d'un agent d'un autre client, même avec son deviceid.
            $row = $DB->request(['SELECT' => ['id'], 'FROM' => Agent::getTable(), 'WHERE' => [
                'deviceid'    => $deviceid,
                'entities_id' => array_values(array_map('intval', getSonsOf(Entity::getTable(), $entities_id))),
            ], 'LIMIT' => 1])->current();
            if (is_array($row)) {
                return (int) $row['id'];
            }
        }
        return PluginPrintgestionRaccordement::findAgentByComputer($entities_id, $computer);
    }

    private static function agentExists(int $agents_id): bool {
        return countElementsInTable(Agent::getTable(), ['id' => $agents_id]) > 0;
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
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['agents_id' => $ids]]) as $row) {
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
    public static function describe(?array $row): array {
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

    /** Icône et couleur d'un niveau de describe(). */
    public static function levelIcon(string $level): string {
        return match ($level) {
            'ok'      => 'ti ti-circle-check text-success',
            'danger'  => 'ti ti-alert-circle text-danger',
            'warning' => 'ti ti-alert-triangle text-warning',
            default   => 'ti ti-info-circle text-info',
        };
    }

    /** Colonne « Dernière vérification » de la liste des sondes (Agentview::OPTION_CHECK). */
    static function getSpecificValueToDisplay($field, $values, array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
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
            [$level, $text, $detail] = self::describe($row);
            return "<span title='" . htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') . "'><i class='" . self::levelIcon($level) . " me-1'></i>"
                . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . "</span>";
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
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
        // Sondes connues de GLPI (vue des sondes) sans clé : l'ancien mécanisme, encore à remplacer.
        $old = 0;
        if ($DB->tableExists(PluginPrintgestionAgentview::getTable())) {
            $old = count($DB->request([
                'SELECT'    => ['v.agents_id'],
                'FROM'      => PluginPrintgestionAgentview::getTable() . ' AS v',
                'LEFT JOIN' => [self::getTable() . ' AS k' => ['ON' => ['v' => 'agents_id', 'k' => 'agents_id']]],
                'WHERE'     => ['v.is_probe' => 1, 'k.id' => null],
            ]));
        }
        if ($problems !== []) {
            $state  = PluginPrintgestionConfighealth::STATE_ERROR;
            $status = sprintf(_n('%d sonde en erreur (installation, script, agent, mise à jour, relevé) ou sans nouvelles.', '%d sondes en erreur (installation, script, agent, mise à jour, relevé) ou sans nouvelles.', count($problems), 'printgestion'), count($problems));
        } elseif ($old > 0) {
            $state  = PluginPrintgestionConfighealth::STATE_INFO;
            $status = sprintf(_n('%d sonde encore sur l\'ancien mécanisme : relancer une fois son fichier d\'installation, ou « Poser le script de sonde » depuis sa fiche.', '%d sondes encore sur l\'ancien mécanisme : relancer une fois leur fichier d\'installation, ou « Poser le script de sonde » depuis leur fiche.', $old, 'printgestion'), $old);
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

    static function uninstall(Migration $migration) {
        return true;
    }
}
