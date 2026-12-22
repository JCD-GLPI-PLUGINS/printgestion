<?php
/**
 * Fichiers uniques d'installation (1.0.5), sans GLPI ni base : les trois fichiers sont fabriqués pour de vrai (double
 * des clés, installeurs fictifs), puis
 *   - leur contenu : clés du lot ou du lien, date de fin, nom du PC joint à la vérification et à la récupération, nom
 *     court du client et adresses données d'avance dans le fichier d'un lien, textes à jour ;
 *   - leur syntaxe : « sh -n » pour Linux et macOS, l'analyseur de PowerShell pour Windows ;
 *   - la vérification à l'ouverture, exécutée contre un petit serveur local : une réponse « PGCLE … » par cas, puis
 *     tout ce qui n'en est pas une (page de connexion, 404, serveur muet ou éteint). Rien n'est jamais installé : les
 *     fichiers sont coupés à la première question ;
 *   - la fenêtre de Windows, transparente et refermée aussitôt (PowerShell de Windows seulement) ;
 *   - le nom du poste, identique partout : sans la commande hostname, avec « & » ou « / » dans un nom de Mac.
 * Sans sh ou sans PowerShell sur la machine, la partie correspondante est sautée et le dit.
 *
 * Usage : php test_fichiers.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
$TMP = sys_get_temp_dir() . '/pgfichiers-' . bin2hex(random_bytes(4));
mkdir($TMP . '/printgestion/agent', 0700, true);
$TMP = str_replace('\\', '/', (string) realpath($TMP));

define('GLPI_ROOT', __DIR__);
define('GLPI_VERSION', '12.0.1');
define('GLPI_PLUGIN_DOC_DIR', $TMP);
define('MINUTE_TIMESTAMP', 60);
define('HOUR_TIMESTAMP', 3600);
define('DAY_TIMESTAMP', 86400);
$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
define('PLUGIN_PRINTGESTION_DIR', dirname((string) realpath($inc)));

function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
function countElementsInTable($table, $where = []) { return 1; }
class CommonGLPI {}
class CommonDBTM extends CommonGLPI {
    public array $fields = [];
    public static function getTable($classname = null) { return 'glpi_entities'; }
    public function getID() { return $this->fields['id']; }
}
class Entity extends CommonDBTM {}
class Agent extends CommonDBTM { const DEFAULT_PORT = 62354; }
class Config { static function getConfigurationValues($context, array $names = []) { return ['auth_required' => 'none']; } }
class PluginPrintgestionConfig {
    public array $fields = ['agent_version' => '1.20', 'agent_update_default' => 1];
    static function getInstance(): self { static $config = null; return $config ??= new self(); }
}
class PluginPrintgestionLogger { static function __callStatic($name, $arguments) {} }
class PluginPrintgestionCollectsetup {
    public static bool $available = true;
    static function isAvailable(): bool { return self::$available; }
}
/** Double des clés, conforme à l'interface de PluginPrintgestionAgenttoken : adresses sur le serveur de ce test. */
class PluginPrintgestionAgenttoken {
    public static string $base  = 'https://glpi.example.org';
    public static ?array $next  = null;
    public static array $calls  = [];
    static function createBundle(int $entities_id, string $tag, string $platform, array $installers): ?array {
        self::$calls[] = [$entities_id, $tag, $platform, array_keys($installers)];
        return self::$next;
    }
    static function getCheckURL(string $pull, string $asset, string $version): string {
        return self::$base . '/plugins/printgestion/front/agentpull.php?t=' . $pull . '&q=1&a=' . $asset . '&v=' . $version;
    }
    static function getPullURL(string $token, string $asset = ''): string {
        return self::$base . '/plugins/printgestion/front/agentpull.php?t=' . $token . ($asset !== '' ? '&a=' . $asset : '');
    }
    static function localDate(int $time): string { return date('d/m/Y H:i', $time); }
    static function getReportURL(string $token): string { return self::$base . '/plugins/printgestion/front/agentreport.php?t=' . $token; }
}
foreach (['agentdeploy', 'agentsetting', 'collectfrequency', 'raccordement', 'probekey', 'probeinstall'] as $name) {
    require $inc . '/' . $name . '.class.php';
}
// Une règle « Entity from TAG » active, et rien avant elle.
$DB = new class {
    public function request(array $criteria): array {
        return $criteria['FROM'] === 'glpi_rules AS r' ? [['id' => 1, 'name' => 'TAG', 'ranking' => 1, 'is_active' => 1]] : [];
    }
};
$CFG_GLPI = ['url_base' => 'https://glpi.example.org'];

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$D = 'PluginPrintgestionAgentdeploy';
$T = 'PluginPrintgestionAgenttoken';

