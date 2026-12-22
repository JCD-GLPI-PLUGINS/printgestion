<?php
/**
 * PluginPrintgestionAgenttoken — clés temporaires des fichiers d'installation de GLPI Agent.
 *
 * Un seul fichier ne peut pas emporter l'installeur officiel (22 Mo dans un script se ferait refuser par les
 * antivirus, et un exécutable fabriqué ici ne serait pas signé). Le fichier unique vient donc le chercher sur ce
 * serveur GLPI, et pour cela il lui faut une clé — puisque le PC de la sonde n'a aucun compte GLPI.
 *
 * Ce que la clé de récupération ouvre : les fichiers officiels de GLPI Agent d'UN système, déjà vérifiés et servis par
 * ce serveur — des binaires publics publiés par Teclib'. Windows en demande un (le MSI), Linux un (l'installeur Perl),
 * macOS deux (Apple Silicon et Intel) : le script du Mac ne télécharge que celui de sa puce, mais il ne sait laquelle
 * avant d'être lancé. Une clé porte donc la liste de ce qu'elle ouvre, et l'URL dit lequel.
 *
 * Rien d'autre : ni session, ni donnée de GLPI, ni écriture. Elle ne donne donc pas plus que ce que donne github.com
 * à tout le monde ; sa raison d'être est d'éviter d'ouvrir une URL de téléchargement à l'Internet entier, et de
 * laisser une trace de chaque récupération.
 *
 * Un fichier emporte un LOT de trois clés (récupération, compte rendu, enregistrement du script de sonde), valable sept
 * jours et pour UN PC : le premier qui s'en sert réserve le lot. Ce PC-là peut relancer le fichier après un
 * téléchargement coupé (PULL_MAX récupérations au plus) jusqu'au compte rendu d'installation, qui ferme le lot ; un
 * autre PC est refusé. Une clé isolée (fichier de retrait, consigne d'une sonde, fichier de la 1.0.4) est un lot à elle
 * seule.
 *
 * Une clé n'est jamais stockée en clair : seule son empreinte SHA-256 est gardée, comme un mot de passe. Une copie
 * de la base ne permet donc pas de fabriquer un fichier qui marche.
 *
 * Rangement : la table glpi_plugin_printgestion_installkeys, une ligne par clé (jusqu'à la 1.0.4, une liste dans la
 * configuration : reprise par importLegacy()). Une clé finie y reste KEEP_DAYS jours, pour que le PC apprenne pourquoi
 * il est refusé. Chaque changement se fait par une écriture conditionnelle (UPDATE ... WHERE <valeur lue>) : deux
 * demandes simultanées ne peuvent pas prendre la même place, la seconde repart d'une lecture fraîche.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionAgenttoken {

    /** Contexte des listes rangées dans la configuration GLPI (readList() / writeList()). */
    const CONTEXT = 'plugin:printgestion';
    /** Liste des clés jusqu'à la 1.0.4 : reprise dans la table, puis supprimée. */
    const KEY     = 'agent_pull_tokens';

    const TABLE = 'glpi_plugin_printgestion_installkeys';

    /** Durée de vie d'une clé : sept jours, le temps de faire passer le fichier au client et qu'il le lance. */
    const TTL = 7 * DAY_TIMESTAMP;

    /** Récupérations de l'installeur, au plus, pour un même fichier : assez pour des téléchargements coupés. */
    const PULL_MAX = 10;

    /**
     * Enregistrement du script de sonde et compte rendu encore acceptés après la fin, sur le PC qui a réservé le lot :
     * une installation commencée à temps se termine.
     */
    const GRACE = 2 * HOUR_TIMESTAMP;

    /** Une clé finie est gardée ce temps-là : le fichier relancé trop tard reçoit « expiré », pas « inconnu ». */
    const KEEP_DAYS = 90;

    /**
     * Les usages, jamais interchangeables : une clé de rapport ne télécharge rien, une clé de téléchargement ne
     * déclare rien. Le fichier unique emporte une clé de récupération, une de compte rendu et une d'enregistrement.
     */
    const USAGE_PULL   = 'pull';
    const USAGE_REPORT = 'report';
    /** Suivi de la découverte, le temps d'une installation : plusieurs lectures, et rien d'autre. */
    const USAGE_PROGRESS = 'progress';
    /**
     * Enregistrement du script de sonde (1.0.3) : échangée une fois contre la clé propre à la sonde
     * (PluginPrintgestionProbekey). Elle ne télécharge rien et ne déclare rien d'autre.
     */
    const USAGE_ENROLL = 'enroll';
    /**
     * Durée de vie de la clé de suivi : le temps d'une découverte, pas celui d'une journée. Un quart d'heure, soit
     * plus que la surveillance elle-même (dix minutes) : une clé qui expire avant la fin de la surveillance fait
     * échouer les derniers appels, ceux-là mêmes qui rapportent enfin quelque chose.
     */
    const PROGRESS_TTL = 900;

    /** Longueur d'une clé en caractères hexadécimaux (24 octets tirés au hasard). */
    const LENGTH = 48;

    /** État d'une clé : les mots de la réponse « PGCLE … », que les fichiers uniques connaissent. */
    const STATE_OK        = 'OK';
    const STATE_EXPIRED   = 'EXPIREE';
    const STATE_USED      = 'UTILISEE';
    const STATE_EXHAUSTED = 'EPUISEE';
    const STATE_OTHER     = 'AUTRE';
    const STATE_CANCELLED = 'ANNULEE';
    const STATE_OUTDATED  = 'REFAIRE';
    const STATE_UNKNOWN   = 'INCONNUE';

    /**
     * Taille visée pour une liste rangée dans la configuration, une fois encodée (octets) : marge sous les 65 535 du
     * champ TEXT de glpi_configs.value. Au-delà, les plus anciennes entrées sont oubliées.
     */
    const MAX_VALUE_BYTES = 60000;

    /** Taille du champ glpi_configs.value (TEXT) : une valeur plus longue serait coupée, donc illisible. */
    const FIELD_BYTES = 65535;

    /** Nombre de tentatives d'écriture avant d'abandonner : une perte de pari se rejoue, elle ne se subit pas. */
    const WRITE_TRIES = 3;

    // ── Adresses des pages sans session (routes déclarées dans plugin_printgestion_boot()) ─────────────────────

    private static function pageURL(string $page, string $token): string {
        // getServerUrl() rend l'URL terminée par « / » (propriété SERVER de l'agent) : une seule barre ici.
        return rtrim(PluginPrintgestionAgentdeploy::getServerUrl()['url'], '/')
            . '/plugins/printgestion/front/' . $page . '?t=' . rawurlencode($token);
    }

    /**
     * URL de récupération ; l'appelant y ajoute « &pc= ». $asset : le fichier voulu parmi ceux que la clé ouvre ;
     * inutile quand elle n'en ouvre qu'un.
     */
    public static function getPullURL(string $token, string $asset = ''): string {
        return self::pageURL('agentpull.php', $token) . ($asset !== '' ? '&a=' . rawurlencode($asset) : '');
    }

    /** Adresse de vérification à l'ouverture du fichier ; l'appelant ajoute « &pc= ». Ne consomme rien. */
    public static function getCheckURL(string $pull, string $asset, string $version): string {
        return self::pageURL('agentpull.php', $pull) . '&q=1&a=' . rawurlencode($asset) . '&v=' . rawurlencode($version);
    }

    /** URL du compte rendu d'installation ; l'appelant y ajoute « &maj= » et « &pc= ». */
    public static function getReportURL(string $token): string {
        return self::pageURL('agentreport.php', $token);
    }

    /** Adresse du suivi de la découverte, donnée au PC dans la réponse au compte rendu. */
    public static function getProgressURL(string $token): string {
        return self::pageURL('agentprogress.php', $token);
    }

    // ── Création ──────────────────────────────────────────────────────────────

    /**
     * Clés d'un fichier unique téléchargé dans GLPI (un lot : récupération, compte rendu, enregistrement), en clair —
     * la seule fois où elles existent en clair, le temps d'être écrites dans le fichier.
     *
     * @param array $installers Retours de PluginPrintgestionAgentdeploy::getCachedInstaller(true), par clé de fichier
     *                          officiel : version et empreinte de chacun, et rien d'autre
     *
     * @return ?array ['pull', 'report', 'enroll' (clés en clair), 'expires' (epoch)], null si le lot n'est pas écrit
     */
    public static function createBundle(int $entities_id, string $tag, string $platform, array $installers): ?array {
        $promised = self::describeInstallers($installers);
        if ($promised === null) {
            return null;
        }
        // La ligne qui recevra le compte rendu est créée maintenant, pendant qu'une session est ouverte : le PC, lui,
        // rendra compte sans session et ne doit emprunter que l'écriture directe.
        PluginPrintgestionAgentreport::ensureStore();
        $keys    = [self::USAGE_PULL => self::newToken(), self::USAGE_REPORT => self::newToken(), self::USAGE_ENROLL => self::newToken()];
        $expires = time() + self::TTL;
        $written = self::writeBundle('F' . bin2hex(random_bytes(12)), $entities_id, $expires, [
            ['token' => $keys[self::USAGE_PULL], 'usage' => self::USAGE_PULL, 'platform' => $platform, 'max_uses' => self::PULL_MAX, 'data' => ['tag' => $tag] + $promised],
            ['token' => $keys[self::USAGE_REPORT], 'usage' => self::USAGE_REPORT, 'platform' => $platform, 'data' => ['tag' => $tag]],
            ['token' => $keys[self::USAGE_ENROLL], 'usage' => self::USAGE_ENROLL, 'platform' => $platform, 'data' => []],
        ]);
        return $written ? $keys + ['expires' => $expires] : null;
    }

    /** Ce qu'une clé de récupération promet : version et empreinte de chaque fichier officiel. Null s'il n'y en a pas. */
    private static function describeInstallers(array $installers): ?array {
        $assets = [];
        foreach ($installers as $asset => $installer) {
            $assets[(string) $asset] = [
                'version' => (string) ($installer['version'] ?? ''),
                'sha256'  => (string) ($installer['sha256'] ?? ''),
            ];
        }
        return $assets === [] ? null : ['assets' => $assets, 'version' => (string) reset($assets)['version']];
    }

    /** Clé de récupération isolée : une seule récupération. Les fichiers uniques prennent un lot (createBundle()). */
    public static function create(int $entities_id, array $installers): ?string {
        $promised = self::describeInstallers($installers);
        return $promised === null ? null : self::add($entities_id, self::USAGE_PULL, $promised);
    }

    /**
     * Clé de compte rendu : elle n'ouvre rien, elle permet seulement au fichier de dire à GLPI, une fois son travail
     * fini, ce qu'il a fait du PC.
     *
     * Sans elle, l'écran de la sonde affiche un réglage souhaité et personne ne sait ce que le PC a réellement reçu.
     */
    public static function createReport(int $entities_id, string $tag, string $platform, bool $purge = false): ?string {
        PluginPrintgestionAgentreport::ensureStore(); // voir createBundle()
        // « purge » : celui qui génère un fichier de retrait a le droit de supprimer une sonde. C'est lui qui décide,
        // ici, pendant que sa session est ouverte ; le PC ne fait que cocher une case que ce droit a rendue possible.
        return self::add($entities_id, self::USAGE_REPORT, ['tag' => $tag, 'platform' => $platform, 'purge' => $purge]);
    }

    /** Clé d'enregistrement du script de sonde, écrite dans la consigne d'une sonde déjà posée ($agents_id). Sept jours. */
    public static function createEnroll(int $entities_id, string $platform, int $agents_id = 0, bool $now = false): ?string {
        // « now » : la consigne « Poser le script de sonde et mettre à jour » — la mise à jour part au premier passage.
        return self::add($entities_id, self::USAGE_ENROLL, ['platform' => $platform, 'agents_id' => $agents_id, 'now' => $now]);
    }

    /**
     * Clé de suivi : elle ne sait dire qu'une chose, combien d'imprimantes la découverte a trouvées et leurs noms.
     *
     * Elle se lit plusieurs fois — la fenêtre d'installation interroge toutes les dix secondes — mais un quart
     * d'heure seulement, et pour ce PC-là dans cette entité-là. Elle n'ouvre rien, ne modifie rien qui ne serait déjà fait
     * par l'écran du raccordement, et disparaît avec l'installation.
     *
     * $ips : les adresses tapées dans la fenêtre. Elles ne servent qu'à reconnaître les imprimantes de ce chantier
     * en scan local — et jamais à écrire quoi que ce soit. $local : le scan est fait par la ToolBox de l'agent,
     * donc rien à attendre d'un raccordement, même s'il en traîne un d'une installation précédente.
     */
    public static function createProgress(int $entities_id, string $computer, string $ips = '', bool $local = false): ?string {
        // Les adresses saisies par le technicien voyagent avec la clé : sans GLPI Inventory, il n'y a pas de
        // raccordement à relire, et c'est à elles qu'on reconnaît les imprimantes de ce chantier.
        // Le mode aussi : il est décidé à l'installation, et ne se devine pas côté serveur. Un poste déjà utilisé
        // en mode piloté garde son raccordement dans GLPI ; le suivi le retrouvait et lisait sa table d'adresses,
        // que personne ne remplit en local — six minutes d'attente pour rien.
        return self::add($entities_id, self::USAGE_PROGRESS, [
            'pc'    => $computer,
            'ips'   => $ips,
            'local' => $local,
        ], self::PROGRESS_TTL);
    }

    public static function newToken(): string {
        return bin2hex(random_bytes(intdiv(self::LENGTH, 2)));
    }

    /** Écrit une clé isolée et la renvoie en clair. Null si elle n'est pas écrite (rien n'est alors promis). */
    private static function add(int $entities_id, string $usage, array $data, int $ttl = self::TTL): ?string {
        $token   = self::newToken();
        $written = self::writeBundle(self::singleBundle(hash('sha256', $token)), $entities_id, time() + $ttl, [
            ['token' => $token, 'usage' => $usage, 'platform' => (string) ($data['platform'] ?? ''), 'data' => $data],
        ]);
        return $written ? $token : null;
    }

    private static function singleBundle(string $hash): string {
        return 'O' . substr($hash, 0, 24);
    }

    /**
     * Écrit les clés d'un lot : toutes ou aucune, un fichier à qui il manque une clé s'installerait à moitié.
     *
     * @param array $keys     clés à écrire : ['token', 'usage', 'platform', 'data', 'max_uses' (1 par défaut)]
     * @param int   $links_id lien de téléchargement qui porte ces clés (PluginPrintgestionInstalllink), 0 sinon
     */
    public static function writeBundle(string $bundle, int $entities_id, int $expires, array $keys, int $links_id = 0): bool {
        global $DB;

        try {
            self::ensureTable();
            foreach ($keys as $key) {
                if (!self::insertRow([
                    'key_hash'        => hash('sha256', $key['token']),
                    'bundle'          => $bundle,
                    'key_usage'       => $key['usage'],
                    'platform'        => $key['platform'],
                    'installlinks_id' => $links_id,
                    'entities_id'     => $entities_id,
                    'max_uses'        => $key['max_uses'] ?? 1,
                    'expires_at'      => $expires,
                    'users_id'        => (int) Session::getLoginUserID(),
                ], $key['data'])) {
                    throw new RuntimeException('ligne non écrite');
                }
            }
            return true;
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('agenttoken', 'Clés d\'un fichier d\'installation non enregistrées.', $e);
        }
        try {
            $DB->delete(self::TABLE, ['bundle' => $bundle]);
        } catch (Throwable $e) {
            // Base injoignable : des clés que personne ne détient, effacées par la purge.
        }
        return false;
    }

    private static function insertRow(array $row, array $data): bool {
        global $DB;

        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > self::FIELD_BYTES) {
            // Coupé par le champ, il serait illisible : la clé ne vaudrait plus rien.
            return false;
        }
        $now = time();
        return (bool) $DB->insert(self::TABLE, $row + [
            'data'          => $json,
            'uses'          => 0,
            'created_at'    => $now,
            'date_creation' => date('Y-m-d H:i:s', $now),
            'date_mod'      => date('Y-m-d H:i:s', $now),
        ]);
    }

    // ── Lecture ───────────────────────────────────────────────────────────────

    /** Une clé plausible ? Seul un refus de clé bien formée mérite une ligne au journal, pas une adresse tronquée. */
    public static function isWellFormed(string $token): bool {
        return preg_match('/^[a-f0-9]{' . self::LENGTH . '}$/D', $token) === 1;
    }

    /**
     * Vérifie une clé sans la consommer : le suivi la relit à chaque appel, et les pages vérifient ce qu'elles vont
     * rendre avant de compter l'utilisation.
     *
     * @return ?array L'entrée, ou null : inconnue, finie, ou faite pour un autre usage.
     */
    public static function peek(string $token, string $usage): ?array {
        $entry = self::find($token, $usage);
        return self::judge($entry, null, time()) === self::STATE_OK ? $entry : null;
    }

    /**
     * La ligne d'une clé, ses données dépliées à côté des colonnes, ou null. Une clé faite pour un autre usage est
     * inconnue : ni servie, ni consommée — ce serait offrir le moyen de brûler celle d'une intervention en cours.
     */
    private static function find(string $token, string $usage): ?array {
        global $DB;

        if (!self::isWellFormed($token)) {
            return null;
        }
        self::ensureTable();
        $criteria = ['FROM' => self::TABLE, 'WHERE' => ['key_hash' => hash('sha256', $token)], 'LIMIT' => 1];
        $row      = $DB->request($criteria)->current();
        if (!is_array($row) && self::importLegacy() > 0) {
            // Plugin mis à jour sans que la reprise soit allée au bout : clé encore dans l'ancienne liste.
            $row = $DB->request($criteria)->current();
        }
        if (!is_array($row) || (string) $row['key_usage'] !== $usage) {
            return null;
        }
        $links_id = (int) $row['installlinks_id'];
        if ($links_id > 0 && !PluginPrintgestionInstalllink::isServed($links_id)) {
            // Les clés d'un lien se calculent avec le lien seul : sans code vérifié, elles n'ouvrent rien.
            return null;
        }
        $data = json_decode((string) $row['data'], true);
        return [
            'id'              => (int) $row['id'],
            'usage'           => $usage,
            'bundle'          => (string) $row['bundle'],
            'installlinks_id' => $links_id,
            'entities_id'     => (int) $row['entities_id'],
            'users_id'        => (int) $row['users_id'],
            'expires'         => (int) $row['expires_at'],
            'created_at'      => (int) $row['created_at'],
            'computer'        => (string) ($row['computer'] ?? ''),
            'uses'            => (int) $row['uses'],
            'max_uses'        => (int) $row['max_uses'],
            'date_served'     => $row['date_served'] ?? null,
            'date_used'       => $row['date_used'] ?? null,
            'date_cancel'     => $row['date_cancel'] ?? null,
            'date_mod'        => $row['date_mod'] ?? null,
        ] + (is_array($data) ? $data : []) + ['platform' => (string) $row['platform'], 'agents_id' => 0, 'purge' => false];
    }

    /**
     * État d'une clé, d'après sa ligne : la règle, sans base ni horloge (testée par la CI). « UTILISEE » n'est dit que
     * d'une installation terminée ; relancé trop de fois sans aller au bout, un fichier est « EPUISEE ».
     *
     * @param ?array  $entry entrée de find(), null si la clé est inconnue
     * @param ?string $pc    PC qui demande ; null : pas encore comparé à celui qui a réservé le lot
     */
    public static function judge(?array $entry, ?string $pc, int $now): string {
        if ($entry === null) {
            return self::STATE_UNKNOWN;
        }
        if (!empty($entry['date_cancel'])) {
            return self::STATE_CANCELLED;
        }
        if (!empty($entry['date_used'])) {
            return self::STATE_USED;
        }
        $grace = $entry['computer'] !== '' && in_array($entry['usage'], [self::USAGE_REPORT, self::USAGE_ENROLL], true) ? self::GRACE : 0;
        if ($entry['expires'] + $grace <= $now) {
            return self::STATE_EXPIRED;
        }
        if ($entry['uses'] >= $entry['max_uses']) {
            return self::STATE_EXHAUSTED;
        }
        return $pc === null || self::isSamePc($entry['computer'], $pc) ? self::STATE_OK : self::STATE_OTHER;
    }

    /** Le lot est-il libre, ou réservé par ce PC-là ? */
    private static function isSamePc(string $reserved, string $pc): bool {
        return $reserved === '' || PluginPrintgestionProbekey::pcKey($reserved) === PluginPrintgestionProbekey::pcKey($pc);
    }

    /**
     * Réponse à la vérification faite à l'ouverture du fichier unique : une ligne « PGCLE … », sans rien consommer ni
     * réserver, et sans nom de PC ni d'entité.
     */
    public static function status(string $pull, string $pc, string $asset, string $version): string {
        $entry = self::find($pull, self::USAGE_PULL);
        $state = self::judge($entry, $pc, time());
        if ($state === self::STATE_OK && self::isOutdated($entry, $asset, $version)) {
            $state = self::STATE_OUTDATED;
        }
        return self::statusLine($state, $entry);
    }

    /** La ligne d'un état : « EXPIREE » porte la fin de la clé, « UTILISEE » la date de l'installation. */
    public static function statusLine(string $state, ?array $entry): string {
        $date = match ($state) {
            self::STATE_EXPIRED => (int) $entry['expires'],
            self::STATE_USED    => (int) strtotime((string) $entry['date_used']),
            default             => 0,
        };
        return 'PGCLE ' . $state . ($date > 0 ? ' ' . self::localDate($date) : '');
    }

    /**
     * Date (jj/mm/aaaa hh:mm) que lit celui qui tient le fichier : la même, écrite dans le fichier pendant une session ou
     * rendue par une page sans session. Donc dans le fuseau de GLPI, sinon celui du serveur, jamais celui de l'utilisateur
     * connecté (GLPI le pose sur toute la session quand la gestion des fuseaux est activée).
     */
    public static function localDate(int $time): string {
        global $CFG_GLPI;

        // « 0 » : aucun fuseau choisi, GLPI garde celui du serveur (SetDbSessionVars).
        $chosen = static fn($zone): bool => is_string($zone) && !in_array(strtolower($zone), ['', '0', 'null'], true);
        $server = $chosen($_SESSION['glpitimezone'] ?? null) ? ((string) ini_get('date.timezone') ?: 'UTC') : date_default_timezone_get();
        foreach (array_filter([$CFG_GLPI['timezone'] ?? null, $server], $chosen) as $zone) {
            try {
                return (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone($zone))->format('d/m/Y H:i');
            } catch (Throwable $e) {
                // Fuseau inconnu de PHP : le suivant.
            }
        }
        return date('d/m/Y H:i', $time);
    }

    /**
     * Un fichier dont la clé est bonne, mais qui n'installerait plus ce qu'il faut : TAG de l'entité changé, entité
     * disparue, déploiement bloqué, version d'agent changée. $version : celle écrite dans le fichier ('' : inconnue).
     */
    public static function isOutdated(array $entry, string $asset, string $version = ''): bool {
        $asset  = self::resolveAsset($entry, $asset);
        $entity = new Entity();
        if ($asset === null || !$entity->getFromDB((int) $entry['entities_id'])) {
            return true;
        }
        $tag = trim((string) ($entity->fields['tag'] ?? ''));
        if ($tag === '' || strcasecmp((string) ($entry['tag'] ?? $tag), $tag) !== 0) { // GLPI ne distingue pas la casse
            return true;
        }
        // Une clé de la 1.0.4 ne connaît ni son TAG ni son système : le TAG de l'entité est le sien, sauf si une sonde en est
        // partie depuis avec lui et que l'entité en a reçu un autre, ou si elle a été renommée et qu'une autre entité porte
        // maintenant l'ancien : ce fichier installerait la sonde chez cet autre client.
        if (!isset($entry['tag']) && (PluginPrintgestionProbemove::hasLeftSince((int) $entry['entities_id'], (int) $entry['created_at'], $tag)
            || PluginPrintgestionTagrename::isTakenSince((int) $entry['entities_id'], (int) $entry['created_at']))) {
            return true;
        }
        if ($entry['platform'] !== '' && PluginPrintgestionAgentdeploy::getPackageBlockers($entity, $entry['platform']) !== []) {
            return true;
        }
        $installer = PluginPrintgestionAgentdeploy::getCachedInstaller(false, $asset);
        return $installer === null || !self::isPromised($entry, $asset, $installer)
            || ($version !== '' && $version !== (string) $installer['version']);
    }

    /**
     * Le fichier officiel demandé, s'il est dans la liste que cette clé ouvre : une clé Windows ne sert pas le paquet
     * macOS. Quand elle n'en ouvre qu'un, l'URL n'a pas à le nommer.
     */
    public static function resolveAsset(array $entry, string $asset): ?string {
        $assets = is_array($entry['assets'] ?? null) ? $entry['assets'] : [];
        if ($asset === '' && count($assets) === 1) {
            return (string) array_key_first($assets);
        }
        return is_array($assets[$asset] ?? null) ? $asset : null;
    }

    /**
     * L'installeur servi est-il celui que la clé nommait ? S'il a changé, le fichier unique ne saurait pas quoi vérifier.
     * Les clés d'un lien ne nomment aucune version : le fichier est fabriqué au téléchargement, avec celle du moment.
     */
    public static function isPromised(array $entry, string $asset, array $installer): bool {
        $promised = $entry['assets'][$asset];
        return (string) $promised['version'] === ''
            || ((string) $promised['version'] === (string) $installer['version']
                && hash_equals((string) $promised['sha256'], (string) $installer['sha256']));
    }

    /**
     * Fichiers d'installation encore utilisables, pour l'affichage (une entité, ou toutes avec 0) : un par lot, liens de
     * téléchargement compris. Les autres clés ne sont pas comptées : elles n'ouvrent rien, les montrer ferait du bruit.
     */
    public static function countActive(int $entities_id = 0): int {
        global $DB;

        self::ensureTable();
        $bundles = [];
        foreach ($DB->request([
            'SELECT' => ['bundle', 'uses', 'max_uses'],
            'FROM'   => self::TABLE,
            'WHERE'  => ['key_usage' => self::USAGE_PULL, 'expires_at' => ['>', time()], 'date_used' => null, 'date_cancel' => null]
                + ($entities_id === 0 ? [] : ['entities_id' => $entities_id]),
        ]) as $row) {
            if ((int) $row['uses'] < (int) $row['max_uses']) {
                $bundles[(string) $row['bundle']] = true;
            }
        }
        return count($bundles);
    }

    // ── Utilisation ───────────────────────────────────────────────────────────

    /**
     * Réserve le lot pour ce PC : le premier arrivé le prend, dans une seule écriture, et la relecture dit si c'est lui.
     * Sans nom de PC (fichier de la 1.0.4), rien n'est réservé ; un lot déjà réservé lui est refusé.
     */
    public static function reserve(array $entry, string $pc): bool {
        global $DB;

        $pc = PluginPrintgestionProbekey::normalizeComputer($pc);
        if ($pc !== '' && $entry['computer'] === '') {
            $DB->update(self::TABLE, ['computer' => $pc, 'date_mod' => date('Y-m-d H:i:s')], ['bundle' => $entry['bundle'], 'computer' => null]);
        }
        $row = $DB->request(['SELECT' => ['computer'], 'FROM' => self::TABLE, 'WHERE' => ['id' => $entry['id']], 'LIMIT' => 1])->current();
        return is_array($row) && self::isSamePc((string) ($row['computer'] ?? ''), $pc);
    }

    /**
     * Vérifie une clé et compte son utilisation dans le même geste, que la suite réussisse ou non.
     *
     * Compter avant de servir, et non après : une clé qui ne se compte qu'une fois le fichier entièrement envoyé se
     * rejoue sans fin en coupant la connexion. Un téléchargement coupé se refait sur le même PC, PULL_MAX fois au plus.
     * Le compte rendu, lui, ferme le lot : l'installation est faite.
     *
     * @param string $usage L'usage exigé : une clé faite pour l'un ne sert jamais pour l'autre.
     * @param string $pc    PC qui demande : il réserve le lot, ou doit être celui qui l'a réservé.
     *
     * @return ?array L'entrée, ou null : inconnue, finie, ou réservée par un autre PC.
     */
    public static function consume(string $token, string $usage = self::USAGE_PULL, string $pc = ''): ?array {
        global $DB;

        for ($try = 0; $try < self::WRITE_TRIES; $try++) {
            $entry = self::find($token, $usage);
            if (self::judge($entry, $pc, time()) !== self::STATE_OK || !self::reserve($entry, $pc)) {
                return null;
            }
            $now = date('Y-m-d H:i:s');
            $DB->update(
                self::TABLE,
                ['uses' => $entry['uses'] + 1, 'date_mod' => $now] + ($usage === self::USAGE_PULL ? ['date_served' => $now] : ['date_used' => $now]),
                ['id' => $entry['id'], 'uses' => $entry['uses'], 'date_used' => null, 'date_cancel' => null]
            );
            if ($DB->getAffectedRows() !== 1) {
                continue; // une autre demande est passée entre la lecture et l'écriture
            }
            if ($usage === self::USAGE_REPORT) {
                self::closeBundle($entry, $pc);
            }
            return $entry;
        }
        // Écriture perdue trois fois : refuser plutôt que servir une clé qu'on n'a pas pu compter.
        PluginPrintgestionLogger::warning('agenttoken', 'Clé valide refusée : utilisation non écrite en base.');
        return null;
    }

    /**
     * Installation faite : plus de récupération ni de compte rendu pour ce lot. La clé d'enregistrement reste ouverte au
     * même PC : elle se ferme d'elle-même (close()), et l'ordre des deux gestes n'est pas garanti.
     */
    private static function closeBundle(array $entry, string $pc): void {
        global $DB;

        $now = date('Y-m-d H:i:s');
        $DB->update(
            self::TABLE,
            ['date_used' => $now, 'date_mod' => $now],
            ['bundle' => $entry['bundle'], 'key_usage' => [self::USAGE_PULL, self::USAGE_REPORT], 'date_used' => null]
        );
        if ($entry['installlinks_id'] > 0) {
            PluginPrintgestionInstalllink::markInstalled($entry['installlinks_id'], $pc);
        }
    }

    /** Clé d'enregistrement échangée contre celle de la sonde : elle ne servira plus. */
    public static function close(array $entry): void {
        global $DB;

        $now = date('Y-m-d H:i:s');
        $DB->update(self::TABLE, ['uses' => $entry['uses'] + 1, 'date_used' => $now, 'date_mod' => $now], ['id' => $entry['id']]);
    }

    /** Annule toutes les clés d'un lien de téléchargement, fichiers déjà rendus compris. */
    public static function cancelLink(int $links_id): void {
        global $DB;

        $now = date('Y-m-d H:i:s');
        $DB->update(self::TABLE, ['date_cancel' => $now, 'date_mod' => $now], ['installlinks_id' => $links_id, 'date_cancel' => null]);
    }

    // ── Table : création, reprise des clés de la 1.0.4, purge ─────────────────

    /** Table créée à la première utilisation si « Mettre à jour » n'est pas encore passé, clés de la 1.0.4 reprises. */
    private static function ensureTable(): void {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            PluginPrintgestionSchema::createIfMissing(self::TABLE);
            self::importLegacy();
        }
    }

    /**
     * Reprend dans la table les clés de la 1.0.4 encore valables (un fichier déjà donné continue de marcher, une fois),
     * puis supprime l'ancienne liste si tout est écrit. Rejouable : une clé déjà reprise n'est jamais réécrite, donc une
     * clé servie entre-temps ne redevient pas bonne.
     *
     * @return int clés reprises
     */
    public static function importLegacy(): int {
        global $DB;

        $state = self::readList(self::KEY);
        if ($state['raw'] === null) {
            return 0;
        }
        $imported = 0;
        $complete = true;
        $known    = ['hash' => true, 'usage' => true, 'entities_id' => true, 'users_id' => true, 'expires' => true, 'created_at' => true];
        foreach ($state['list'] as $entry) {
            if (!is_array($entry) || empty($entry['hash']) || (int) ($entry['expires'] ?? 0) <= time()) {
                continue;
            }
            $hash = (string) $entry['hash'];
            try {
                if (countElementsInTable(self::TABLE, ['key_hash' => $hash]) > 0) {
                    continue;
                }
                $written = self::insertRow([
                    'key_hash'    => $hash,
                    'bundle'      => self::singleBundle($hash),
                    // Les toutes premières clés ne nommaient pas leur usage : elles servaient à la récupération.
                    'key_usage'   => (string) ($entry['usage'] ?? self::USAGE_PULL),
                    'platform'    => (string) ($entry['platform'] ?? ''),
                    'entities_id' => (int) ($entry['entities_id'] ?? 0),
                    'max_uses'    => 1,
                    'expires_at'  => (int) $entry['expires'],
                    'created_at'  => (int) ($entry['created_at'] ?? 0),
                    'users_id'    => (int) ($entry['users_id'] ?? 0),
                ], array_diff_key($entry, $known));
                $imported += $written ? 1 : 0;
                $complete  = $complete && $written;
            } catch (Throwable $e) {
                // Reprise simultanée (empreinte unique) ou base en défaut : l'ancienne liste reste, la suivante finira.
                $complete = false;
            }
        }
        if ($complete) {
            Config::deleteConfigurationValues(self::CONTEXT, [self::KEY]);
        }
        return $imported;
    }

    /** Efface les clés finies depuis KEEP_DAYS jours, par paquets (tâche quotidienne du plugin). */
    public static function purge(): int {
        return PluginPrintgestionPurge::deleteInBatches(self::TABLE, ['expires_at' => ['<', time() - self::KEEP_DAYS * DAY_TIMESTAMP]], 'agenttoken');
    }

    // ── Listes courtes rangées dans la configuration (comptes rendus, clés de sonde refusées) ──────────────────

    /**
     * Borne une liste avant écriture : au plus $max entrées et MAX_VALUE_BYTES une fois encodée (JSON puis base64).
     * Les plus anciennes (en tête) partent d'abord ; l'ordre des autres est gardé. Sans base : testée par la CI.
     *
     * @return array ['list' => entrées gardées, 'dropped' => entrées oubliées, plus ancienne en premier]
     */
    public static function fitList(array $list, int $max, int $max_bytes = self::MAX_VALUE_BYTES): array {
        $list    = array_values($list);
        $dropped = [];
        if ($max >= 0 && count($list) > $max) {
            $dropped = array_slice($list, 0, count($list) - $max);
            $list    = array_slice($list, count($list) - $max);
        }
        // Taille du JSON de la liste : « [ » + entrées séparées par « , » + « ] », chaque entrée encodée à part
        // comme json_encode() le fait dans la liste.
        $sizes = [];
        foreach ($list as $i => $entry) {
            $json      = json_encode($entry);
            $sizes[$i] = $json === false ? 0 : strlen($json);
        }
        $count = count($list);
        $json  = 2 + array_sum($sizes) + max(0, $count - 1);
        $first = 0;
        while ($first < $count && self::base64Length($json) > $max_bytes) {
            $json -= $sizes[$first] + ($count - $first > 1 ? 1 : 0);
            $dropped[] = $list[$first];
            $first++;
        }
        return ['list' => array_slice($list, $first), 'dropped' => $dropped];
    }

    /** Taille d'une liste une fois encodée comme writeList() l'écrit (octets). */
    public static function encodedSize(array $list): int {
        $json = json_encode(array_values($list));
        return $json === false ? 0 : self::base64Length(strlen($json));
    }

    /** Longueur base64 de $bytes octets. */
    private static function base64Length(int $bytes): int {
        return 4 * (int) ceil($bytes / 3);
    }

    /**
     * Lecture d'une liste rangée dans la configuration du plugin, et écriture avec pari sur l'ancienne valeur.
     * Partagé par les comptes rendus d'installation (PluginPrintgestionAgentreport) et les clés de sonde refusées
     * (PluginPrintgestionProbekey) : deux copies de ce code auraient fini par diverger sur le détail qui compte — le pari.
     *
     * @return array ['raw' => ?string (null : la ligne n'existe pas encore), 'list' => array]
     */
    public static function readList(string $key): array {
        $values = Config::getConfigurationValues(self::CONTEXT, [$key]);
        if (!array_key_exists($key, $values)) {
            return ['raw' => null, 'list' => []];
        }
        $raw  = (string) $values[$key];
        $list = json_decode((string) base64_decode($raw, true), true);
        return ['raw' => $raw, 'list' => is_array($list) ? $list : []];
    }

    /**
     * Écrit la liste, mais seulement si personne ne l'a touchée depuis la lecture.
     *
     * En base64, et non en JSON lisible : la valeur passe par Config::add()/update(), donc par CommonDBTM, puis par
     * une écriture directe au tour suivant. Un guillemet échappé par l'un et pas par l'autre rendrait la liste
     * illisible — et la panne serait silencieuse. Sur un alphabet de 64 caractères, aucune des deux écritures n'a
     * rien à échapper.
     */
    public static function writeList(string $key, array $state, array $list): bool {
        global $DB;

        $json = json_encode(array_values($list));
        if ($json === false) {
            return false;
        }
        $raw = base64_encode($json);
        if (strlen($raw) > self::FIELD_BYTES) {
            // Le champ couperait la valeur : liste illisible ensuite, toutes les clés perdues. Les appelants bornent
            // la liste (fitList()) ; ceci ne devrait jamais arriver.
            PluginPrintgestionLogger::error('agenttoken', sprintf('Liste « %1$s » non écrite : %2$d octets, plus que les %3$d du champ.', $key, strlen($raw), self::FIELD_BYTES));
            return false;
        }
        if ($state['raw'] === null) {
            // Première écriture : la ligne n'existe pas encore. Config la crée, ou la met à jour si un autre
            // l'a créée entre-temps — le tour suivant de la boucle appelante repartira alors d'une lecture fraîche.
            Config::setConfigurationValues(self::CONTEXT, [$key => $raw]);
            return self::readList($key)['raw'] === $raw;
        }
        $DB->update(
            Config::getTable(),
            ['value' => $raw],
            ['context' => self::CONTEXT, 'name' => $key, 'value' => $state['raw']]
        );
        return $DB->getAffectedRows() === 1;
    }
}
