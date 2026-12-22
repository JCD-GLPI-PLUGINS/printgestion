<?php
/**
 * PluginPrintgestionProbeinstall — ce que les fichiers d'installation, la consigne d'une sonde et le fichier de
 * retrait font du script de sonde sur le PC (1.0.3). Un seul endroit, pour que les trois systèmes et les trois
 * fichiers posent et retirent exactement la même chose.
 *
 * Sur le PC :
 *  - Windows : %ProgramData%\PrintGestion\ — printgestion-sonde.pl (le script, lancé avec le perl de l'agent),
 *    printgestion-sonde.cmd (le lanceur), sonde.cfg (adresse de GLPI, nom du PC), sonde.key (clé de la sonde, SYSTEM
 *    et Administrateurs seulement), sonde.log, et au fil des passages etat.json, erreurs.json (erreurs en attente
 *    d'envoi à GLPI) et sonde.err (dernières lignes d'erreur de perl) ; tâche planifiée « Print Gestion - sonde »
 *    (SYSTEM, toutes les 30 minutes, au démarrage, rattrapage si le PC était éteint). Le dossier n'est modifiable que
 *    par le système et les administrateurs (ProgramData laisserait tout utilisateur y déposer un fichier que la sonde
 *    lancerait avec les droits du système) : droits posés ici, et repris à chaque passage par le lanceur ;
 *  - Linux : /var/lib/printgestion/ (mêmes fichiers, dossier et clé lisibles par root seul, lanceur
 *    printgestion-sonde dans ce même dossier), /etc/cron.d/printgestion-sonde (toutes les 30 minutes et au
 *    démarrage), /var/log/printgestion-sonde.log ;
 *  - macOS : mêmes fichiers que Linux, service launchd com.printgestion.sonde (toutes les 30 minutes, premier
 *    passage lancé à la pose).
 * Jusqu'à la première publication de la 1.0.3, le lanceur Linux et macOS était dans /usr/local/sbin, qu'Homebrew
 * laisse à l'utilisateur sur un Mac Intel : il en est retiré.
 * L'ancienne tâche mensuelle de mise à jour (winget, cron.monthly, launchd mensuel) est retirée au passage : une seule
 * mise à jour, celle que pilote GLPI.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionProbeinstall {

    const WINDOWS_TASK   = 'Print Gestion - sonde';
    const WINDOWS_DIR    = '%ProgramData%\\PrintGestion';
    const UNIX_DIR       = '/var/lib/printgestion';
    const UNIX_LAUNCHER  = '/var/lib/printgestion/printgestion-sonde';
    const UNIX_LAUNCHER_OLD = '/usr/local/sbin/printgestion-sonde';
    const LINUX_CRON     = '/etc/cron.d/printgestion-sonde';
    const MACOS_LABEL    = 'com.printgestion.sonde';
    const MACOS_PLIST    = '/Library/LaunchDaemons/com.printgestion.sonde.plist';
    const UNIX_LOG       = '/var/log/printgestion-sonde.log';
    const WINDOWS_CMD    = 'resources/sonde/printgestion-sonde.cmd';
    const UNIX_SH        = 'resources/sonde/printgestion-sonde.sh';

    private static function psq(string $value): string {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    private static function shq(string $value): string {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    private static function resource(string $relative): string {
        $path = PLUGIN_PRINTGESTION_DIR . '/' . $relative;
        return is_file($path) ? str_replace("\r\n", "\n", (string) file_get_contents($path)) : '';
    }

    /** Lignes d'un fichier livré avec le plugin, sans la dernière vide. */
    private static function lines(string $text): array {
        return explode("\n", rtrim($text, "\n"));
    }

    /** Contenu de sonde.cfg, le nom du PC remplacé sur le poste (@PC@, sans guillemet ni barre oblique inverse). */
    private static function configTemplate(): string {
        return PluginPrintgestionProbekey::buildConfig('@PC@');
    }

    /** Tâche planifiée Windows, en XML : seule forme qui sait dire « au démarrage » et « rattraper un passage manqué ». */
    public static function buildWindowsTaskXml(): string {
        return implode("\r\n", [
            '<?xml version="1.0" encoding="UTF-16"?>',
            '<Task version="1.2" xmlns="http://schemas.microsoft.com/windows/2004/02/mit/task">',
            '  <RegistrationInfo><Description>Print Gestion : mise a jour de GLPI Agent la nuit (3 h) et releve d etat des imprimantes, au rythme choisi dans GLPI.</Description></RegistrationInfo>',
            '  <Triggers>',
            '    <BootTrigger><Enabled>true</Enabled><Delay>PT5M</Delay></BootTrigger>',
            '    <CalendarTrigger>',
            '      <StartBoundary>2026-01-01T00:07:00</StartBoundary>',
            '      <Enabled>true</Enabled>',
            // 1.0.4 : départ tiré au hasard dans les dix minutes (gros parc : les PC n'appellent pas GLPI à la même
            // minute). Le script, lui, ne décale jamais au-delà de dix minutes après l'heure prévue.
            '      <RandomDelay>PT10M</RandomDelay>',
            '      <ScheduleByDay><DaysInterval>1</DaysInterval></ScheduleByDay>',
            '      <Repetition><Interval>PT30M</Interval><Duration>P1D</Duration><StopAtDurationEnd>false</StopAtDurationEnd></Repetition>',
            '    </CalendarTrigger>',
            '  </Triggers>',
            '  <Principals><Principal id="Author"><UserId>S-1-5-18</UserId><RunLevel>HighestAvailable</RunLevel></Principal></Principals>',
            '  <Settings>',
            '    <MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy>',
            '    <DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries>',
            '    <StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>',
            '    <StartWhenAvailable>true</StartWhenAvailable>',
            '    <RunOnlyIfNetworkAvailable>false</RunOnlyIfNetworkAvailable>',
            '    <IdleSettings><StopOnIdleEnd>false</StopOnIdleEnd><RestartOnIdle>false</RestartOnIdle></IdleSettings>',
            '    <AllowStartOnDemand>true</AllowStartOnDemand>',
            '    <Enabled>true</Enabled>',
            '    <Hidden>false</Hidden>',
            '    <ExecutionTimeLimit>PT2H</ExecutionTimeLimit>',
            '    <Priority>7</Priority>',
            '  </Settings>',
            '  <Actions Context="Author"><Exec><Command>@CMD@</Command></Exec></Actions>',
            '</Task>',
        ]);
    }

    /**
     * Lignes PowerShell qui posent le script de sonde et l'enregistrent auprès de GLPI. Elles s'insèrent dans le
     * fichier d'installation (étape « maj ») ou dans la consigne : Journal, Etape et Avancement y existent.
     * $auto_expr : expression PowerShell vraie si la mise à jour automatique est voulue.
     * En sortie : $script:sonde_ok (posé et enregistré) et $script:sonde_note (cause d'un échec).
     */
    public static function buildWindowsPoseLines(string $enroll, string $auto_expr): array {
        $script = self::resource(PluginPrintgestionProbekey::SCRIPT);
        $cmd    = self::resource(self::WINDOWS_CMD);
        return array_merge(
            [
                '# ── Script de sonde : mise a jour pilotee par GLPI, releve d etat des imprimantes ──',
                'Etape "maj" "encours" ""',
                'Avancement ' . self::psq(__('Script de sonde : mise à jour et relevé d\'état...', 'printgestion')) . ' (-1) ""',
                '$script:sonde_ok = $false',
                '$script:sonde_deja = $false',
                '$script:sonde_encours = $false',
                '$script:sonde_note = ""',
                '$pgAncienneCfg = $null',
                '$pgAncienPath = $env:PATH',
                'try {',
                '  $pgDir = Join-Path $env:ProgramData "PrintGestion"',
                '  # PC sans GLPI Agent : dit tout de suite, avant d ecrire quoi que ce soit.',
                '  $pgAgDir = $null',
                '  try { $pgAgDir = (Get-ItemProperty -Path "HKLM:\\SOFTWARE\\GLPI-Agent\\Installer" -Name InstallDir -ErrorAction Stop).InstallDir } catch { }',
                '  if (-not $pgAgDir) { $pgAgDir = Join-Path $env:ProgramFiles "GLPI-Agent\\" }',
                '  if (-not (Test-Path -LiteralPath (Join-Path $pgAgDir "perl\\bin\\glpi-agent.exe"))) { throw ' . self::psq(self::noAgentText()) . ' }',
                '  # Mise a jour de l agent en cours sur ce PC (fichier relance trop vite) : son installeur et son compte rendu',
                '  # sont dans le dossier maj, l effacer annulerait l installation. Rien n est touche, rien n est consomme.',
                '  $pgPasse = $false',
                '  for ($pgI = 0; $pgI -lt 15; $pgI++) {',
                '    $pgPasse = $false',
                '    try { $pgPasse = ((Get-ScheduledTask -TaskName ' . self::psq(self::WINDOWS_TASK) . ' -ErrorAction Stop).State -eq "Running") } catch { }',
                '    if (-not $pgPasse) { break }',
                '    if (Test-Path -LiteralPath (Join-Path $pgDir "maj\maj.json")) { break }',
                '    Start-Sleep -Seconds 2',
                '  }',
                // 1.0.4 : le dossier maj seul ne dit rien (un passage peut seulement attendre son tour d'étalement, et le
                // dossier restait après une mise à jour réussie) ; installeur en téléchargement ou installation confiée
                // au lanceur, oui.
                '  if ($pgPasse -and ((Test-Path -LiteralPath (Join-Path $pgDir "maj\maj.json")) -or (Test-Path -LiteralPath (Join-Path $pgDir "maj\telechargement.encours")))) {',
                '    $script:sonde_encours = $true',
                '    throw ' . self::psq(self::updatingText()),
                '  }',
                '  if ((Test-Path -LiteralPath (Join-Path $pgDir "sonde.key")) -and (Test-Path -LiteralPath (Join-Path $pgDir "sonde.cfg"))) {',
                '    try { $pgAncienneCfg = [IO.File]::ReadAllBytes((Join-Path $pgDir "sonde.cfg")) } catch { }',
                '  }',
                '  if (-not (Test-Path -LiteralPath $pgDir)) { New-Item -ItemType Directory -Path $pgDir | Out-Null }',
                '  # Droits du dossier : systeme et administrateurs en ecriture, utilisateurs en lecture (SID, pas les noms traduits).',
                '  # ProgramData laisserait tout utilisateur y deposer un fichier que la sonde lancerait avec les droits du systeme.',
                '  Start-Process -FilePath "icacls.exe" -ArgumentList ([char]34 + $pgDir + [char]34 + " /setowner *S-1-5-32-544 /T /C /Q") -Wait -WindowStyle Hidden | Out-Null',
                '  Start-Process -FilePath "icacls.exe" -ArgumentList ([char]34 + $pgDir + [char]34 + " /inheritance:r /grant:r *S-1-5-18:(OI)(CI)F *S-1-5-32-544:(OI)(CI)F *S-1-5-32-545:(OI)(CI)RX /C /Q") -Wait -WindowStyle Hidden | Out-Null',
                '  foreach ($pgF in @(Get-ChildItem -LiteralPath $pgDir -Force -ErrorAction SilentlyContinue | Where-Object { $_.Name -ne "sonde.key" })) {',
                '    Start-Process -FilePath "icacls.exe" -ArgumentList ([char]34 + $pgF.FullName + [char]34 + " /reset /T /C /Q") -Wait -WindowStyle Hidden | Out-Null',
                '  }',
                '  # Rien de ce qui trainait la ne sert : nouveau script en attente, ancien script, dossier de mise a jour, file d erreurs.',
                '  foreach ($pgF in @("printgestion-sonde.pl.new", "printgestion-sonde.pl.old", "sonde.retour", "erreurs.json", "sonde.err")) {',
                '    Remove-Item -LiteralPath (Join-Path $pgDir $pgF) -Force -ErrorAction SilentlyContinue',
                '  }',
                '  Remove-Item -LiteralPath (Join-Path $pgDir "maj") -Recurse -Force -ErrorAction SilentlyContinue',
                '  $pgSansBom = New-Object System.Text.UTF8Encoding($false)',
                '  # Le script et son lanceur, mot pour mot ceux du plugin. Les terminateurs des blocs doivent rester',
                '  # colles a la marge : PowerShell ne les reconnait qu en debut de ligne.',
                '  $pgScript = @' . "'",
            ],
            self::lines($script),
            [
                "'" . '@',
                '  [IO.File]::WriteAllText((Join-Path $pgDir "printgestion-sonde.pl"), ($pgScript -replace "`r`n", "`n") + "`n", $pgSansBom)',
                '  $pgLanceur = @' . "'",
            ],
            self::lines($cmd),
            [
                "'" . '@',
                '  [IO.File]::WriteAllText((Join-Path $pgDir "printgestion-sonde.cmd"), (($pgLanceur -replace "`r?`n", "`r`n") + "`r`n"), [Text.Encoding]::ASCII)',
                '  $pgCfg = ' . self::psq(self::configTemplate()) . '.Replace("@PC@", ($env:COMPUTERNAME -replace "[\\\\""]", ""))',
                '  [IO.File]::WriteAllText((Join-Path $pgDir "sonde.cfg"), $pgCfg, $pgSansBom)',
                '  # L ancienne mise a jour mensuelle (winget) laisse la place : une seule mise a jour, celle que pilote GLPI.',
                '  Start-Process -FilePath "schtasks.exe" -ArgumentList ("/Delete /TN " + [char]34 + ' . self::psq(PluginPrintgestionAgentsetting::TASK_NAME) . ' + [char]34 + " /F") -Wait -WindowStyle Hidden | Out-Null',
                '  Remove-Item -LiteralPath (Join-Path $pgDir ' . self::psq(PluginPrintgestionAgentsetting::UPDATE_SCRIPT) . ') -Force -ErrorAction SilentlyContinue',
                '  # Enregistrement aupres de GLPI : la cle de ce fichier contre la cle de la sonde.',
                '  $pgAgDir = $null',
                '  try { $pgAgDir = (Get-ItemProperty -Path "HKLM:\\SOFTWARE\\GLPI-Agent\\Installer" -Name InstallDir -ErrorAction Stop).InstallDir } catch { }',
                '  if (-not $pgAgDir) { $pgAgDir = Join-Path $env:ProgramFiles "GLPI-Agent\\" }',
                '  $pgPerl = Join-Path $pgAgDir "perl\\bin\\glpi-agent.exe"',
                '  if (-not (Test-Path -LiteralPath $pgPerl)) { throw ("perl de GLPI Agent introuvable : " + $pgPerl) }',
                '  $env:PG_ENROLL = ' . self::psq($enroll),
                '  $env:PG_AUTO = "0"',
                '  if (' . $auto_expr . ') { $env:PG_AUTO = "1" }',
                '  $env:PATH = (Join-Path $pgAgDir "perl\\bin") + ";" + $env:PATH',
                '  Push-Location $pgAgDir',
                '  $pgSortie = ""',
                '  try { $pgSortie = (& $pgPerl (Join-Path $pgDir "printgestion-sonde.pl") enroll 2>&1 | Out-String).Trim() } finally { Pop-Location; Remove-Item Env:PG_ENROLL -ErrorAction SilentlyContinue; $env:PATH = $pgAncienPath }',
                '  Journal ("        script de sonde : " + $pgSortie)',
                '  if ($pgSortie -match "ERREUR cle refusee") { throw ' . self::psq(self::usedKeyText()) . ' }',
                '  if ($pgSortie -match "ERREUR autre poste") { throw ' . self::psq(self::otherPcText()) . ' }',
                '  if ($pgSortie -match "(?m)^ERREUR 5\d\d") { throw (' . self::psq(self::unreachableText()) . ' + " (" + ($pgSortie -replace "(?s)^.*ERREUR ", "" -replace "(?s) ?\(.*$", "") + ")") }',
                '  if ($pgSortie -notmatch "(?m)^OK") { throw ("enregistrement refuse par GLPI : " + $pgSortie) }',
                '  if ($pgSortie -match "(?m)^OK deja") { $script:sonde_deja = $true }',
                '  # La tache : toutes les 30 minutes, au demarrage, et rattrapage d un passage manque (PC eteint).',
                '  $pgXml = Join-Path $env:TEMP ("printgestion-tache-" + [guid]::NewGuid().ToString("N") + ".xml")',
                '  $pgTache = ' . self::psq(self::buildWindowsTaskXml()) . '.Replace("@CMD@", (Join-Path $pgDir "printgestion-sonde.cmd"))',
                '  [IO.File]::WriteAllText($pgXml, $pgTache, [Text.Encoding]::Unicode)',
                '  $pgPose = Start-Process -FilePath "schtasks.exe" -ArgumentList ("/Create /TN " + [char]34 + ' . self::psq(self::WINDOWS_TASK) . ' + [char]34 + " /XML " + [char]34 + $pgXml + [char]34 + " /F") -Wait -PassThru -WindowStyle Hidden',
                '  Remove-Item -LiteralPath $pgXml -Force -ErrorAction SilentlyContinue',
                '  Journal ("        tache planifiee : code " + $pgPose.ExitCode)',
                '  if ($pgPose.ExitCode -ne 0) { throw "tache planifiee refusee par Windows" }',
                '  # Premier passage tout de suite : GLPI voit la sonde, et la fiche dit « derniere verification ».',
                '  Start-Process -FilePath "schtasks.exe" -ArgumentList ("/Run /TN " + [char]34 + ' . self::psq(self::WINDOWS_TASK) . ' + [char]34) -Wait -WindowStyle Hidden | Out-Null',
                '  $script:sonde_ok = $true',
                '} catch {',
                '  $script:sonde_note = $_.Exception.Message',
                '  Journal ("        script de sonde non pose : " + $script:sonde_note)',
                '  # La sonde deja posee garde son adresse de GLPI et sa cle : un fichier refuse ne doit rien lui changer.',
                '  if ($pgAncienneCfg) { try { [IO.File]::WriteAllBytes((Join-Path $pgDir "sonde.cfg"), $pgAncienneCfg) } catch { } }',
                '}',
                'if ($script:sonde_ok) {',
                '  if (' . $auto_expr . ') { Etape "maj" "ok" ' . self::psq(__('mise à jour chaque nuit à 3 h', 'printgestion')) . ' } else { Etape "maj" "ok" ' . self::psq(__('mise à jour laissée au technicien', 'printgestion')) . ' }',
                '} elseif ($script:sonde_encours) {',
                '  if (-not $script:consigne) { Etape "maj" "echec" ' . self::psq(__('mise à jour de l\'agent en cours, rien n\'a été changé', 'printgestion')) . ' }',
                '} else {',
                '  Etape "maj" "echec" ' . self::psq(__('script de sonde non posé, voir le journal', 'printgestion')),
                '}',
            ]
        );
    }

    /** Fichier relancé pendant que l'agent se met à jour : rien à refaire, attendre la fin. */
    private static function updatingText(): string {
        return __('la mise à jour de l\'agent est en cours sur ce PC. Rien n\'a été changé : laissez-la finir (quelques minutes), son résultat s\'affiche dans GLPI, sur la fiche de la sonde. Il n\'y a rien à relancer.', 'printgestion');
    }

    /** Clé du fichier déjà utilisée ou périmée : que faire. */
    private static function usedKeyText(): string {
        return __('la clé de ce fichier a déjà servi ou a plus de 7 jours. Refaire un fichier depuis la fiche de la sonde dans GLPI, puis le lancer sur ce PC.', 'printgestion');
    }

    /** PC sans GLPI Agent : le script de sonde n'a rien à piloter. */
    private static function noAgentText(): string {
        return __('GLPI Agent n\'est pas installé sur ce PC. Utiliser le fichier d\'installation de l\'entité (onglet Déploiement Agent), qui pose l\'agent et la sonde.', 'printgestion');
    }

    /** Fichier d'une autre sonde lancé sur ce PC (sa clé n'est pas consommée). */
    private static function otherPcText(): string {
        return __('ce fichier a été fait pour un autre PC. Rien n\'a été enregistré : le lancer sur le PC de sa sonde, ou refaire un fichier depuis la fiche de la sonde de ce PC-ci (PC renommé : après son prochain inventaire).', 'printgestion');
    }

    /** GLPI ne répond pas au PC : la clé n'a pas servi, le même fichier se relance. */
    private static function unreachableText(): string {
        return __('GLPI ne répond pas depuis ce PC. Vérifier sa connexion, puis relancer ce même fichier.', 'printgestion');
    }

    /** Le même fichier relancé sur le PC qu'il a déjà enregistré. */
    private static function alreadyText(): string {
        return __('Ce fichier a déjà servi sur ce PC : la sonde est enregistrée auprès de GLPI, il n\'y a rien à refaire.', 'printgestion');
    }

    /** Lignes PowerShell du fichier de retrait : la tâche, le script, sa clé. Le dossier lui-même est retiré ensuite. */
    public static function buildWindowsRemovalLines(): array {
        return [
            '# Script de sonde (1.0.3) : la tache et ses fichiers, cle comprise.',
            'Start-Process -FilePath "schtasks.exe" -ArgumentList ("/Delete /TN " + [char]34 + ' . self::psq(self::WINDOWS_TASK) . ' + [char]34 + " /F") -Wait -WindowStyle Hidden | Out-Null',
            'foreach ($pgF in @("printgestion-sonde.pl", "printgestion-sonde.pl.new", "printgestion-sonde.pl.old", "printgestion-sonde.pl.new.verif", "printgestion-sonde.cmd", "sonde.cfg", "sonde.key", "etat.json", "sonde.lock", "erreurs.json", "sonde.err", "sonde.retour")) {',
            '  Remove-Item -LiteralPath (Join-Path (Join-Path $env:ProgramData "PrintGestion") $pgF) -Force -ErrorAction SilentlyContinue',
            '}',
            'Remove-Item -LiteralPath (Join-Path (Join-Path $env:ProgramData "PrintGestion") "maj") -Recurse -Force -ErrorAction SilentlyContinue',
        ];
    }

    /**
     * Lignes sh qui posent le script de sonde et l'enregistrent (Linux ou macOS). pg_journal, pg_etape et pg_poste y
     * existent ; pg_maj vaut oui si la mise à jour automatique est voulue. En sortie : pg_sonde (ok ou echec).
     */
    public static function buildShellPoseLines(string $enroll, bool $macos): array {
        $dir    = self::UNIX_DIR;
        $perl   = $macos ? '/Applications/GLPI-Agent/bin/perl' : 'perl';
        $plist  = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">',
            '<plist version="1.0">',
            '<dict>',
            '  <key>Label</key><string>' . self::MACOS_LABEL . '</string>',
            '  <key>ProgramArguments</key>',
            // Le lanceur lui-même (et non /bin/sh) : c'est son nom que macOS montre dans Réglages > Ouverture.
            '  <array><string>' . self::UNIX_LAUNCHER . '</string></array>',
            '  <key>StartInterval</key><integer>1800</integer>',
            // Pas de passage au démarrage du Mac (réseau et agent pas encore prêts : fausses erreurs) ; le premier
            // passage d'une pose est lancé à la main (kickstart), les suivants toutes les trente minutes.
            '</dict>',
            '</plist>',
        ];
        $cron = [
            '# Print Gestion : script de sonde (mise a jour de GLPI Agent la nuit, releve d etat des imprimantes).',
            'SHELL=/bin/sh',
            'PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            '7,37 * * * * root ' . self::UNIX_LAUNCHER . ' >/dev/null 2>&1',
            '@reboot root sleep 300; ' . self::UNIX_LAUNCHER . ' >/dev/null 2>&1',
        ];
        return array_merge(
            [
                '  # ── Script de sonde : mise a jour pilotee par GLPI, releve d etat des imprimantes ──',
                '  pg_etape maj encours ""',
                '  pg_sonde=echec',
                '  pg_deja=non',
                '  # Mise a jour de l agent en cours sur ce poste (fichier relance trop vite) : son installeur et son compte',
                '  # rendu sont dans le dossier maj, l effacer annulerait l installation. Rien n est touche, rien n est consomme.',
                '  pg_i=0',
                '  while [ $pg_i -lt 15 ] && [ ! -f ' . $dir . '/maj/maj.json ] && ps -A -o args= 2>/dev/null | grep -F ' . self::UNIX_LAUNCHER . ' | grep -qv grep; do sleep 2; pg_i=$((pg_i+1)); done',
                // 1.0.4 : installeur en téléchargement ou installation confiée au lanceur, pas le dossier maj seul (voir
                // buildWindowsPoseLines()).
                '  if { [ -f ' . $dir . '/maj/maj.json ] || [ -f ' . $dir . '/maj/telechargement.encours ]; } && ps -A -o args= 2>/dev/null | grep -F ' . self::UNIX_LAUNCHER . ' | grep -qv grep; then',
                '    pg_sonde=encours',
                '    pg_sortie=' . self::shq(self::updatingText()),
                '    pg_journal "        $pg_sortie"',
                '  else',
                '  pg_cfg_avant=',
                '  if [ -f ' . $dir . '/sonde.key ] && [ -f ' . $dir . '/sonde.cfg ]; then pg_cfg_avant=$(cat ' . $dir . '/sonde.cfg); fi',
                '  mkdir -p ' . $dir,
                '  chown root ' . $dir . ' 2>/dev/null',
                '  chmod 700 ' . $dir,
                '  # Rien de ce qui trainait la ne sert : nouveau script en attente, ancien script, dossier de mise a jour, file d erreurs.',
                '  rm -rf ' . $dir . '/maj ' . $dir . '/printgestion-sonde.pl.new ' . $dir . '/printgestion-sonde.pl.old ' . $dir . '/sonde.retour ' . $dir . '/erreurs.json ' . $dir . '/sonde.err',
                '  # Ancien emplacement du lanceur (/usr/local/sbin appartient a l utilisateur sur un Mac Intel avec Homebrew).',
                '  rm -f ' . self::UNIX_LAUNCHER_OLD,
                "  cat > " . $dir . "/printgestion-sonde.pl <<'PRINTGESTION_SONDE'",
            ],
            self::lines(self::resource(PluginPrintgestionProbekey::SCRIPT)),
            [
                'PRINTGESTION_SONDE',
                "  cat > " . self::UNIX_LAUNCHER . " <<'PRINTGESTION_LANCEUR'",
            ],
            self::lines(self::resource(self::UNIX_SH)),
            [
                'PRINTGESTION_LANCEUR',
                '  chmod 700 ' . self::UNIX_LAUNCHER,
                '  # « & » et « / » d un nom de Mac echappes : sed les prenait pour les siens, et sonde.cfg restait vide.',
                '  pg_nom_cfg=$(pg_poste | tr -d ' . self::shq('"\\\\') . ' | sed ' . self::shq('s/[&\/]/\\\\&/g') . ')',
                '  printf "%s\\n" ' . self::shq(self::configTemplate()) . ' | sed "s/@PC@/$pg_nom_cfg/" > ' . $dir . '/sonde.cfg',
                '  # L ancienne mise a jour mensuelle laisse la place : une seule mise a jour, celle que pilote GLPI.',
                $macos
                    ? '  launchctl bootout system ' . PluginPrintgestionAgentsetting::MACOS_PLIST . ' 2>/dev/null || launchctl unload ' . PluginPrintgestionAgentsetting::MACOS_PLIST . ' 2>/dev/null'
                    : '  rm -f ' . PluginPrintgestionAgentsetting::LINUX_CRON,
                $macos ? '  rm -f ' . PluginPrintgestionAgentsetting::MACOS_PLIST . ' ' . PluginPrintgestionAgentsetting::MACOS_SCRIPT : '  :',
                '  pg_auto=0',
                '  if [ "$pg_maj" = oui ]; then pg_auto=1; fi',
                '  # Enregistrement aupres de GLPI : la cle de ce fichier contre la cle de la sonde.',
                '  pg_sortie=$(cd ' . $dir . ' && PG_ENROLL=' . self::shq($enroll) . ' PG_AUTO=$pg_auto ' . $perl . ' ' . $dir . '/printgestion-sonde.pl enroll 2>&1)',
                '  pg_journal "        script de sonde : $pg_sortie"',
                '  pg_rendu_enr=$(printf "%s\n" "$pg_sortie" | grep "^OK" | head -n 1)',
                '  case "$pg_rendu_enr" in "OK deja"*) pg_deja=oui ;; esac',
                '  case "$pg_rendu_enr" in',
                '    OK*)',
            ],
            $macos
                ? array_merge(
                    ["      cat > " . self::MACOS_PLIST . " <<'PRINTGESTION_PLIST'"],
                    $plist,
                    [
                        'PRINTGESTION_PLIST',
                        '      chmod 644 ' . self::MACOS_PLIST,
                        '      launchctl bootout system ' . self::MACOS_PLIST . ' 2>/dev/null',
                        '      # bootout rend la main avant la fin : un bootstrap trop tot echoue (Bootstrap failed: 5).',
                        '      pg_i=0; while [ $pg_i -lt 20 ] && launchctl print system/' . self::MACOS_LABEL . ' >/dev/null 2>&1; do sleep 0.5; pg_i=$((pg_i+1)); done',
                        '      if launchctl bootstrap system ' . self::MACOS_PLIST . ' 2>/dev/null || { sleep 2; launchctl bootstrap system ' . self::MACOS_PLIST . ' 2>/dev/null; } || launchctl load ' . self::MACOS_PLIST . ' 2>/dev/null; then pg_sonde=ok; fi',
                        '      # Premier passage tout de suite : GLPI voit la sonde, la fiche dit « derniere verification ».',
                        '      if [ "$pg_sonde" = ok ]; then launchctl kickstart system/' . self::MACOS_LABEL . ' 2>/dev/null || launchctl start ' . self::MACOS_LABEL . ' 2>/dev/null; fi',
                    ]
                )
                : array_merge(
                    ["      cat > " . self::LINUX_CRON . " <<'PRINTGESTION_CRON'"],
                    $cron,
                    [
                        'PRINTGESTION_CRON',
                        '      chmod 644 ' . self::LINUX_CRON,
                        '      pg_sonde=ok',
                        '      # Sans demon cron (Arch, conteneur minimal), le fichier ci-dessus ne sert a rien : on le dit.',
                        '      if [ ! -x /usr/sbin/cron ] && [ ! -x /usr/sbin/crond ] && ! command -v cron >/dev/null 2>&1 && ! command -v crond >/dev/null 2>&1; then',
                        '        pg_journal "        cron absent de ce poste : le script de sonde ne repassera pas tout seul"',
                        '        pg_sonde=sanscron',
                        '      fi',
                        '      # Premier passage tout de suite : GLPI voit la sonde, la fiche dit « derniere verification ».',
                        '      ( ' . self::UNIX_LAUNCHER . ' >/dev/null 2>&1 & )',
                    ]
                ),
            [
                '      ;;',
                '    *)',
                '      # La sonde deja posee garde son adresse de GLPI et sa cle : un fichier refuse ne doit rien lui changer.',
                '      if [ -n "$pg_cfg_avant" ]; then printf "%s\n" "$pg_cfg_avant" > ' . $dir . '/sonde.cfg; fi',
                '      case "$pg_sortie" in',
                '        *"ERREUR cle refusee"*) pg_sortie=' . self::shq(self::usedKeyText()) . ' ;;',
                '        *"ERREUR autre poste"*) pg_sortie=' . self::shq(self::otherPcText()) . ' ;;',
                '        *"ERREUR 5"[0-9][0-9]*) pg_sortie=' . self::shq(self::unreachableText()) . '" ($(printf "%s" "$pg_sortie" | sed -n "s/.*ERREUR \([^(]*[^( ]\).*/\1/p" | head -n 1))" ;;',
                '      esac',
                '      ;;',
                '  esac',
                '  fi',
                '  if [ "$pg_sonde" = encours ]; then',
                '    if [ "${pg_consigne:-}" != oui ]; then pg_etape maj echec ' . self::shq(__('mise à jour de l\'agent en cours, rien n\'a été changé', 'printgestion')) . '; fi',
                '  elif [ "$pg_sonde" = ok ]; then',
                '    if [ "$pg_maj" = oui ]; then pg_etape maj ok ' . self::shq(__('mise à jour chaque nuit à 3 h', 'printgestion')) . '; else pg_etape maj ok ' . self::shq(__('mise à jour laissée au technicien', 'printgestion')) . '; fi',
                '  elif [ "$pg_sonde" = sanscron ]; then',
                '    pg_etape maj echec ' . self::shq(__('cron absent : installez cron (paquet cron ou cronie), le script de sonde partira tout seul', 'printgestion')),
                '  else',
                '    pg_etape maj echec ' . self::shq(__('script de sonde non posé, voir le journal', 'printgestion')),
                '  fi',
            ]
        );
    }

    /** Le nom du PC tel que l'agent le déclare (macOS : nom de l'ordinateur ; ailleurs : nom court). */
    private static function shellPosteLines(): array {
        return [
            'pg_poste() {',
            '  pg_nom_poste=""',
            '  if command -v scutil >/dev/null 2>&1; then pg_nom_poste=$(scutil --get ComputerName 2>/dev/null); fi',
            '  if [ -z "$pg_nom_poste" ]; then pg_nom_poste=$({ hostname 2>/dev/null || uname -n; } | cut -d. -f1); fi',
            '  printf "%s" "$pg_nom_poste"',
            '}',
        ];
    }

    /**
     * Consigne d'une sonde déjà posée : un seul fichier, lancé une fois sur le PC, qui pose le script de sonde,
     * retire l'ancienne tâche mensuelle et enregistre la sonde. $now : la mise à jour part au premier passage.
     * Windows : .bat (PowerShell après le marqueur, comme le fichier unique d'installation) ; Linux et macOS : .sh.
     * La clé qu'il porte vaut sept jours, pour cette sonde, jusqu'à son enregistrement.
     *
     * @return array ['ok' => bool, 'errors' => string[], 'content', 'filename', 'content_type']
     */
    public static function buildConsigne(Agent $agent, string $os, bool $now): array {
        if (!in_array($os, ['windows', 'linux', 'macos'], true)) {
            return ['ok' => false, 'errors' => [__('Système inconnu : fichier non généré.', 'printgestion')]];
        }
        $entities_id = (int) $agent->fields['entities_id'];
        $token = PluginPrintgestionAgenttoken::createEnroll($entities_id, $os, (int) $agent->getID(), $now);
        if ($token === null) {
            return ['ok' => false, 'errors' => [__('Clé d\'enregistrement non écrite : fichier non généré (détail dans le journal printgestion).', 'printgestion')]];
        }
        // Mise à jour automatique : ce que l'installation avait posé, sinon le réglage des nouvelles sondes.
        $report = PluginPrintgestionAgentreport::find($entities_id, PluginPrintgestionAgentsetting::getHostName($agent->fields));
        $auto   = $report !== null ? !empty($report['scheduled']) : (int) (PluginPrintgestionConfig::getInstance()->fields['agent_update_default'] ?? 1) === 1;
        $name   = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $agent->fields['name']), '-');
        $name   = $name !== '' ? $name : 'sonde-' . (int) $agent->getID();
        $date   = date('Y-m-d H:i');
        $ok_msg = $now
            ? __('Script de sonde posé : la mise à jour de l\'agent part tout de suite, son résultat s\'affiche dans GLPI (fiche de la sonde) d\'ici quelques minutes. Plus rien à lancer sur ce PC.', 'printgestion')
            : __('Script de sonde posé : la sonde rend compte à GLPI dès maintenant (fiche de la sonde). Plus rien à lancer sur ce PC.', 'printgestion');
        $ko_msg = __('Script de sonde non posé. Cause :', 'printgestion');

        if ($os === 'windows') {
            $marker = '#PG-SONDE-POWERSHELL';
            $lines  = array_merge(
                [
                    '@echo off',
                    'rem Consigne de la sonde ' . $name . ' (Print Gestion), generee le ' . $date . '.',
                    'rem Pose le script de sonde : mise a jour de GLPI Agent pilotee par GLPI, releve d etat des imprimantes.',
                    'rem Porte une cle valable 7 jours, pour cette sonde : a lancer sur son PC, puis a jeter.',
                    'title Print Gestion - script de sonde',
                ],
                PluginPrintgestionAgentsetting::buildAdminCheckLines(),
                [
                    'set "PGSELF=%~f0"',
                    'set "PGPS=%TEMP%\\printgestion-consigne-%RANDOM%.ps1"',
                    'powershell -NoProfile -ExecutionPolicy Bypass -Command "$m = \'' . substr($marker, 0, 8) . '\' + \'' . substr($marker, 8) . '\'; $t = [IO.File]::ReadAllText($env:PGSELF); $i = $t.IndexOf($m); if ($i -lt 0) { exit 1 }; [IO.File]::WriteAllText($env:PGPS, $t.Substring($i), [Text.Encoding]::UTF8)"',
                    'if not exist "%PGPS%" (',
                    '  echo PowerShell est necessaire pour ce fichier.',
                    '  pause',
                    '  exit /b 1',
                    ')',
                    'powershell -NoProfile -ExecutionPolicy Bypass -File "%PGPS%"',
                    'if "%ERRORLEVEL%"=="0" exit /b 0',
                    'echo.',
                    'echo Le fichier s est arrete avant la fin. Regarder la fiche de la sonde dans GLPI : si elle dit toujours',
                    'echo Ancien mecanisme, relancer ce meme fichier. Journal : %TEMP%\\PrintGestion',
                    'pause',
                    'exit /b 1',
                    '',
                    $marker,
                    '# Lu par PowerShell seulement : cmd s arrete avant (exit /b).',
                    '$script:Journal = Join-Path $env:TEMP ("PrintGestion\\consigne-" + (Get-Date -Format "yyyyMMdd-HHmmss") + ".log")',
                    'try { New-Item -ItemType Directory -Force -Path (Split-Path -Parent $script:Journal) | Out-Null } catch { }',
                    'function Journal($texte) { try { Add-Content -LiteralPath $script:Journal -Value ((Get-Date -Format "yyyy-MM-dd HH:mm:ss") + "  " + $texte) -Encoding UTF8 } catch { } }',
                    'function Avancement($texte, $pourcent, $note) { Write-Host $texte }',
                    'function Etape($cle, $etat, $note) { if ($etat -eq "ok") { Write-Host ("OK : " + $note) -ForegroundColor Green } elseif ($etat -eq "echec") { Write-Host ("ECHEC : " + $note) -ForegroundColor Red } }',
                    '# Le script temporaire s efface : PowerShell l a deja lu en entier, et il porte une cle.',
                    'try { if ($PSCommandPath) { Remove-Item -LiteralPath $PSCommandPath -Force -ErrorAction SilentlyContinue } } catch { }',
                    'Journal ' . self::psq('Consigne de la sonde ' . $name . ', generee le ' . $date),
                    '$avec_maj = $' . ($auto ? 'true' : 'false'),
                    '$script:consigne = $true',
                    '# Une seule execution a la fois sur ce PC, installation, retrait et script de sonde confondus.',
                    '$script:Verrou = New-Object System.Threading.Mutex($false, "Global\\PrintGestion-GLPI-Agent")',
                    '$pris = $false',
                    'try { $pris = $script:Verrou.WaitOne(0) } catch [System.Threading.AbandonedMutexException] { $pris = $true }',
                    'if (-not $pris) {',
                    '  Journal "Deja en cours sur ce PC : rien n a ete fait"',
                    '  Write-Host ' . self::psq(PluginPrintgestionAgentdeploy::ALREADY_RUNNING) . ' -ForegroundColor Yellow',
                    '  [void](Read-Host ' . self::psq(__('Entrée pour fermer', 'printgestion')) . ')',
                    '  exit 0',
                    '}',
                ],
                self::buildWindowsPoseLines($token, '$avec_maj'),
                [
                    'Write-Host ""',
                    'if ($script:sonde_ok -and $script:sonde_deja) { Write-Host ' . self::psq(self::alreadyText()) . ' -ForegroundColor Green }',
                    'elseif ($script:sonde_ok) { Write-Host ' . self::psq($ok_msg) . ' -ForegroundColor Green }',
                    'elseif ($script:sonde_encours) { Write-Host (' . self::psq(__('Attendez :', 'printgestion')) . ' + " " + $script:sonde_note) -ForegroundColor Yellow }',
                    'else { Write-Host (' . self::psq($ko_msg) . ' + " " + $script:sonde_note) -ForegroundColor Red }',
                    'Write-Host ("Journal : " + $script:Journal)',
                    'try { $script:Verrou.ReleaseMutex() } catch { }',
                    '[void](Read-Host ' . self::psq(__('Entrée pour fermer', 'printgestion')) . ')',
                    'exit 0',
                    '',
                ]
            );
            return [
                'ok'           => true,
                'errors'       => [],
                'content'      => implode("\r\n", $lines),
                'filename'     => 'SCRIPT-DE-SONDE-' . $name . '.bat',
                'content_type' => 'application/octet-stream',
            ];
        }

        $macos = $os === 'macos';
        $file  = 'script-de-sonde-' . $name . '.sh';
        $lines = array_merge(
            [
                '#!/bin/sh',
                '# Consigne de la sonde ' . $name . ' (Print Gestion), generee le ' . $date . '.',
                '# Pose le script de sonde : mise a jour de GLPI Agent pilotee par GLPI, releve d etat des imprimantes.',
                '# Porte une cle valable 7 jours, pour cette sonde : a lancer sur son PC, en root : sudo sh ' . $file,
                'if [ "$(id -u)" -ne 0 ]; then',
                '  echo "A lancer en root : sudo sh $0"',
                '  exit 1',
                'fi',
                $macos
                    ? 'if [ ! -x /Applications/GLPI-Agent/bin/perl ]; then echo "GLPI Agent introuvable sur ce Mac (/Applications/GLPI-Agent)."; exit 1; fi'
                    : 'if [ ! -d /usr/share/glpi-agent/lib ]; then echo "GLPI Agent introuvable sur ce poste (/usr/share/glpi-agent)."; exit 1; fi',
                'PG_JOURNAL=/var/tmp/printgestion-consigne-$(date +%Y%m%d-%H%M%S).log',
                'pg_journal() { printf "%s  %s\\n" "$(date "+%Y-%m-%d %H:%M:%S")" "$1" >> "$PG_JOURNAL"; }',
                'pg_etape() { case "$2" in ok) echo "OK : $3" ;; echec) echo "ECHEC : $3" ;; esac; }',
            ],
            self::shellPosteLines(),
            PluginPrintgestionAgentdeploy::buildShellLockLines([]),
            [
                '# Verrou rendu a la fin, Ctrl+C et terminal ferme compris.',
                'trap pg_liberer EXIT',
                'trap "exit 130" INT TERM HUP',
                'pg_journal ' . self::shq('Consigne de la sonde ' . $name . ', generee le ' . $date),
                'pg_maj=' . ($auto ? 'oui' : 'non'),
                'pg_consigne=oui',
                'pg_travail() {',
            ],
            self::buildShellPoseLines($token, $macos),
            [
                '}',
                'pg_travail',
                'echo',
                'if [ "$pg_sonde" = ok ] && [ "$pg_deja" = oui ]; then echo ' . self::shq(self::alreadyText()),
                'elif [ "$pg_sonde" = ok ]; then echo ' . self::shq($ok_msg),
                'elif [ "$pg_sonde" = encours ]; then echo ' . self::shq(__('Attendez :', 'printgestion')) . ' "$pg_sortie"',
                'else echo ' . self::shq($ko_msg) . ' "$pg_sortie (journal : $PG_JOURNAL)"; fi',
                '',
            ]
        );
        return [
            'ok'           => true,
            'errors'       => [],
            'content'      => implode("\n", $lines),
            'filename'     => $file,
            'content_type' => 'text/x-shellscript',
        ];
    }

    /** Lignes sh du fichier de retrait (Linux ou macOS). */
    public static function buildShellRemovalLines(bool $macos): array {
        return array_merge(
            ['# Script de sonde (1.0.3) : son lancement periodique, ses fichiers, sa cle.'],
            $macos
                ? [
                    'launchctl bootout system ' . self::MACOS_PLIST . ' 2>/dev/null || launchctl unload ' . self::MACOS_PLIST . ' 2>/dev/null',
                    'rm -f ' . self::MACOS_PLIST,
                ]
                : ['rm -f ' . self::LINUX_CRON],
            ['rm -rf ' . self::UNIX_DIR . ' ' . self::UNIX_LAUNCHER_OLD . ' ' . self::UNIX_LOG . ' ' . self::UNIX_LOG . '.old']
        );
    }
}