// ── Programmes : lancés ensemble, lus ensuite (sortie dans un fichier : aucun tube à vider) ──────────────────────
$start = static function (array $command, string $out) {
    $pipes   = [];
    $process = @proc_open($command, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']], $pipes);
    return is_resource($process) ? $process : null;
};
$wait = static function ($process): int {
    while (($status = proc_get_status($process))['running']) {
        usleep(20000);
    }
    proc_close($process);
    return (int) $status['exitcode'];
};
$has = static fn(array $command): bool => ($p = $start($command, $TMP . '/essai.txt')) !== null && $wait($p) === 0;
$sh  = $has(['sh', '-c', 'command -v curl']);
$ps  = null;
foreach (['powershell.exe', 'pwsh'] as $name) {
    $ps ??= $has([$name, '-NoProfile', '-Command', 'exit 0']) ? $name : null;
}

// ── Les trois fichiers ───────────────────────────────────────────────────────────────────────────────────────────
foreach ($D::getAssets('1.20') as $spec) {
    $content = $spec['magic'] . ' installeur fictif';
    file_put_contents($D::getCacheDir() . '/' . $spec['file'], $content);
    file_put_contents($D::getCacheDir() . '/' . $spec['meta'], json_encode(['version' => '1.20', 'file' => $spec['file'], 'size' => strlen($content), 'sha256' => hash('sha256', $content)]));
}
$entity         = new Entity();
$entity->fields = ['id' => 5, 'name' => 'CABINETDEMO d\'Exemple & Fils', 'completename' => 'Racine interne > Agence > CABINETDEMO d\'Exemple & Fils', 'tag' => 'CABINETDEMO'];
$build = static fn(string $os, ?array $link = null): array => $D::{['windows' => 'buildWindowsSingleFile', 'linux' => 'buildLinuxSingleFile', 'macos' => 'buildMacosSingleFile'][$os]}($entity, $link);
$keys  = static fn(string $seed, int $expires): array => [
    'pull' => substr(hash('sha256', "pull $seed"), 0, 48), 'report' => substr(hash('sha256', "report $seed"), 0, 48),
    'enroll' => substr(hash('sha256', "enroll $seed"), 0, 48), 'expires' => $expires,
];
/** Partie PowerShell d'un .bat, celle que son lanceur écrit à part. */
$powershell = static fn(string $bat): string => substr($bat, (int) strpos($bat, "\r\n" . $D::SINGLE_FILE_MARKER) + 2);

$fin    = time() + 3 * DAY_TIMESTAMP;
$assets = ['windows' => ['windows'], 'linux' => ['linux'], 'macos' => ['macos-arm64', 'macos-x86_64']];
$pc     = ['windows' => '\' + $Pc', 'linux' => '\'"$PG_PC"', 'macos' => '\'"$PG_PC"'];
$files  = [];
foreach ($assets as $os => $list) {
    $T::$next  = $keys('glpi', $fin);
    $T::$calls = [];
    $r = $files["$os-glpi"] = $build($os);
    $check("$os : un lot de clés pour l'entité, son TAG, le système et ses installeurs", $T::$calls, [[5, 'CABINETDEMO', $os, $list]]);
    $check("$os : fin rendue, celle du lot", [$r['ok'], $r['errors'], $r['tag'], $r['version'], $r['expires']], [true, [], 'CABINETDEMO', '1.20', date('Y-m-d H:i:s', $fin)]);
    $c = $r['content'];
    $check("$os : les trois clés du lot dans le fichier", array_map(static fn(string $k): bool => str_contains($c, $T::$next[$k]), ['pull', 'report', 'enroll']), [true, true, true]);
    foreach ($list as $asset) {
        $check("$os, $asset : nom du PC joint à la vérification et à la récupération", [
            substr_count($c, $T::getCheckURL($T::$next['pull'], $asset, '1.20') . $pc[$os]), substr_count($c, $T::getPullURL($T::$next['pull'], $asset) . $pc[$os]),
        ], [1, 1]);
    }
    $check("$os : « valable jusqu'au …, pour un seul PC », plus aucun « une seule utilisation » ni « régénérer »", [
        str_contains($c, date('d/m/Y H:i', $fin) . ', pour un seul PC'), preg_match('/une seule utilisation|régénérer|refaire ce fichier/u', $c),
    ], [true, 0]);

    $T::$calls = [];
    $r = $files["$os-lien"] = $build($os, $keys('lien', $fin) + ['ips' => "10.0.0.1-5\n10.0.1.0/24"]);
    $c = $r['content'];
    $check("$os, lien : ses clés, sans en créer d'autres", [$r['ok'], $T::$calls, str_contains($c, $keys('lien', $fin)['pull']), $r['expires']], [true, [], true, date('Y-m-d H:i:s', $fin)]);
    $check("$os, lien : nom court du client, jamais l'arborescence", [str_contains($c, 'CABINETDEMO d'), str_contains($c, 'Racine interne'), str_contains($c, 'Agence')], [true, false, false]);
    $check("$os, lien : adresses données d'avance, en une ligne", [str_contains($c, '10.0.0.1-5, 10.0.1.0/24'), str_contains($c, 'les adresses prévues sont prises')], [true, true]);

    // Serveur sans GLPI Inventory, mise à jour laissée au choix : d'autres lignes de la fenêtre et des questions.
    PluginPrintgestionCollectsetup::$available = false;
    PluginPrintgestionConfig::getInstance()->fields['agent_update_default'] = 0;
    $files["$os-local"] = $build($os, $keys('local', $fin) + ['ips' => '10.0.0.1']);
    PluginPrintgestionCollectsetup::$available = true;
    PluginPrintgestionConfig::getInstance()->fields['agent_update_default'] = 1;

    $T::$next = null;
    $r = $build($os);
    $check("$os : clés non écrites, aucun fichier", [$r['ok'], count($r['errors']), isset($r['content'])], [false, 1, false]);
}
// Nom d'entité écrit pour sortir des guillemets : toujours une valeur littérale, jamais une commande.
$plain = $entity->fields;
$name  = "L’Atelier' ; touch PIEGE ; '$(touch PIEGE) `touch PIEGE` \"; touch PIEGE; \" \\' @PC@ \${PIEGE} %PIEGE%\ntouch PIEGE";
$entity->fields = ['name' => $name, 'completename' => $name] + $plain;
$quoted = static fn(string $how, string $value): string => substr((new ReflectionMethod($D, $how))->invoke(null, $value), 1, -1);
$html   = htmlspecialchars($name, ENT_NOQUOTES, 'UTF-8');
foreach (['windows', 'linux', 'macos'] as $os) {
    $c = $files["$os-piege"] = $build($os, $keys('piege', $fin) + ['ips' => '10.0.0.1']);
    // Chaque écriture sûre du nom retirée (sh, PowerShell, JSON du Mac), il ne doit rien rester de lui.
    $left = str_replace([$quoted('shQuote', $name), $quoted('shQuote', $html), $quoted('psQuote', $name), substr((string) json_encode($name, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1)], '', $c['content']);
    $check("$os : nom d'entité piégé, écrit comme un texte et rien d'autre", [substr_count($c['content'], 'PIEGE') >= 7, str_contains($left, 'PIEGE')], [true, false]);
}
$entity->fields = $plain;
$check('windows : champ des adresses prérempli', str_contains($files['windows-lien']['content'], "\$ips.Text = '10.0.0.1-5, 10.0.1.0/24'"), true);
$check('macos : champ des adresses prérempli', str_contains($files['macos-lien']['content'], '"ips":"10.0.0.1-5, 10.0.1.0/24"'), true);
$check('linux : adresses montrées en texte, prises si le champ reste vide', [
    str_contains($files['linux-lien']['content'], 'Adresses prévues des imprimantes : 10.0.0.1-5'), str_contains($files['linux-lien']['content'], "if [ -z \"\$pg_ips\" ]; then pg_ips='10.0.0.1-5, 10.0.1.0/24'; fi"),
], [true, true]);
$check('windows : la partie lue par cmd est en ASCII', preg_match('/[^\x00-\x7F]/', substr($files['windows-lien']['content'], 0, (int) strpos($files['windows-lien']['content'], "\r\n" . $D::SINGLE_FILE_MARKER))), 0);
$check('windows : la vérification passe avant la fenêtre et avant toute installation', [
    ($at = strpos($files['windows-glpi']['content'], '$refus = Refus (')) !== false,
    $at < strpos($files['windows-glpi']['content'], '$ips = New-Object'), $at < strpos($files['windows-glpi']['content'], 'msiexec.exe'),
], [true, true, true]);
$help = (new ReflectionMethod($D, 'getLaunchHelpHtml'))->invoke(null);
$check('aide « Comment lancer » : 7 jours, plus « un jour »', [str_contains($help, 'vaut 7 jours'), preg_match('/qu&#039;un jour|qu\'un jour/', $help)], [true, 0]);

// ── Vérification à l'ouverture : la réponse de GLPI, et ce que le fichier en fait ────────────────────────────────
$port = (static function (): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $n = (int) substr(strrchr((string) stream_socket_get_name($s, false), ':'), 1); fclose($s); return $n; })();
file_put_contents($TMP . '/serveur.php', <<<'SERVEUR'
<?php
if ($_SERVER['REQUEST_URI'] === '/coupe') { header('Content-Length: 5000000'); echo str_repeat('x', 2097152); exit; }
file_put_contents(__DIR__ . '/requetes.txt', $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND | LOCK_EX);
[$code, $corps] = json_decode(file_get_contents(__DIR__ . '/reponses.json'), true)[$_GET['t'] ?? ''] ?? [404, ''];
if (is_file(__DIR__ . '/lent')) { sleep(4); }
http_response_code($code);
header('Content-Type: text/plain; charset=UTF-8');
if ($code === 302) { header('Location: /index.php?t=' . $corps); $corps = ''; }
echo $corps;
SERVEUR);
$in      = date('d/m/Y H:i', $fin);
$passe   = time() - HOUR_TIMESTAMP;
$dans    = 'Téléchargez-en un nouveau dans GLPI.';
$demande = 'Demandez un nouveau lien à votre technicien.';
$absent  = 'Ce PC ne joint pas GLPI (https://glpi.example.org/), ou GLPI est en maintenance. Vérifiez la connexion, puis relancez le fichier.';
$login   = '<!DOCTYPE html><title>Authentification</title>';
// cas => [code HTTP, corps, phrase du fichier de GLPI, phrase du fichier d'un lien, fin écrite dans le fichier] ; phrase vide : on continue.
$cases   = [
    'bonne'                   => [200, "PGCLE OK\n", '', '', $fin],
    'bonne, PC en avance'     => [200, "PGCLE OK\r\n", '', '', $passe],
    'expiree'                 => [200, "PGCLE EXPIREE 01/12/2026 10:05\n", "Ce fichier a expiré le 01/12/2026 10:05. $dans", "Ce fichier a expiré le 01/12/2026 10:05. $demande", $fin],
    'utilisee'                => [200, "PGCLE UTILISEE 02/12/2026 09:00\n", "Ce fichier a déjà servi le 02/12/2026 09:00 : l'installation a été faite. $dans", "Ce fichier a déjà servi le 02/12/2026 09:00 : l'installation a été faite. $demande", $fin],
    'epuisee'                 => [200, "PGCLE EPUISEE\n", 'Ce fichier a été relancé trop de fois sans aller au bout : refaites-en un depuis GLPI.', "Ce fichier a été relancé trop de fois sans aller au bout. $demande", $fin],
    'autre poste'             => [200, "PGCLE AUTRE\n", "Ce fichier est réservé au premier PC qui l'a lancé. $dans", "Ce fichier est réservé au premier PC qui l'a lancé. $demande", $fin],
    'annulee'                 => [200, "PGCLE ANNULEE\n", "Ce lien a été annulé. $dans", "Ce lien a été annulé. $demande", $fin],
    'refaire'                 => [200, "PGCLE REFAIRE\n", "Ce fichier n'est plus à jour. $dans", 'Ce fichier n\'est plus à jour. Téléchargez-le de nouveau depuis le même lien.', $fin],
    'inconnue'                => [200, "PGCLE INCONNUE\n", "GLPI ne reconnaît pas ce fichier (trop ancien ou supprimé). $dans", "GLPI ne reconnaît pas ce fichier (trop ancien ou supprimé). $demande", $fin],
    'mot sans sa date'        => [200, "PGCLE EXPIREE\n", $absent, $absent, $fin],
    'mot inconnu'             => [200, "PGCLE NOUVEAU\n", $absent, $absent, $fin],
    'page de connexion'       => [200, $login, $absent, $absent, $fin],
    'renvoi vers la connexion' => [302, substr(hash('sha256', 'pull page de connexion'), 0, 48), $absent, $absent, $fin],
    'plugin inactif (404)'    => [404, 'PGCLE EXPIREE 01/12/2026 10:05', $absent, $absent, $fin],
    'vide'                    => [200, '', $absent, $absent, $fin],
    'maintenance, fin passee' => [503, $login, 'Ce fichier a expiré le ' . date('d/m/Y H:i', $passe) . ". $dans", 'Ce fichier a expiré le ' . date('d/m/Y H:i', $passe) . ". $demande", $passe],
    'serveur eteint'          => [0, '', $absent, $absent, $fin],
    'serveur muet'            => [-1, '', $absent, $absent, $fin],
];
// Un serveur qui accepte la connexion et ne répond jamais. Le délai est ramené de vingt secondes à une dans les fichiers essayés.
$mute  = stream_socket_server('tcp://127.0.0.1:0');
$ports = [0 => 1, -1 => (int) substr(strrchr((string) stream_socket_get_name($mute, false), ':'), 1)];
file_put_contents($TMP . '/reponses.json', json_encode(array_combine(array_map(static fn(string $c): string => $keys($c, 0)['pull'], array_keys($cases)), array_map(static fn(array $c): array => [$c[0], $c[1]], array_values($cases)))));
putenv('no_proxy=127.0.0.1');
putenv('NO_PROXY=127.0.0.1');
putenv('COMPUTERNAME=PC DEMO');
$server = $start([PHP_BINARY, '-n', '-S', "127.0.0.1:$port", $TMP . '/serveur.php'], $TMP . '/serveur.txt');
for ($i = 0; $i < 100 && !($socket = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2)); $i++) {
    usleep(50000);
}
$file = static function (string $case, string $os, bool $link) use ($build, $keys, $cases, $T, $port, $ports): string {
    // Serveur éteint : un port où personne n'écoute.
    $T::$base = 'http://127.0.0.1:' . ($ports[$cases[$case][0]] ?? $port);
    $T::$next = $keys($case, $cases[$case][4]);
    $content  = $build($os, $link ? $T::$next + ['ips' => ''] : null)['content'];
    return $cases[$case][0] === -1 ? strtr($content, ['pg_http "$1" 20)' . "\n    pg_rc" => 'pg_http "$1" 1)' . "\n    pg_rc", '.TotalSeconds -gt 20)' => '.TotalSeconds -gt 1)']) : $content;
};

if (!$sh) {
    echo "SAUTÉ Linux et macOS : ni sh ni curl ici.\n";
} else {
    $syntax = [];
    foreach (['linux-glpi', 'linux-lien', 'linux-local', 'macos-glpi', 'macos-lien', 'macos-local'] as $name) {
        file_put_contents("$TMP/$name.sh", $files[$name]['content']);
        $syntax[$name] = $start(['sh', '-n', "$TMP/$name.sh"], "$TMP/$name.txt");
    }
    foreach ($syntax as $name => $process) {
        $check("sh -n : $name", [$wait($process), file_get_contents("$TMP/$name.txt")], [0, '']);
    }
    // Le nom du poste : le même à la vérification, à la récupération, au compte rendu et dans sonde.cfg.
    foreach (['linux' => 'poste', 'macos' => 'Compta & Paie/Accueil'] as $os => $expected) {
        $c = $files["$os-glpi"]['content'];
        preg_match('/^pg_poste\(\) \{\n.*?^\}\n/ms', $c, $function);
        preg_match('/^  pg_nom_cfg=.*\n  printf .*\| sed .*(?= > )/m', $c, $config);
        file_put_contents("$TMP/nom-$os.sh", 'hostname() { return 127; }; uname() { echo poste.example.org; }' . "\n"
            . ($os === 'macos' ? "scutil() { echo '$expected'; }\n" : '') . ($function[0] ?? '') . 'pg_poste; echo' . "\n" . ($config[0] ?? '') . "\n");
        $code = $wait($start(['sh', "$TMP/nom-$os.sh"], "$TMP/nom-$os.txt"));
        $out  = (string) file_get_contents("$TMP/nom-$os.txt");
        $check("$os : nom du poste « $expected », sans hostname, et dans sonde.cfg", [$code, strtok($out, "\n"), str_contains($out, '"computer":"' . $expected . '"')], [0, $expected, true]);
    }
    // Les adresses saisies : une faute est dite et la question reposée, comme sous Windows. Une fois l'installation
    // finie, le fichier a servi : elle ne se corrigerait plus sur place.
    $adresses = [
        '' => '', '192.0.2.20' => '', '192.168.1.0/24, 192.168.1.30-35;10.0.0.1-10.0.0.9' => '', '10.0.0.0/22' => '',
        '300.1.1.1' => '300.1.1.1', '192.168.1.0/16' => '192.168.1.0/16', '192.168.1.35-30' => '192.168.1.35-30',
        '10.0.0.1 bonjour, 10.0.0.01' => 'bonjour, 10.0.0.01', '10.0.0.0/22 10.1.0.0/22' => '+',
    ];
    foreach (['linux', 'macos'] as $os) {
        $c = $files["$os-lien"]['content'];
        preg_match('/^pg_adresses_refus\(\) \{\n.*?^\}\n/ms', $c, $function);
        preg_match('/^  pg_refus=""\n.*?^  done\n/ms', $c, $question);
        $code = "pg_journal() { :; }\n" . ($function[0] ?? 'exit 9') . "\n";
        file_put_contents("$TMP/adresses-$os.sh", $code . implode('', array_map(static fn(string $saisie): string => "pg_adresses_refus '$saisie' | head -n 1; echo '|'\n", array_map('strval', array_keys($adresses)))));
        file_put_contents("$TMP/question-$os.sh", $code . "{\n" . ($question[0] ?? '') . "echo \"PRIS \$pg_ips\"\n} <<'FIN'\n300.1.1.1\n10.0.0.1, 10.0.0.2\nFIN\n"
            . "(\n" . ($question[0] ?? '') . "echo \"PRIS \$pg_ips\"\n) <<'FIN'\n300.1.1.1\nFIN\necho \"code \$?\"\n");
        $code = $wait($start(['sh', "$TMP/adresses-$os.sh"], "$TMP/adresses-$os.txt"));
        $out  = array_map('trim', explode("|\n", (string) file_get_contents("$TMP/adresses-$os.txt")));
        $check("$os : adresses à corriger, mêmes règles que Windows", [$code, array_slice($out, 0, count($adresses))], [0, array_map(static fn(string $faux): string => match ($faux) {
            '' => '', '+' => 'Plus de 1024 adresses : en saisir moins ici, les autres se déclarent dans GLPI.', default => "À corriger avant de continuer : $faux",
        }, array_values($adresses))]);
        $code = $wait($start(['sh', "$TMP/question-$os.sh"], "$TMP/question-$os.txt"));
        $out  = (string) file_get_contents("$TMP/question-$os.txt");
        $check("$os : adresse fausse, question reposée ; plus de réponse, rien n'est installé", [
            $code, substr_count($out, 'À corriger avant de continuer : 300.1.1.1'), str_contains($out, 'PRIS 10.0.0.1, 10.0.0.2'), substr_count($out, 'PRIS'),
            str_contains($out, "Installation annulée : rien n'a été installé.\ncode 1"),
        ], [0, 2, true, 1, true]);
    }
    // La fenêtre de Linux : la saisie fausse y revient, à corriger ; « Annuler » arrête là.
    preg_match('/^      while pg_refus=.*?^      done\n/ms', $files['linux-lien']['content'], $fenetre);
    preg_match('/^pg_adresses_refus\(\) \{\n.*?^\}\n/ms', $files['linux-lien']['content'], $function);
    file_put_contents("$TMP/fenetre-adresses.sh", "pg_journal() { :; }\nPG_TITRE=essai\n" . ($function[0] ?? '')
        . "pg_zen() { echo \"\$*\" >> '$TMP/fenetre-adresses.log'; if [ \"\$pg_non\" = oui ]; then return 1; fi; echo 10.0.0.1; }\n"
        . "pg_non=non; pg_ips=300.1.1.1\n" . ($fenetre[0] ?? '') . "echo \"PRIS \$pg_ips\"\npg_non=oui; pg_ips=300.1.1.1\n" . ($fenetre[0] ?? '') . "echo SUITE\n");
    $code = $wait($start(['sh', "$TMP/fenetre-adresses.sh"], "$TMP/fenetre-adresses.txt"));
    $check('linux, fenêtre : la saisie fausse revient à corriger, « Annuler » arrête', [
        $code, trim((string) file_get_contents("$TMP/fenetre-adresses.txt")),
        substr_count((string) @file_get_contents("$TMP/fenetre-adresses.log"), '--entry-text=300.1.1.1 --ok-label=Installer --cancel-label=Annuler'),
    ], [0, 'PRIS 10.0.0.1', 2]);
    // La fenêtre du Mac ne contrôle rien : la faute est dite dans la fenêtre avant le téléchargement, le fichier reste bon.
    preg_match('/^pg_adresses_refus\(\) \{\n.*?^\}\n/ms', $files['macos-lien']['content'], $function);
    preg_match('/^  pg_refus=\$\(pg_adresses_refus "\$pg_ips" \| awk.*?^  fi\n/ms', $files['macos-lien']['content'], $bloc);
    file_put_contents("$TMP/mac-adresses.sh", "pg_journal() { :; }\npg_echec() { echo \"ECHEC \$1\"; exit 1; }\n" . ($function[0] ?? 'exit 9') . "\n"
        . "(\npg_ips=300.1.1.1\n" . ($bloc[0] ?? '') . "echo SUITE\n)\n(\npg_ips='192.0.2.20, 192.0.2.21'\n" . ($bloc[0] ?? '') . "echo SUITE\n)\n(\npg_ips=''\n" . ($bloc[0] ?? '') . "echo SUITE\n)\n");
    $code = $wait($start(['sh', "$TMP/mac-adresses.sh"], "$TMP/mac-adresses.txt"));
    $check('macos, fenêtre : adresse fausse dite avant le téléchargement, une bonne ou rien passe', [$code, trim((string) file_get_contents("$TMP/mac-adresses.txt")),
        strpos($files['macos-lien']['content'], (string) ($bloc[0] ?? '?')) < strpos($files['macos-lien']['content'], 'pg_telecharger_suivi "$PG_URL"')], [0,
        "ECHEC À corriger avant de continuer : 300.1.1.1¶Attendu : 192.168.1.30, 192.168.1.30-35 ou 192.168.1.0/24 (de /22 à /32).¶Rien n'a été installé : relancez le même fichier.\nSUITE\nSUITE", true]);
    preg_match("/^PG_FORM_Z='(.*?)'$/ms", $files['linux-lien']['content'], $form);
    $check('linux, fenêtre : aucune ligne plus longue que 125 octets', [($form[1] ?? '') !== '', array_filter(explode("\n", $form[1] ?? ''), static fn(string $l): bool => strlen(html_entity_decode(str_replace("'\\''", "'", $l))) > 125)], [true, []]);
    // Faux programmes du poste : une fenêtre se reconnaît à ce qu'elle reçoit. Rien ne s'ouvre à l'écran.
    mkdir($TMP . '/bin');
    foreach (['zenity', 'launchctl', 'osascript'] as $name) {
        file_put_contents("$TMP/bin/$name", "#!/bin/sh\nprintf '%s\\n' $name \"\$@\" >> \"\$PG_FENETRES\"\n");
        chmod("$TMP/bin/$name", 0755);
    }
    // Le fichier tel quel jusqu'à la première question : sans root, sans pause entre deux essais, verrou et journal dans
    // le dossier du test.
    $run = static function (string $case, string $os, bool $link, bool $window) use ($file, $start, $TMP): array {
        $id   = str_replace([' ', '(', ')', ','], '', "$os-$case-") . ($link ? 'lien' : 'glpi') . ($window ? '-fenetre' : '');
        $head = strstr($file($case, $os, $link), '# ── Premiere page', true);
        $head = strtr($head, ['"$(id -u)" -ne 0' => '0 -ne 0', '/var/run/' => "$TMP/$id-", '/var/tmp/' => "$TMP/$id-", 'then sleep 2; fi' => 'then :; fi']);
        $env  = $window ? "PATH=\"\$(cd '$TMP/bin' && pwd):\$PATH\"; DISPLAY=:9; SUDO_USER=" . ($os === 'macos' ? 'demo' : '') . "; export PATH DISPLAY SUDO_USER\n" : '';
        file_put_contents("$TMP/$id.sh", "PG_FENETRES='$TMP/$id.fenetres'; export PG_FENETRES\n$env" . $head . "echo QUESTIONS\n");
        return [$id, $start(array_merge(['sh', "$TMP/$id.sh"], $window ? [] : ['--console']), "$TMP/$id.txt")];
    };
    $runs = [];
    foreach (array_keys($cases) as $case) {
        foreach (['linux', 'macos'] as $os) {
            $link   = ($os === 'linux') === (count($runs) % 4 < 2); // chaque système voit les deux sortes de fichier
            $runs[] = [$case, $os, $link, ...$run($case, $os, $link, false)];
        }
    }
    foreach ($runs as [$case, $os, $link, $id, $process]) {
        $code    = $wait($process);
        $out     = (string) file_get_contents("$TMP/$id.txt");
        $journal = implode('', array_map('file_get_contents', glob("$TMP/$id-printgestion-installation-*.log")));
        $phrase  = $cases[$case][$link ? 3 : 2];
        $check("$os" . ($link ? ', lien' : '') . " : $case", [
            $code, trim(str_replace('Vérification du fichier auprès de GLPI...', '', $out)),
            $phrase === '' ? !str_contains($journal, 'ERREUR') : str_contains($journal, "ERREUR  $phrase"),
            str_contains($journal, $keys($case, 0)['pull']), is_dir("$TMP/$id-printgestion-glpi-agent.lock"), is_file("$TMP/$id.fenetres"),
        ], [$phrase === '' ? 0 : 1, $phrase === '' ? 'QUESTIONS' : $phrase, true, false, false, false]);
    }
    foreach (['linux' => ['zenity', '--warning', '--ok-label=Fermer'], 'macos' => ['launchctl', 'asuser', 'Fermer']] as $os => $expected) {
        [$id, $process] = $run('refaire', $os, true, true);
        $code   = $wait($process);
        $window = (string) @file_get_contents("$TMP/$id.fenetres");
        $check("$os : la phrase aussi dans une fenêtre, un seul bouton « Fermer »", [
            $code, array_map(static fn(string $mot): bool => str_contains($window, $mot . "\n"), $expected), str_contains($window, $cases['refaire'][3]),
        ], [1, [true, true, true], true]);
    }
}

if ($ps === null) {
    echo "SAUTÉ Windows : pas de PowerShell ici.\n";
} else {
    $script = "\$ErrorActionPreference = 'Stop'\n\$rendu = New-Object System.Collections.ArrayList\n";
    foreach (['windows-glpi', 'windows-lien', 'windows-local'] as $name) {
        file_put_contents("$TMP/$name.ps1", "\xEF\xBB\xBF" . $powershell($files[$name]['content']));
        $script .= "\$e = \$null\n[void][System.Management.Automation.Language.Parser]::ParseInput([IO.File]::ReadAllText('$TMP/$name.ps1'), [ref]\$null, [ref]\$e)\n"
            . "[void]\$rendu.Add('syntaxe ' + (\$e | ForEach-Object { 'ligne ' + \$_.Extent.StartLineNumber + ' : ' + \$_.Message }))\n";
    }
    // Du fichier, seulement la fonction de vérification et son appel, sans fenêtre ni pause entre deux essais ; le
    // journal va dans un fichier du test.
    $script .= "function Journal(\$texte) { [IO.File]::AppendAllText('$TMP/windows.log', \$texte + \"`n\") }\nfunction Montrer() { }\nfunction Attendre(\$secondes) { }\n"
        . "\$Pc = '&pc=' + [Uri]::EscapeDataString(\$env:COMPUTERNAME)\n";
    foreach (array_keys($cases) as $i => $case) {
        $part    = strstr((string) strstr($powershell($file($case, 'windows', $i % 2 === 1)), 'function Refus('), 'if ($refus -eq "")', true);
        $script .= str_replace('[System.Windows.Forms.Application]::DoEvents()', '', $part) . "\n[void]\$rendu.Add('refus ' + \$refus)\n";
    }
    // Récupération coupée en route : PowerShell lit « fin », comme pour un fichier complet.
    $script .= "function Etape(\$cle, \$etat, \$note) { }\nfunction Avancement(\$texte, \$pourcent, \$note) { }\n"
        . "function Echec(\$texte) { [void]\$rendu.Add('coupure ' + (\$texte -replace '\r?\n', ' ')) }\n"
        . "\$Url = 'http://127.0.0.1:$port/coupe'\n\$Msi = '$TMP/coupe.msi'\n"
        . strstr((string) strstr($powershell($files['windows-glpi']['content']), '$entree = $null'), 'Etape "telechargement" "ok"', true) . "\n";
    $script .= "[IO.File]::WriteAllText('$TMP/windows.txt', (\$rendu -join \"`n\"))\n";
    file_put_contents("$TMP/essai.ps1", "\xEF\xBB\xBF" . $script);
    $code  = $wait($start([$ps, '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', "$TMP/essai.ps1"], "$TMP/essai.txt"));
    $lines = explode("\n", (string) @file_get_contents("$TMP/windows.txt"));
    $check("$ps : essai mené au bout", [$code, trim((string) file_get_contents("$TMP/essai.txt")), count($lines)], [0, '', 4 + count($cases)]);
    $check('analyseur de PowerShell : aucun défaut', array_slice($lines, 0, 3), ['syntaxe ', 'syntaxe ', 'syntaxe ']);
    foreach (array_keys($cases) as $i => $case) {
        $check('windows' . ($i % 2 === 1 ? ', lien' : '') . " : $case", $lines[$i + 3] ?? null, 'refus ' . $cases[$case][$i % 2 === 1 ? 3 : 2]);
    }
    $check('windows : récupération coupée, dite comme une coupure', $lines[3 + count($cases)] ?? null,
        "coupure Téléchargement impossible : rien n'a été installé. Vérifiez la connexion à GLPI, puis relancez le fichier (valable jusqu'au $in).  Connexion coupée : 2 Mo sur 5 Mo");
    $journal = (string) @file_get_contents($TMP . '/windows.log');
    $check('windows : serveur muet, deux essais comptés', substr_count($journal, 'aucune reponse en vingt secondes'), 2);
    $check('windows : la réponse au journal, jamais la clé', [str_contains($journal, 'GLPI : PGCLE UTILISEE 02/12/2026 09:00'), preg_match('/[a-f0-9]{48}/', $journal)], [true, 0]);
}

$windows = [];
$temp    = (string) getenv('TEMP');
// La fenêtre pour de vrai, du début du fichier à la première question : transparente, et son bouton « Fermer » pressé.
if ($ps !== 'powershell.exe') {
    echo "SAUTÉ fenêtre de Windows : pas de PowerShell de Windows ici.\n";
} else {
    foreach (['utilisee' => ['utilisee', false], 'refaire' => ['refaire', true], 'bonne' => ['bonne', true], 'GLPI lent' => ['bonne', false]] as $name => [$case, $link]) {
        if ($name === 'GLPI lent') {
            touch($TMP . '/lent');
        }
        $head = strstr($powershell($file($case, 'windows', $link)), '$notes = New-Object', true);
        $head = substr($head, 0, (int) strrpos($head, '$f = New-Object System.Windows.Forms.Form'));
        $head = strtr($head, [
            'Global\\PrintGestion-GLPI-Agent'                  => 'Local\\pgtest-' . basename($TMP),
            '$f.Show(); $f.Hide(); $f.Show(); $f.Activate()'  => '$f.Opacity = 0; $f.ShowInTaskbar = $false; $f.Show(); $f.Hide(); $f.Show(); Journal ("VU " + $message.Text)',
            "while (-not \$script:ferme) {"                    => "while (-not \$script:ferme) { Journal ('FERMER ' + \$f.AcceptButton.Text + ' ' + \$message.Text); \$fermer.PerformClick()",
        ]);
        mkdir("$TMP/$name");
        putenv('TEMP=' . str_replace('/', '\\', "$TMP/$name"));
        file_put_contents("$TMP/fenetre-$name.ps1", "\xEF\xBB\xBF" . $head . "\r\nJournal 'QUESTIONS'\r\nexit 0\r\n");
        $code    = $wait($start([$ps, '-NoProfile', '-ExecutionPolicy', 'Bypass', '-STA', '-File', "$TMP/fenetre-$name.ps1"], "$TMP/fenetre-$name.txt"));
        $journal = implode('', array_map('file_get_contents', glob("$TMP/$name/PrintGestion/*.log")));
        $phrase  = $cases[$case][$link ? 3 : 2];
        $check("fenêtre de Windows, $name : " . ($phrase !== '' ? 'la phrase, « Fermer », rien d\'autre' : ($name === 'GLPI lent' ? '« Vérification… » pendant l\'attente, puis les questions' : 'les questions, sans refus')), [
            $code, trim((string) file_get_contents("$TMP/fenetre-$name.txt")), str_contains($journal, 'FERMER Fermer ' . ($phrase !== '' ? $phrase : ' ')),
            $name === 'GLPI lent' && str_contains($journal, 'VU Vérification du fichier auprès de GLPI...'), str_contains($journal, 'QUESTIONS'),
        ], [$phrase !== '' ? 1 : 0, '', $phrase !== '', $name === 'GLPI lent', $phrase === '']);
        $windows[$case] = ($windows[$case] ?? 0) + 1;
    }
    putenv('TEMP=' . $temp);
}

// Ce que le serveur a vu : des vérifications avec le nom du PC, jamais une récupération.
$seen = array_filter(explode("\n", (string) @file_get_contents($TMP . '/requetes.txt')), static fn(string $r): bool => str_contains($r, 'agentpull.php'));
$bad  = array_filter($seen, static fn(string $r): bool => preg_match('/\?t=[a-f0-9]{48}&q=1&a=(windows|linux|macos-(arm64|x86_64))&v=1\.20&pc=[^&]+$/', $r) !== 1);
$check('serveur : seulement des vérifications, avec le nom du PC', [$sh || $ps !== null ? $seen !== [] : true, array_values($bad)], [true, []]);
// Un essai quand GLPI a répondu, deux sinon ; « refaire » est joué deux fois de plus, pour les fenêtres de Linux et macOS.
foreach (array_filter($cases, static fn(array $c): bool => $c[0] > 0) as $case => $c) {
    $runs  = ($sh ? ($case === 'refaire' ? 4 : 2) : 0) + ($ps !== null ? 1 : 0) + ($windows[$case] ?? 0);
    $tries = $c[2] === $absent || $c[0] === 503 ? 2 : 1;
    $check("$case : $tries essai(s)", count(array_filter($seen, static fn(string $r): bool => str_contains($r, $keys($case, 0)['pull']))), $runs * $tries);
}
if ($ps !== null) {
    $check('nom du PC encodé dans l\'adresse', count(array_filter($seen, static fn(string $r): bool => str_ends_with($r, '&pc=PC%20DEMO'))) > 0, true);
}

proc_terminate($server);
$wait($server);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($TMP, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $path) {
    $path->isDir() ? @rmdir((string) $path) : @unlink((string) $path);
}
@rmdir($TMP);

echo $failures === 0 ? "\nTout passe.\n" : "\n$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
