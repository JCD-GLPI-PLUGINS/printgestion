#!/usr/bin/perl
# Print Gestion - script de sonde : mise a jour de GLPI Agent, releve d'etat des imprimantes, commandes de GLPI.
#
# Pose sur le PC d'une sonde par le fichier d'installation de Print Gestion (ou par la consigne de la sonde), lance
# par une tache planifiee (Windows), une ligne de cron.d (Linux) ou un service launchd (macOS), toutes les 30 minutes
# et au demarrage du PC. Il tourne avec le perl de GLPI Agent et ses propres modules : rien a installer en plus.
#
# Ce qu'il fait, et rien d'autre :
#  - il demande a GLPI ce qu'il attend de lui (front/probe.php, cle propre a cette sonde) ;
#  - la nuit (3 h, ou au premier passage apres une nuit manquee), il compare la version de l'agent a celle du parc ;
#    si GLPI le demande, il telecharge l'installeur officiel DEPUIS LE SERVEUR GLPI, controle sa taille et son
#    empreinte SHA-256, verifie que l'agent est au repos, puis rend la main au lanceur (code 10) qui installe et rend
#    compte ;
#  - au rythme choisi dans GLPI (toutes les heures par defaut), il lit l'etat des imprimantes que GLPI lui confie
#    (erreurs, alertes, texte de l'ecran, consommables) et l'envoie tel quel, en morceaux : c'est GLPI qui interprete.
#    Une imprimante qui ne repond pas ne bloque pas les autres ;
#  - il joue les commandes demandees depuis GLPI (tester ou capturer une imprimante, rapatrier son journal, relancer
#    GLPI Agent ou lui faire faire son inventaire), dans une liste fermee, et rend leur resultat ;
#  - quand le TAG de son entite a change dans GLPI, il pose le nouveau dans la configuration de GLPI Agent a la place de
#    l'ancien (jamais d'un autre), puis relance l'agent une fois, au repos. Au moindre doute, l'ancien TAG reste.
#
# Ses propres erreurs (GLPI injoignable, releve interrompu ou non recu, GLPI Agent arrete, nouvelle version refusee,
# erreur inattendue) vont dans une file, erreurs.json, envoyee a GLPI au debut du passage suivant et videe seulement
# quand GLPI l'a toute enregistree : rien ne se perd pendant une coupure. Ce que le script ne peut pas dire (perl
# introuvable, script arrete net), le lanceur le signale lui-meme. Signaler une erreur ne fait jamais echouer le
# passage : chaque ecriture de la file est protegee.
#
# Gros parc : un passage lance a son heure (:07, :37) attend de 0 a 10 minutes, toujours la meme duree pour une sonde
# (tiree de sa cle), pour que les sondes n'appellent pas GLPI toutes a la meme minute. Il attend avant de lire sa cle
# et son etat : une pose faite pendant l'attente est prise en compte, et l'interrompt.
#
# Le journal (sonde.log) reste court : un ennui qui dure (GLPI injoignable, sonde refusee, agent arrete) s'y ecrit a
# son debut, puis une fois par jour, et son retour a la normale ; l'etat que GLPI voit (agent, entite, imprimantes
# suivies, raison d'un zero) seulement quand il change ; un bilan de la veille au premier passage du jour.
#
# Aucun mot de passe dans ce fichier. La cle de la sonde est dans sonde.key, lisible par le seul compte systeme ; le
# dossier de la sonde n'est modifiable que par le systeme et les administrateurs.
# Les messages du journal sont en ASCII : il se lit dans n'importe quelle console.
#
# Codes de sortie (lus par le lanceur) : 0 passage normal, 250 erreur deja confiee a la file, 251 GLPI injoignable
# depuis plusieurs passages (le lanceur essaie de le dire par ses propres moyens), 10 installeur verifie et pret, 252
# premier passage d'une nouvelle version de ce script en erreur (le lanceur remet l'ancienne, comme apres un arret net).

use strict;
use warnings;

BEGIN {
    # Modules de l'agent : setup.pm du perl de l'agent sous Windows (perl\lib), dossier agent sous macOS, paquet
    # sous Linux. setup.pm pose ensuite les chemins de l'agent.
    unshift @INC, grep { -d $_ } ('/Applications/GLPI-Agent/agent', '/usr/share/glpi-agent/lib') unless $^O eq 'MSWin32';
    eval { require setup; setup->import(); 1 };
}

use Encode ();
use Fcntl qw(:flock);
use File::Path ();
use File::Spec;
use JSON::PP;
use Digest::SHA;
use POSIX ();

use constant SONDE_VERSION => 5;

# Chemins de l'agent poses par setup.pm (Windows, macOS) : son dossier d'etat (vardir).
our %setup;

my $WIN  = $^O eq 'MSWin32';
my $MAC  = $^O eq 'darwin';
my $DIR  = $WIN ? File::Spec->catdir($ENV{ProgramData} || 'C:\\ProgramData', 'PrintGestion') : '/var/lib/printgestion';
my $LOG  = $WIN ? File::Spec->catfile($DIR, 'sonde.log') : '/var/log/printgestion-sonde.log';
my $CFG  = File::Spec->catfile($DIR, 'sonde.cfg');
my $KEY  = File::Spec->catfile($DIR, 'sonde.key');
my $STATE = File::Spec->catfile($DIR, 'etat.json');
my $QUEUE = File::Spec->catfile($DIR, 'erreurs.json');
my $WORK = File::Spec->catdir($DIR, 'maj');
# Telechargement de l'installeur en cours (de la creation du dossier maj a l'ecriture de maj.json) : le fichier
# d'installation de GLPI ne touche a rien tant qu'elle est la, ni tant que maj.json attend le lanceur.
my $DOWNLOAD_MARK = File::Spec->catfile($WORK, 'telechargement.encours');
my $SCRIPT = File::Spec->catfile($DIR, 'printgestion-sonde.pl');
my $NEW    = "$SCRIPT.new";
# Marque posee par le lanceur quand il a remis l'ancien script en place apres l'arret net d'une nouvelle version.
my $ROLLBACK = File::Spec->catfile($DIR, 'sonde.retour');

# File d'erreurs bornee : la meme erreur se compte, elle ne s'ajoute pas.
my $QUEUE_MAX = 50;

# Bornes : un poste qui suit beaucoup d'imprimantes ne doit pas tourner indefiniment.
my $STATUS_BUDGET  = 20 * 60;
my $COMMAND_BUDGET = 5 * 60;
my $NIGHT_HOUR     = 3;
my $CATCH_UP       = 26 * 3600;
my $AGENT_PORT     = 62354;
# Passages de suite sans joindre GLPI avant que le lanceur essaie de le dire lui-meme (code 251).
my $FAILURES_SIGNAL = 3;
# Morceaux du releve : GLPI en donne la taille ; sinon celle-ci.
my $CHUNK_DEFAULT  = 100;
# Etalement des passages (gros parc) : chaque sonde decale son passage de 0 a 10 minutes, toujours de la meme duree
# (tiree de sa cle), pour que des centaines de PC n'appellent pas GLPI a la meme minute. Les passages sont prevus a
# :07 et :37 (tache Windows, cron Linux) ; jamais plus de 10 minutes apres : la verification de nuit (heure 3) ne
# change pas d'heure et le passage suivant ne se chevauche pas avec celui-ci.
my $SPREAD_MAX  = 600;
my $SLOT_MINUTE = 7;
# Fin du releve d'un passage lance a son heure, comptee depuis cette heure : la meme qu'avant l'etalement (20 minutes),
# les commandes (5 minutes) finissent donc toujours avant le passage suivant (30 minutes). Une sonde decalee de
# 10 minutes lit un peu moins d'imprimantes par passage ; les autres attendent le suivant (roulement).
my $PASS_END    = 20 * 60;

# Ce que ce passage a fait, ajoute au bilan du jour (etat.json) a la fin du passage.
my %TALLY;
# Heure limite du releve pour un passage lance a son heure (0 : aucune, seulement $STATUS_BUDGET).
my $status_deadline = 0;

my $JSON = JSON::PP->new->utf8->canonical;

# ---------------------------------------------------------------- journal

sub logline {
    my ($text) = @_;
    my $stamp = POSIX::strftime('%Y-%m-%d %H:%M:%S', localtime);
    if (-f $LOG && -s _ > 1024 * 1024) {
        rename $LOG, "$LOG.old";
    }
    # Quelques essais : sous Windows, un autre programme qui lit le journal au meme instant (copie, sauvegarde) peut en
    # bloquer l'ecriture un court moment.
    my $fh;
    foreach my $try (1 .. 5) {
        last if open $fh, '>>', $LOG;
        undef $fh;
        select(undef, undef, undef, 0.2);
    }
    if ($fh) {
        $text =~ s/[\r\n]+/ | /g;
        # Texte venu d'ailleurs (journal de l'installeur, message du serveur) : ecrit en UTF-8.
        utf8::encode($text) if utf8::is_utf8($text);
        print $fh "[$stamp] $text\n";
        close $fh;
    }
}

# Date et heure locales d'un horodatage, pour le journal.
sub stamp {
    my ($time) = @_;
    return POSIX::strftime('%Y-%m-%d %H:%M', localtime($time // time));
}

# Decalage de l'heure du PC sur UTC (UTC+01:00), calcule sans module : le bilan dit dans quelle heure le journal est
# ecrit (strftime %z ne le donne pas sous Windows).
sub tz_offset {
    my $now = time;
    my @l = localtime $now;
    my @g = gmtime $now;
    my $days = $l[7] - $g[7];
    $days = -1 if $days > 1;    # 31 decembre a l'heure du PC, 1er janvier en UTC
    $days = 1 if $days < -1;    # 1er janvier a l'heure du PC, 31 decembre en UTC
    my $minutes = $days * 1440 + ($l[2] - $g[2]) * 60 + ($l[1] - $g[1]);
    return sprintf('UTC%s%02d:%02d', $minutes < 0 ? '-' : '+', int(abs($minutes) / 60), abs($minutes) % 60);
}

# Un ennui qui dure (GLPI injoignable, sonde refusee, agent arrete) : une ligne a son debut, puis un rappel par jour
# au plus, au lieu d'une ligne a chaque passage qui chasserait le reste du journal. Compteurs dans etat.json.
sub trouble_on {
    my ($state, $name, $text) = @_;
    my $now = time;
    $state->{"${name}_passages"} = ($state->{"${name}_passages"} // 0) + 1;
    if (!$state->{"${name}_depuis"}) {
        $state->{"${name}_depuis"} = $now;
        $state->{"${name}_note"}   = $now;
        logline("$text.");
    } elsif (abs($now - ($state->{"${name}_note"} // 0)) >= 86400) {
        $state->{"${name}_note"} = $now;
        logline(sprintf('Toujours : %s (depuis le %s, %d passages).', $text, stamp($state->{"${name}_depuis"}), $state->{"${name}_passages"}));
    }
    return;
}

# Fin d'un ennui : une ligne qui dit combien de passages il a dure. Rien s'il n'y en avait pas.
sub trouble_off {
    my ($state, $name, $text) = @_;
    my $since = delete $state->{"${name}_depuis"};
    my $count = delete $state->{"${name}_passages"};
    delete $state->{"${name}_note"};
    logline(sprintf('%s apres %d passage(s) (depuis le %s).', $text, $count // 1, stamp($since))) if $since;
    return;
}

# ---------------------------------------------------------------- etalement des passages

# Secondes depuis l'heure prevue du passage en cours (:07 ou :37, heure du PC).
sub slot_elapsed {
    my ($time) = @_;
    my @t = localtime $time;
    return (($t[1] - $SLOT_MINUTE) % 30) * 60 + $t[0];
}

# Decalage propre a cette sonde, de 0 a $SPREAD_MAX secondes : tire de sa cle, le meme a chaque passage.
sub spread_offset {
    my ($key) = @_;
    return hex(substr(Digest::SHA::sha256_hex("etalement:$key"), 0, 6)) % ($SPREAD_MAX + 1);
}

# Attente avant ce passage : seulement dans les 10 minutes qui suivent :07 et :37 (heure du PC), et jamais au-dela de
# son decalage. Le script ne sait pas qui l'a lance : un lancement au demarrage du PC ou a la main dans ces 10 minutes
# attend aussi, a toute autre minute il part tout de suite. Pas d'attente juste apres l'enregistrement (le premier
# passage apres la pose part tout de suite). macOS : launchd ne lance pas a heure fixe, rien a etaler.
sub spread_wait {
    my ($key, $state, $now) = @_;
    return 0 if $MAC || !$state->{last_hello};
    return 0 if $state->{enrolled_at} && abs($now - $state->{enrolled_at}) < 3600;
    my $into = slot_elapsed($now);
    return 0 if $into > $SPREAD_MAX;
    my $wait = spread_offset($key) - $into;
    return $wait > 0 ? $wait : 0;
}

# L'attente elle-meme, par pas de 5 secondes : une pose faite pendant l'attente (fichier d'installation relance,
# consigne) l'interrompt, et le passage part tout de suite avec la nouvelle cle. La pose ecrit enrolled_at en dernier,
# apres la cle : sa presence dit que tout est en place. La tache Windows (IgnoreNew) ignore le lancement demande par la
# pose tant que ce passage attend : c'est lui qui le fait.
sub spread_sleep {
    my ($until, $start) = @_;
    # Jamais plus de $SPREAD_MAX secondes de sommeil en tout, quoi que fasse l'horloge du PC : reculee pendant l'attente
    # (synchronisation de l'heure), elle ne doit pas garder ce passage, et son verrou, des heures durant.
    my $rounds = int($SPREAD_MAX / 5) + 1;
    while ($rounds-- > 0) {
        my $left = $until - time;
        last if $left <= 0;
        sleep($left > 5 ? 5 : $left);
        my $enrolled = read_json($STATE)->{enrolled_at} // 0;
        return 'pose' if !ref $enrolled && $enrolled =~ /^\d+$/ && $enrolled >= $start;
    }
    return 'fin';
}

# ---------------------------------------------------------------- bilan et etat

# Bilan de la veille : une ligne au premier passage d'un nouveau jour (heure du PC). Les compteurs sont dans
# etat.json, ajoutes a la fin de chaque passage.
sub daily_summary {
    my ($state, $key) = @_;
    my $today = POSIX::strftime('%Y-%m-%d', localtime);
    my $b = ref $state->{bilan} eq 'HASH' ? $state->{bilan} : {};
    return if ($b->{date} // '') eq $today;
    if ($b->{date} && ($b->{passages} // 0) > 0) {
        my $offset = spread_offset($key);
        logline(sprintf('Bilan du %s : %d passage(s), GLPI joint %d fois, %d releve(s) d etat (%d lecture(s) reussie(s) sur %d), %d commande(s), %d erreur(s) mise(s) en file ; heure du PC %s, %s, script %d.',
            $b->{date}, $b->{passages} // 0, $b->{joint} // 0, $b->{releves} // 0, $b->{lues} // 0, $b->{lectures} // 0,
            $b->{commandes} // 0, $b->{erreurs} // 0, tz_offset(),
            $MAC ? 'passages a intervalle fixe (macOS)' : sprintf('passages decales de %d min %02d s', int($offset / 60), $offset % 60), SONDE_VERSION));
    }
    $state->{bilan} = { date => $today };
    return;
}

# Ce que GLPI sait de la sonde (reponse de GLPI 1.0.4 et plus) : une ligne quand cela change, numeros seulement.
sub note_state {
    my ($state, $etat) = @_;
    return unless ref $etat eq 'HASH';
    my %e = map { $_ => (defined $etat->{$_} && !ref $etat->{$_} ? $etat->{$_} : '') } qw(agent entite suivies raison texte);
    my $sig = join '|', @e{qw(agent entite suivies raison)};
    return if $sig eq ($state->{etat_sig} // '');
    $state->{etat_sig} = $sig;
    my $where = $e{entite} =~ /^\d+$/ ? " (entite GLPI $e{entite})" : '';
    (my $why = $e{texte}) =~ s/[.\s]+$//;
    if ($e{agent} !~ /^[1-9]\d*$/) {
        logline("Etat : agent GLPI de ce PC pas encore connu$where : rien a relever tant que GLPI ne l a pas rattache (premier inventaire du PC).");
    } elsif ($e{raison} ne '' || $e{suivies} !~ /^[1-9]\d*$/) {
        logline("Etat : agent GLPI $e{agent}$where ; GLPI ne me confie aucune imprimante" . ($why ne '' ? " : $why" : '') . '.');
    } else {
        logline("Etat : agent GLPI $e{agent}$where ; $e{suivies} imprimante(s) suivie(s).");
    }
    return;
}

# ---------------------------------------------------------------- fichiers

sub read_file {
    my ($path) = @_;
    open my $fh, '<:raw', $path or return undef;
    local $/;
    my $content = <$fh>;
    close $fh;
    return $content;
}

sub write_file {
    my ($path, $content) = @_;
    my $tmp = "$path.tmp";
    open my $fh, '>:raw', $tmp or return 0;
    print $fh $content;
    close $fh or return 0;
    unlink $path if $WIN && -e $path;
    return rename $tmp, $path;
}

sub read_json {
    my ($path) = @_;
    my $raw = read_file($path);
    return {} unless defined $raw && $raw ne '';
    my $data = eval { $JSON->decode($raw) };
    return ref $data eq 'HASH' ? $data : {};
}

sub write_json {
    my ($path, $data) = @_;
    return write_file($path, $JSON->encode($data));
}

sub sha_file {
    my ($path) = @_;
    return '' unless -f $path;
    return eval { Digest::SHA->new(256)->addfile($path, 'b')->hexdigest } // '';
}

# Les dernieres lignes d'un fichier texte (journal) : $max au plus.
sub tail_lines {
    my ($path, $max) = @_;
    my $raw = read_file($path);
    return () unless defined $raw && $raw ne '';
    my @lines = split /\r?\n/, $raw;
    return @lines > $max ? @lines[-$max .. -1] : @lines;
}

# ---------------------------------------------------------------- dossier de la sonde

# Le dossier de la sonde n'est modifiable que par le systeme et les administrateurs. Sous Windows, ProgramData laisse
# tout utilisateur y creer des fichiers et des dossiers : un nouveau script ou une commande d'installation deposes
# la seraient lances avec les droits du systeme. Les droits sont donc reposes a chaque passage (SID, pas les noms
# traduits) ; la cle garde les siens (systeme et administrateurs seulement).
# Les droits ne se reposent qu'avec ceux du systeme ou d'un administrateur eleve (tache planifiee, fichier
# d'installation) : un autre compte qui les reposerait se fermerait la porte de son propre dossier.
my $can_secure;
sub can_secure {
    return 1 unless $WIN;
    if (!defined $can_secure) {
        my $out = `whoami.exe /user /groups 2>&1` // '';
        $can_secure = $out =~ /S-1-5-18\b|S-1-16-12288\b|S-1-16-16384\b/ ? 1 : 0;
    }
    return $can_secure;
}

# Vrai si les droits ont ete reposes (faux sans les droits du systeme ou d'un administrateur eleve).
sub secure_dir {
    my ($full) = @_;
    return 0 unless can_secure();
    if ($WIN) {
        my $q = '"' . $DIR . '"';
        `icacls.exe $q /setowner *S-1-5-32-544 /C /Q 2>&1`;
        `icacls.exe $q /inheritance:r /grant:r *S-1-5-18:(OI)(CI)F *S-1-5-32-544:(OI)(CI)F *S-1-5-32-545:(OI)(CI)RX /C /Q 2>&1`;
        # Chaque fichier repris une fois par jour (et au premier passage) : apres le premier passage, plus personne
        # d'autre ne peut rien y creer.
        if ($full && opendir my $dh, $DIR) {
            foreach my $name (grep { $_ ne '.' && $_ ne '..' } readdir $dh) {
                my $path = File::Spec->catfile($DIR, $name);
                my $p = '"' . $path . '"';
                if ($name eq 'sonde.key') {
                    `icacls.exe $p /setowner *S-1-5-32-544 /C /Q 2>&1`;
                    protect($path);
                } else {
                    # Droits propres retires, proprietaire repris : seuls ceux du dossier comptent.
                    `icacls.exe $p /setowner *S-1-5-32-544 /T /C /Q 2>&1`;
                    `icacls.exe $p /reset /T /C /Q 2>&1`;
                }
            }
            closedir $dh;
        }
    } else {
        chmod 0700, $DIR;
    }
    return 1;
}

# ---------------------------------------------------------------- erreurs de la sonde

sub read_queue {
    my $data = read_json($QUEUE);
    return ref $data->{events} eq 'ARRAY' ? $data->{events} : [];
}

# Texte d'une erreur, lisible par GLPI : les messages de Windows (reseau, systeme) arrivent en cp1252, le reste en
# UTF-8.
sub error_text {
    my ($text) = @_;
    return '' unless defined $text;
    return $text if utf8::is_utf8($text);
    my $copy = $text;
    my $decoded = eval { Encode::decode('UTF-8', $copy, Encode::FB_CROAK) };
    return $decoded if defined $decoded;
    return Encode::decode($WIN ? 'cp1252' : 'ISO-8859-1', $text);
}

# Une erreur de plus dans la file : GLPI la recoit au debut du passage suivant. Jamais bloquant : une file illisible
# repart vide, une file non ecrite ne fait perdre que cette erreur-la (elle reste dans le journal).
sub queue_error {
    my ($source, $code, $message, $details) = @_;
    $TALLY{erreurs}++;
    eval {
        $message = error_text($message);
        $details = error_text($details);
        my $queue = read_queue();
        my $now   = time;
        my ($same) = grep { ref $_ eq 'HASH' && ($_->{source} // '') eq $source && ($_->{code} // '') eq $code } @$queue;
        if ($same) {
            $same->{count}   = ($same->{count} // 1) + 1;
            $same->{last}    = $now;
            $same->{message} = substr($message // '', 0, 250);
            $same->{details} = substr($details // '', 0, 1000) if defined $details && $details ne '';
        } else {
            shift @$queue while @$queue >= $QUEUE_MAX;
            push @$queue, { source => $source, code => $code, message => substr($message // '', 0, 250),
                details => substr($details // '', 0, 1000), first => $now, last => $now, count => 1 };
        }
        write_json($QUEUE, { events => $queue }) or die "file non ecrite\n";
        1;
    } or logline("Erreur non mise en file pour GLPI ($source / $code) : " . ($@ // ''));
    return;
}

# La file envoyee a GLPI, videe seulement quand il a tout enregistre. Faux si elle attend encore.
sub flush_queue {
    my ($cfg, $key) = @_;
    my $queue = eval { read_queue() } // [];
    return 1 unless @$queue;
    my ($code, $data, $status) = eval { api('report', { events => $queue }, cfg => $cfg, key => $key) };
    if ($data && $data->{ok} && ($data->{received} // -1) == scalar @$queue) {
        unlink $QUEUE;
        # Une ligne seulement quand des erreurs attendaient d'un passage precedent (GLPI de retour) : une erreur de ce
        # passage-ci, envoyee aussitot (agent arrete qui dure), a deja sa ligne d'ennui et compte dans le bilan du jour.
        logline(sprintf('%d erreur(s) de la sonde transmise(s) a GLPI.', scalar @$queue))
            if grep { ref $_ eq 'HASH' && ($_->{first} // 0) =~ /^\d+$/ && ($_->{first} // 0) < $^T } @$queue;
        return 1;
    }
    return 0;
}

# La cle ne doit etre lisible que par le compte systeme : SYSTEM et Administrateurs (SID, pas les noms traduits)
# sous Windows, root sous Linux et macOS.
sub protect {
    my ($path) = @_;
    if ($WIN) {
        # Meme regle que pour le dossier : pas sans les droits du systeme ou d'un administrateur eleve.
        return unless can_secure();
        my $quoted = '"' . $path . '"';
        `icacls.exe $quoted /inheritance:r /grant:r *S-1-5-18:F *S-1-5-32-544:F 2>&1`;
    } else {
        chmod 0600, $path;
    }
}

# ---------------------------------------------------------------- identite du poste

sub agent_version {
    return eval { require GLPI::Agent::Version; $GLPI::Agent::Version::VERSION } // '';
}

# Le numero seul, comme GLPI le lit : sous Linux l'agent se dit "1.21-1" (version du paquet), ailleurs "1.21".
sub version_number {
    my ($version) = @_;
    $version //= '';
    return $version =~ /(\d+(?:\.\d+)+)/ ? $1 : $version;
}

# Identifiant de l'agent (deviceid), tel qu'il le donne a GLPI : lu dans son fichier d'etat, en lecture seule. C'est
# lui qui rattache la sonde a son agent dans GLPI ; le nom du PC (15 caracteres au plus sous Windows) ne suffit pas
# toujours.
sub agent_deviceid {
    my $config = agent_config();
    my @dirs = grep { defined $_ && $_ ne '' && -d $_ }
        ($config ? $config->{vardir} : undef, $setup{vardir}, '/var/lib/glpi-agent', '/Applications/GLPI-Agent/var');
    foreach my $dir (@dirs) {
        my $data = eval {
            require GLPI::Agent::Storage;
            GLPI::Agent::Storage->new(directory => $dir, read_only => 1)->restore(name => 'GLPI-Agent');
        };
        return $data->{deviceid} if ref $data eq 'HASH' && defined $data->{deviceid} && $data->{deviceid} ne '';
    }
    return '';
}

# Le nom du PC maintenant, comme le fichier d'installation l'avait lu : un PC renomme se fait reconnaitre sous son
# nouveau nom. Windows : nom court (COMPUTERNAME) ; macOS : nom de l'ordinateur ; ailleurs : nom court du poste.
sub live_computer {
    my ($cfg) = @_;
    my $name = '';
    if ($WIN) {
        $name = $ENV{COMPUTERNAME} // '';
    } elsif ($MAC) {
        $name = `scutil --get ComputerName 2>/dev/null` // '';
    }
    if ($name eq '' && !$WIN) {
        $name = `hostname 2>/dev/null` // '';
        $name =~ s/\..*$//s;
    }
    $name =~ s/[\r\n"\\]+//g;
    $name =~ s/^\s+|\s+$//g;
    return $name ne '' ? $name : ($cfg->{computer} // '');
}

sub platform {
    return 'windows' if $WIN;
    return 'macos' if $MAC;
    return 'linux';
}

# Fichier officiel attendu pour ce poste : macOS en a deux, un par puce.
sub asset {
    return 'windows' if $WIN;
    return 'linux' unless $MAC;
    my $arch = `uname -m 2>/dev/null` // '';
    return $arch =~ /arm64/ ? 'macos-arm64' : 'macos-x86_64';
}

my $agent_config;

# Configuration de l'agent (registre sous Windows, fichiers ailleurs) : certificats, proxy, port de son interface.
sub agent_config {
    $agent_config //= eval { require GLPI::Agent::Config; GLPI::Agent::Config->new(options => {}) } // 0;
    return $agent_config || undef;
}

# ---------------------------------------------------------------- HTTP

my ($client, $client_kind);
my $non_json_logged = 0;

# Le client HTTP de l'agent : memes certificats, meme proxy, meme verification que l'agent lui-meme. A defaut
# (module absent ou change), LWP seul, avec la verification par defaut d'IO::Socket::SSL.
sub http {
    return $client if $client;
    my $config = agent_config();
    $client = eval {
        require GLPI::Agent::Logger;
        require GLPI::Agent::HTTP::Client;
        my $logger = GLPI::Agent::Logger->new(logger => ['File'], logfile => $LOG, 'logfile-maxsize' => 1);
        GLPI::Agent::HTTP::Client->new(logger => $logger, config => ($config // {}), timeout => 120);
    };
    if ($client) {
        $client_kind = 'agent';
        return $client;
    }
    require LWP::UserAgent;
    $client = LWP::UserAgent->new(timeout => 120, agent => 'PrintGestion-sonde/' . SONDE_VERSION);
    $client->env_proxy();
    $client_kind = 'lwp';
    return $client;
}

sub request {
    my ($method, $action, $payload, %opt) = @_;
    require HTTP::Request;
    my $cfg = $opt{cfg};
    my $url = ($opt{endpoint} // $cfg->{endpoint}) . '?a=' . $action . ($opt{query} // '');
    my $body = defined $payload ? $JSON->encode($payload) : undef;
    my $res;
    # Une redirection (http -> https, serveur deplace) est suivie une fois, avec la meme methode et le meme corps :
    # LWP changerait un POST en GET, que la page refuse.
    foreach my $try (1 .. 2) {
        my $req = HTTP::Request->new($method => $url);
        $req->header('X-PrintGestion-Key' => $opt{key}) if defined $opt{key};
        $req->header('X-PrintGestion-Enroll' => $opt{enroll}) if defined $opt{enroll};
        $req->header('User-Agent' => 'PrintGestion-sonde/' . SONDE_VERSION);
        if (defined $body) {
            $req->header('Content-Type' => 'application/json');
            $req->content($body);
        }
        my $ua = http();
        $res = $client_kind eq 'agent'
            ? $ua->request($req, $opt{file}, undef, $opt{timeout})
            : $ua->request($req, $opt{file});
        my $location = $res->header('Location') // '';
        last unless $try == 1 && $res->code =~ /^30[12378]$/ && $location =~ m{^https?://}i;
        my ($from_host) = $url =~ m{^https?://([^/:?]+)}i;
        my ($to_host)   = $location =~ m{^https?://([^/:?]+)}i;
        last unless defined $from_host && defined $to_host && lc $from_host eq lc $to_host;
        logline("GLPI redirige la sonde vers $location : suivi.");
        $url = $location;
    }
    my $content = $opt{file} ? '' : ($res->decoded_content(charset => 'none') // '');
    # Telechargement coupe en route : LWP garde le code 200 mais le note dans ces en-tetes.
    my $aborted = ($res->header('X-Died') // '') ne '' || ($res->header('Client-Aborted') // '') ne '';
    # Reponse faite par LWP lui-meme (connexion impossible, delai depasse) : GLPI n'a rien repondu.
    my $internal = ($res->header('Client-Warning') // '') eq 'Internal response' ? 1 : 0;
    return ($res->code, $content, $res->status_line, $aborted, $internal);
}

# Appel de la page de GLPI : la reponse est du JSON, refus compris (" cle refusee ").
sub api {
    my ($action, $payload, %opt) = @_;
    my ($code, $body, $status, undef, $internal) = request('POST', $action, $payload, %opt);
    my $data = $body =~ /^\s*\{/ ? eval { $JSON->decode($body) } : undef;
    # GLPI injoignable : rien a lire, la cause est dans la ligne d'ennui du passage (une seule pour toute la coupure).
    if (ref $data ne 'HASH' && $body ne '' && !$internal && !$non_json_logged) {
        # Une page de maintenance, une redirection vers la connexion, un avertissement PHP avant le JSON : le debut de
        # la reponse dit lequel.
        my $start = substr($body, 0, 200);
        $start =~ s/[^\x20-\x7E]+/ /g;
        logline("Reponse de GLPI illisible pour $action (code $code) : $start");
        $non_json_logged = 1;
    }
    return ($code, ref $data eq 'HASH' ? $data : undef, $status);
}

# ---------------------------------------------------------------- agent au repos

# Adresse de l'interface locale de l'agent : celle de sa configuration (httpd-ip), sinon 127.0.0.1.
sub agent_address {
    my $config = agent_config();
    my $port = $AGENT_PORT;
    $port = $config->{'httpd-port'} if $config && $config->{'httpd-port'} && $config->{'httpd-port'} =~ /^\d+$/;
    my $ip = $config && $config->{'httpd-ip'} && $config->{'httpd-ip'} =~ /^\d{1,3}(?:\.\d{1,3}){3}$/ && $config->{'httpd-ip'} ne '0.0.0.0'
        ? $config->{'httpd-ip'} : '127.0.0.1';
    return ($ip, $port);
}

sub agent_idle {
    my ($ip, $port) = agent_address();
    require LWP::UserAgent;
    my $ua = LWP::UserAgent->new(timeout => 10);
    $ua->no_proxy($ip);
    my $res = $ua->get("http://$ip:$port/status");
    return (0, "agent injoignable sur $ip:$port") unless $res->is_success;
    my $text = $res->decoded_content // '';
    return $text =~ /waiting/ ? (1, '') : (0, 'agent occupe (' . substr($text, 0, 60) . ')');
}

# Journal de GLPI Agent sur ce PC : celui de sa configuration, sinon l'emplacement que posent les installeurs.
sub agent_log {
    my $config = agent_config();
    my @paths = ($config && $config->{logfile} ? $config->{logfile} : ());
    push @paths, $WIN ? map { "$_\\GLPI-Agent\\logs\\glpi-agent.log" } grep { $_ } @ENV{qw(ProgramW6432 ProgramFiles)}
        : ('/var/log/glpi-agent.log', '/var/log/glpi-agent/glpi-agent.log');
    for my $path (@paths) {
        return $path if -f $path;
    }
    return $paths[0] // '';
}

# Ligne d'un journal de l'agent sans mot de passe ni jeton : elle part vers GLPI, ou le support la lit.
sub mask_secrets {
    my ($line) = @_;
    $line =~ s{(://)[^/\s:\@]+:[^/\s\@]+\@}{$1***\@}g;
    $line =~ s/((?:pass(?:word|phrase|wd)?|secret|token|authorization|community)["']?\s*(?:=>|[=:])\s*)(?:(?:basic|bearer)\s+)?["']?[^\s"',;]+["']?/$1***/gi;
    return $line;
}

# GLPI Agent repond-il sur ce PC (service lance), au repos ou au travail ? Interface locale coupee par sa
# configuration (no-httpd) : on ne peut pas savoir, on ne dit rien (undef).
sub agent_reachable {
    my $config = agent_config();
    return undef if $config && $config->{'no-httpd'};
    my ($idle, $why) = eval { agent_idle() };
    return undef unless defined $idle;
    return $idle || ($why // '') !~ /injoignable/ ? 1 : 0;
}

# ---------------------------------------------------------------- SNMP

# Texte rendu par Net::SNMP : en hexadecimal (0x...) des qu'un octet n'est pas imprimable. On le ramene a son
# texte, en UTF-8 si c'en est, sinon en Latin-1 (vieux micrologiciels).
sub snmp_text {
    my ($value) = @_;
    return '' unless defined $value;
    my $bytes = $value =~ /^0x((?:[0-9a-fA-F]{2})+)$/ ? pack('H*', $1) : $value;
    $bytes =~ s/\x00+$//;
    my $text = eval { Encode::decode('UTF-8', $bytes, Encode::FB_CROAK) };
    $text = Encode::decode('ISO-8859-1', $bytes) unless defined $text;
    $text =~ s/[\x00-\x1F\x7F]+/ /g;
    $text =~ s/^\s+|\s+$//g;
    return substr($text, 0, 255);
}

# Octets d'une chaine binaire, en hexadecimal : hrPrinterDetectedErrorState arrive en 0x... ou, si ses octets sont
# imprimables, en clair.
sub snmp_hex {
    my ($value) = @_;
    return '' unless defined $value && $value ne '';
    return lc $1 if $value =~ /^0x((?:[0-9a-fA-F]{2})+)$/;
    return unpack('H*', $value);
}

# TimeTicks en secondes. La sonde les demande bruts (centiemes) ; en secours, les quatre formes que Net::SNMP
# ecrit selon la duree : "41 days, 16:00:00.00", "5 hours, 12:30.00", "3 minutes, 12.50", "3.41 seconds".
sub snmp_ticks {
    my ($value) = @_;
    return undef unless defined $value;
    $value =~ s/^\s+|\s+$//g;
    return int($value / 100) if $value =~ /^\d+$/;
    my ($d, $h, $m, $s) = (0, 0, 0, 0);
    if ($value =~ /^(\d+) days?, (\d+):(\d+):([\d.]+)$/) {
        ($d, $h, $m, $s) = ($1, $2, $3, $4);
    } elsif ($value =~ /^(\d+) hours?, (\d+):([\d.]+)$/) {
        ($h, $m, $s) = ($1, $2, $3);
    } elsif ($value =~ /^(\d+) minutes?, ([\d.]+)$/) {
        ($m, $s) = ($1, $2);
    } elsif ($value =~ /^([\d.]+) seconds?$/) {
        $s = $1;
    } elsif ($value =~ /^(\d+):(\d{2}):(\d{2})(?:\.[0-9]+)?$/) {
        ($h, $m, $s) = ($1, $2, $3);
    } else {
        return undef;
    }
    return $d * 86400 + $h * 3600 + $m * 60 + int($s);
}

sub snmp_int {
    my ($value) = @_;
    return defined $value && $value =~ /^-?\d+$/ ? int($value) : undef;
}

# Communautes de la ToolBox de l'agent (scan local, sans GLPI Inventory) : GLPI ne les connait pas, le poste si.
my $toolbox_communities;
sub toolbox_communities {
    return @$toolbox_communities if $toolbox_communities;
    $toolbox_communities = [];
    my $config = agent_config();
    my $dir = $config && $config->can('confdir') ? $config->confdir() : undef;
    my $file = $dir ? File::Spec->catfile($dir, 'toolbox.yaml') : undef;
    if ($file && -f $file && eval { require YAML::Tiny; 1 }) {
        my $yaml = eval { YAML::Tiny->read($file) };
        my $credentials = $yaml && ref $yaml->[0] eq 'HASH' ? $yaml->[0]{credentials} : undef;
        if (ref $credentials eq 'HASH') {
            foreach my $name (sort keys %$credentials) {
                my $c = $credentials->{$name};
                next unless ref $c eq 'HASH' && ($c->{type} // 'snmp') eq 'snmp' && defined $c->{community} && $c->{community} ne '';
                push @$toolbox_communities, $c->{community} unless grep { $_ eq $c->{community} } @$toolbox_communities;
            }
        }
    }
    return @$toolbox_communities;
}

sub open_snmp {
    my ($printer) = @_;
    my %base = (hostname => $printer->{ip}, port => $printer->{port} || 161, timeout => 3, retries => 1);
    my @tries;
    if (($printer->{version} // '') eq '3') {
        my %v3 = (%base, version => '3');
        $v3{$_} = $printer->{$_} for grep { defined $printer->{$_} && $printer->{$_} ne '' }
            qw(username authprotocol authpassword privprotocol privpassword);
        @tries = (\%v3);
    } elsif (defined $printer->{community} && $printer->{community} ne '') {
        @tries = ({ %base, version => $printer->{version} || '2c', community => $printer->{community} });
    } else {
        # GLPI ne connait pas d'identifiant pour cette imprimante : ceux de la ToolBox du poste (trois au plus), puis
        # " public ". Une communaute fausse ne repond pas : chaque essai coute son delai.
        my @communities = (toolbox_communities())[0 .. 2];
        foreach my $community ((grep { defined } @communities), 'public') {
            push @tries, { %base, version => '2c', community => $community }, { %base, version => '1', community => $community };
        }
    }
    my $error = 'pas de reponse';
    require GLPI::Agent::SNMP::Live;
    foreach my $params (@tries) {
        my $snmp = eval { GLPI::Agent::SNMP::Live->new(%$params) };
        if (!$snmp) {
            $error = 'session SNMP impossible : ' . ($@ // '');
            next;
        }
        return ($snmp, '') if eval { $snmp->testSession(); 1 };
        $error = $@ // 'pas de reponse';
        $error =~ s/\s+$//;
    }
    return (undef, $error);
}

sub read_printer {
    my ($printer) = @_;
    my %out = (id => $printer->{id}, ip => $printer->{ip}, ok => JSON::PP::false);
    my $started = time;
    my ($snmp, $error) = open_snmp($printer);
    if (!$snmp) {
        $out{error} = $error ne '' ? $error : 'pas de reponse';
        return \%out;
    }
    $out{ok}     = JSON::PP::true;
    # Durees brutes (centiemes) plutot que le texte de Net::SNMP, qui change de forme selon leur longueur.
    eval { $snmp->{session}->translate([-timeticks => 0]) if $snmp->{session} && $snmp->{session}->can('translate'); 1 };
    $out{uptime} = snmp_ticks(scalar $snmp->get('.1.3.6.1.2.1.1.3.0'));
    $out{serial} = snmp_text(scalar $snmp->get('.1.3.6.1.2.1.43.5.1.1.17.1'));

    # Index de l'imprimante dans Host-Resources : le premier qui porte un hrPrinterStatus (1 presque toujours).
    my $status = $snmp->walk('.1.3.6.1.2.1.25.3.5.1.1') // {};
    my ($index) = sort { $a <=> $b } grep { /^\d+$/ } keys %$status;
    if (defined $index) {
        $out{hr} = {
            printer => snmp_int($status->{$index}),
            device  => snmp_int(scalar $snmp->get(".1.3.6.1.2.1.25.3.2.1.5.$index")),
            errors  => snmp_hex(scalar $snmp->get(".1.3.6.1.2.1.25.3.5.1.2.$index")),
        };
    }

    # Table des alertes de l'imprimante (Printer-MIB, prtAlertTable) : ce qu'elle signale en ce moment.
    my $alerts = $snmp->walk('.1.3.6.1.2.1.43.18.1.1') // {};
    my %rows;
    foreach my $oid (keys %$alerts) {
        next unless $oid =~ /^(\d+)\.(\d+\.\d+)$/;
        $rows{$2}{$1} = $alerts->{$oid};
    }
    my @alerts;
    foreach my $key (sort keys %rows) {
        my $row = $rows{$key};
        my $at  = snmp_ticks($row->{9});
        push @alerts, {
            i     => $key,
            sev   => snmp_int($row->{2}),
            train => snmp_int($row->{3}),
            grp   => snmp_int($row->{4}),
            grpi  => snmp_int($row->{5}),
            loc   => snmp_int($row->{6}),
            code  => snmp_int($row->{7}),
            desc  => snmp_text($row->{8}),
            age   => defined $at && defined $out{uptime} && $out{uptime} >= $at ? $out{uptime} - $at : undef,
        };
        last if @alerts >= 50;
    }
    $out{alerts} = \@alerts;

    # Texte de l'ecran de l'imprimante, ligne par ligne.
    my $console = $snmp->walk('.1.3.6.1.2.1.43.16.5.1.2') // {};
    $out{console} = [
        grep { $_ ne '' }
        map { snmp_text($console->{$_}) }
        sort { my @x = split /\./, $a; my @y = split /\./, $b; ($x[0] <=> $y[0]) || (($x[1] // 0) <=> ($y[1] // 0)) }
        keys %$console
    ];
    splice @{$out{console}}, 8 if @{$out{console}} > 8;

    # Table des consommables, telle quelle : GLPI y retrouve ce que l'inventaire n'a pas su ranger.
    my $supplies = $snmp->walk('.1.3.6.1.2.1.43.11.1.1') // {};
    my %sup;
    foreach my $oid (keys %$supplies) {
        next unless $oid =~ /^(\d+)\.(\d+\.\d+)$/;
        $sup{$2}{$1} = $supplies->{$oid};
    }
    my @supplies;
    foreach my $key (sort { my @x = split /\./, $a; my @y = split /\./, $b; ($x[0] <=> $y[0]) || ($x[1] <=> $y[1]) } keys %sup) {
        my $row = $sup{$key};
        push @supplies, {
            i     => $key,
            class => snmp_int($row->{4}),
            type  => snmp_int($row->{5}),
            desc  => snmp_text($row->{6}),
            unit  => snmp_int($row->{7}),
            max   => snmp_int($row->{8}),
            level => snmp_int($row->{9}),
        };
        last if @supplies >= 40;
    }
    $out{supplies} = \@supplies;
    $out{ms} = (time - $started) * 1000;
    return \%out;
}

# ---------------------------------------------------------------- commandes

sub load_identity {
    my $cfg = read_json($CFG);
    my $key = read_file($KEY) // '';
    $key =~ s/\s+//g;
    return ($cfg, $key);
}

sub hello_payload {
    my ($cfg, %extra) = @_;
    return {
        computer  => live_computer($cfg),
        platform  => platform(),
        asset     => asset(),
        agent     => agent_version(),
        deviceid  => agent_deviceid(),
        sonde     => SONDE_VERSION,
        sonde_sha => sha_file($SCRIPT),
        %extra,
    };
}

# Enregistrement aupres de GLPI, une fois, a l'installation : la cle a usage unique du fichier d'installation est
# echangee contre la cle de cette sonde, qui ne quitte plus le poste.
sub cmd_enroll {
    my $token = $ENV{PG_ENROLL} // '';
    my ($cfg) = load_identity();
    if (!$cfg->{endpoint} || $token eq '') {
        print "ERREUR configuration absente\n";
        return 1;
    }
    secure_dir(1);
    # Le meme fichier relance sur ce PC : sa cle a deja servi, ici meme, et la sonde repond avec la sienne. Rien a
    # refaire, et surtout pas une erreur : la cle a usage unique serait refusee.
    my $token_sha = Digest::SHA::sha256_hex($token);
    my (undef, $known) = load_identity();
    if ((read_json($STATE)->{enroll_sha} // '') eq $token_sha && $known =~ /^[0-9a-f]{64}$/) {
        my (undef, $answer) = api('hello', hello_payload($cfg, probe_only => 1), cfg => $cfg, key => $known);
        if ($answer && $answer->{ok}) {
            logline('Fichier deja utilise sur ce PC : sonde deja enregistree, rien a refaire.');
            print "OK deja enregistree avec ce fichier\n";
            return 0;
        }
    }
    my ($code, $data, $status) = api('enroll', hello_payload($cfg, auto => ($ENV{PG_AUTO} // '1') eq '1' ? 1 : 0), cfg => $cfg, enroll => $token,
        # Sonde deja en place : sa cle prouve que c'est le meme PC, meme renomme depuis son dernier inventaire.
        $known =~ /^[0-9a-f]{64}$/ ? (key => $known) : ());
    if (!$data || !$data->{ok} || ($data->{key} // '') !~ /^[0-9a-f]{64}$/) {
        my $why = $data && $data->{error} ? $data->{error} : $status;
        logline("Enregistrement refuse par GLPI : $why");
        print "ERREUR $why\n";
        return 1;
    }
    if (!write_file($KEY, $data->{key} . "\n")) {
        logline("Cle de la sonde non ecrite dans $KEY");
        print "ERREUR cle non ecrite\n";
        return 1;
    }
    protect($KEY);
    # La verification de version part d'ici : le premier passage ne met pas a jour un agent en retard. Ce sera la
    # nuit, ou tout de suite si GLPI le demande (bouton "Mettre a jour maintenant", consigne "et mettre a jour").
    my $state = read_json($STATE);
    $state->{last_check}  = time;
    $state->{enroll_sha}  = $token_sha;
    # Le premier passage apres la pose n'attend pas son tour d'etalement ; la ligne d'etat repart de zero.
    $state->{enrolled_at} = time;
    delete $state->{etat_sig};
    write_json($STATE, $state);
    # GLPI 1.0.4 et plus dit dans quelle entite la sonde est enregistree et si l'agent du PC est deja connu : de quoi
    # comprendre sans GLPI une sonde rangee chez le mauvais client. Numeros seulement.
    my $where = '';
    if (defined $data->{entite} && !ref $data->{entite} && $data->{entite} =~ /^\d+$/) {
        my $agent = defined $data->{agent} && !ref $data->{agent} ? $data->{agent} : '';
        $where = ' : entite GLPI ' . $data->{entite} . ', '
            . ($agent =~ /^[1-9]\d*$/ ? "agent GLPI $agent" : 'agent GLPI de ce PC pas encore connu (rattache a son premier inventaire)');
    }
    logline('Sonde enregistree aupres de GLPI (' . $cfg->{endpoint} . ")$where.");
    print "OK\n";
    return 0;
}

sub cmd_run {
    # Une marque de telechargement encore la vient d'un passage arrete net (PC eteint) : ce passage-ci tient le verrou,
    # aucun autre ne telecharge. Sans elle, un fichier d'installation lance pendant l'attente croirait a tort a une mise
    # a jour en cours.
    clear_download_mark();
    # Etalement d'abord : un passage lance a son heure attend son tour (0 a 10 minutes selon la sonde) AVANT de lire son
    # etat pour de bon. Pendant l'attente, une pose peut remplacer la cle et etat.json : la cle, l'etat et le bilan de
    # la veille se lisent apres. Avant l'attente, seulement de quoi la calculer, sans rien ecrire. L'heure de depart
    # (avant l'attente) fixe la fin du releve ; l'heure de nuit se lit apres l'attente (03:07 + 10 min = 3 h).
    my $start = time;
    my $wait  = eval {
        my ($cfg0, $key0) = load_identity();
        $cfg0->{endpoint} && $key0 =~ /^[0-9a-f]{64}$/ ? spread_wait($key0, read_json($STATE), $start) : 0;
    } // 0;
    spread_sleep($start + $wait, $start) if $wait > 0;
    $status_deadline = !$MAC && slot_elapsed($start) <= $SPREAD_MAX ? $start - slot_elapsed($start) + $PASS_END : 0;
    my ($cfg, $key) = load_identity();
    if (!$cfg->{endpoint} || $key !~ /^[0-9a-f]{64}$/) {
        my $orphan = read_json($STATE);
        trouble_on($orphan, 'sans_cle', 'Sonde non enregistree (sonde.cfg ou sonde.key absent) : rien a faire');
        write_json($STATE, $orphan);
        return 0;
    }
    my $state = read_json($STATE);
    trouble_off($state, 'sans_cle', 'Cle de la sonde de nouveau presente');
    $TALLY{passages} = 1;
    # Bilan de la veille, au premier passage du jour.
    daily_summary($state, $key);
    # Droits du dossier : reposes a chaque passage, chaque fichier repris une fois par jour, et au premier passage de
    # chaque version de ce script (une version precedente a pu ne pas le faire). Note seulement quand c'est fait.
    my $script_sha = sha_file($SCRIPT);
    my $full = !$state->{secured_at} || abs(time - $state->{secured_at}) > 86400 || ($state->{secured_by} // '') ne $script_sha ? 1 : 0;
    my $secured = eval { secure_dir($full) };
    logline('Droits du dossier de la sonde non reposes : ' . ($@ // '')) if !defined $secured;
    if ($full && $secured) {
        $state->{secured_at} = time;
        $state->{secured_by} = $script_sha;
    }
    # Un nouveau script ne s'installe que par le lanceur, au debut du passage : un fichier .new encore la maintenant
    # vient d'un telechargement interrompu, ou d'ailleurs. Il s'en va.
    unlink $NEW if -e $NEW;
    # Le lanceur a remis l'ancien script apres l'arret net d'une nouvelle version : celle-ci n'est plus redemandee
    # tant que le script du serveur ne change pas.
    if (-e $ROLLBACK) {
        $state->{sonde_refusee} = $state->{sonde_new_sha} if $state->{sonde_new_sha};
        unlink $ROLLBACK;
    }
    # Le passage precedent s'est-il termine normalement ? GLPI referme alors les erreurs de script et de lanceur.
    my $previous_ok = !$state->{run_start} || ($state->{run_end} // 0) >= $state->{run_start} ? 1 : 0;
    $state->{run_start} = time;
    my $files_ok = write_json($STATE, $state) ? 1 : 0;
    queue_error('script', 'fichiers', "etat.json non ecrit dans $DIR", "$!") unless $files_ok;
    my $rc = eval { run_pass($cfg, $key, $state, $previous_ok, $files_ok) };
    my $error = $@;
    # Fin du passage (mise a jour confiee au lanceur comprise) : notee pour le passage suivant si elle est normale, et
    # ce qu'il a fait ajoute au bilan du jour dans tous les cas.
    my $end = read_json($STATE);
    if (defined $rc) {
        $end->{run_end}   = time;
        $end->{script_ok} = $script_sha;
    }
    my $b = ref $end->{bilan} eq 'HASH' ? $end->{bilan} : { date => POSIX::strftime('%Y-%m-%d', localtime) };
    $b->{$_} = ($b->{$_} // 0) + $TALLY{$_} foreach grep { $TALLY{$_} } keys %TALLY;
    $end->{bilan} = $b;
    write_json($STATE, $end);
    die $error unless defined $rc;
    return $rc;
}

# Vrai pendant le premier passage d'une version recue de GLPI, tant qu'elle n'en a pas termine un. Une erreur la fait
# alors refuser (code 252) : sans cela, une version qui rate chaque passage resterait en place sur tout le parc.
sub first_pass {
    my $state = read_json($STATE);
    my $sha   = sha_file($SCRIPT);
    return $sha ne '' && ($state->{sonde_new_sha} // '') eq $sha && ($state->{script_ok} // '') ne $sha ? 1 : 0;
}

# Nouvelle adresse de GLPI donnee par le serveur : verifiee par un appel reussi, puis ecrite dans sonde.cfg. Un essai
# par jour au plus : une adresse fausse ne double pas chaque passage.
sub follow_endpoint {
    my ($cfg, $key, $state, $endpoint) = @_;
    return unless defined $endpoint && $endpoint =~ m{^https?://[^\s"\\]+$}i && $endpoint ne ($cfg->{endpoint} // '');
    return if $state->{endpoint_try} && abs(time - $state->{endpoint_try}) < 86400 && ($state->{endpoint_tried} // '') eq $endpoint;
    $state->{endpoint_try}   = time;
    $state->{endpoint_tried} = $endpoint;
    my ($code, $data) = api('hello', hello_payload($cfg, probe_only => 1), cfg => $cfg, key => $key, endpoint => $endpoint);
    if ($data && $data->{ok}) {
        my $old = $cfg->{endpoint};
        $cfg->{endpoint} = $endpoint;
        if (write_json($CFG, $cfg)) {
            logline("Adresse de GLPI changee : $old -> $endpoint (verifiee).");
        } else {
            $cfg->{endpoint} = $old;
            queue_error('script', 'fichiers', "sonde.cfg non ecrit dans $DIR (nouvelle adresse de GLPI)", "$!");
        }
    } else {
        logline("Nouvelle adresse de GLPI $endpoint injoignable (code $code) : l'ancienne est gardee.");
    }
    return;
}

sub run_pass {
    my ($cfg, $key, $state, $previous_ok, $files_ok) = @_;
    my $now   = time;
    my $hour  = (localtime $now)[2];
    # Horloge du PC reculee : un ecart dans un sens ou dans l'autre compte comme une nuit manquee.
    my $night = $hour == $NIGHT_HOUR || !$state->{last_check} || abs($now - $state->{last_check}) > $CATCH_UP ? 1 : 0;

    # Une installation interrompue (PC eteint pendant la mise a jour) : son compte rendu d'abord.
    if (-f File::Spec->catfile($WORK, 'maj.json')) {
        logline('Compte rendu d une mise a jour precedente, interrompue avant la fin.');
        cmd_result();
        # Ce que le compte rendu vient d'ecrire dans l'etat : repris ici, sinon la copie de ce passage l'effacerait.
        my $after = read_json($STATE);
        foreach my $k (qw(maj_cut maj_cut_to last_check)) {
            if (exists $after->{$k}) { $state->{$k} = $after->{$k} } else { delete $state->{$k} }
        }
    }

    # GLPI Agent repond-il ? Sinon, plus d'inventaire ni de decouverte sur ce PC : a dire a GLPI.
    my $agent_up = agent_reachable();
    if (defined $agent_up && !$agent_up) {
        my ($ip, $port) = agent_address();
        trouble_on($state, 'agent_ko', "GLPI Agent ne repond pas sur son interface locale ($ip:$port, service arrete ?) : signale a GLPI");
        queue_error('agent', 'injoignable', "GLPI Agent ne repond pas sur $ip:$port", '');
    } elsif (defined $agent_up) {
        trouble_off($state, 'agent_ko', 'GLPI Agent repond de nouveau');
    }

    # Les erreurs en attente d'abord : GLPI les recoit avant d'apprendre que ce passage-ci se passe bien.
    flush_queue($cfg, $key);

    my %extra = (night => $night, previous_ok => $previous_ok, files_ok => $files_ok);
    $extra{agent_up} = $agent_up if defined $agent_up;
    # Verification de nuit : a 3 h, heure du PC (catchup 0, quelle que soit l'heure du serveur : autre fuseau), ou
    # rattrapage d'une nuit manquee (catchup 1). Champ facultatif : un GLPI plus ancien l'ignore.
    $extra{catchup} = $hour == $NIGHT_HOUR ? 0 : 1 if $night;
    my ($code, $hello, $status) = api('hello', hello_payload($cfg, %extra), cfg => $cfg, key => $key);
    if (!$hello) {
        # Refus net (page absente, module coupe) ou GLPI injoignable : a dire a GLPI quand la liaison revient.
        if ($code =~ /^4\d\d$/ && $code != 403) {
            trouble_on($state, 'glpi_ko', "GLPI refuse l'appel de la sonde ($status)");
            queue_error('connexion', 'refus', $status, "code $code");
        } else {
            trouble_on($state, 'glpi_ko', "GLPI n'a pas repondu correctement ($status) : rien n'est fait, nouvel essai au prochain passage");
            queue_error('connexion', 'injoignable', $status, "code $code");
        }
        # Plusieurs passages de suite : le lanceur essaie de le dire par ses propres moyens (PowerShell, curl), qui
        # passent parfois la ou le perl de l'agent bute (proxy, certificat).
        $state->{hello_failures} = ($state->{hello_failures} // 0) + 1;
        $state->{hello_status}   = "$status (code $code)";
        write_json($STATE, $state);
        return $state->{hello_failures} >= $FAILURES_SIGNAL ? 251 : 0;
    }
    # GLPI a repondu : la liaison est revenue.
    trouble_off($state, 'glpi_ko', 'GLPI de nouveau joignable');
    $state->{hello_failures} = 0;
    if (!$hello->{ok}) {
        trouble_on($state, 'refusee', 'GLPI refuse cette sonde (' . ($hello->{error} // 'sans motif')
            . ') : cle retiree dans GLPI, ou sonde a reinstaller ; un administrateur peut aussi l adopter depuis la fiche de la sonde');
        write_json($STATE, $state);
        return 0;
    }
    trouble_off($state, 'refusee', 'GLPI accepte de nouveau cette sonde');
    $TALLY{joint}++;
    $state->{last_hello} = $now;
    note_state($state, $hello->{etat});
    # Ce que la verification de nuit a conclu, meme quand il n'y a rien a faire : le journal le dit.
    my %check = (
        uptodate    => 'GLPI Agent ' . agent_version() . ' est dans la version du parc : rien a faire.',
        manual      => 'version ' . ($hello->{target} // '?') . ' disponible ; mise a jour laissee au technicien (bouton dans GLPI).',
        noinstaller => 'installeur de la version ' . ($hello->{target} // '?') . ' absent du serveur GLPI : rien n est fait.',
    );
    logline('Verification de version : ' . $check{$hello->{check}}) if $hello->{check} && $check{$hello->{check}};
    $state->{last_check} = $now if $night && !$hello->{update};
    # Nom du PC change depuis l'installation : sonde.cfg suit.
    my $computer = live_computer($cfg);
    if ($computer ne '' && $computer ne ($cfg->{computer} // '')) {
        logline('Nom du PC change : ' . ($cfg->{computer} // '?') . " -> $computer.");
        $cfg->{computer} = $computer;
        write_json($CFG, $cfg);
    }
    follow_endpoint($cfg, $key, $state, $hello->{endpoint});
    write_json($STATE, $state);

    # Nouvelle version de ce script : deposee a cote, le lanceur la met en place au passage suivant (et remet
    # l'ancienne si la nouvelle s'arrete net).
    my $offer = $hello->{sonde};
    if ($offer && ref $offer eq 'HASH' && ($offer->{sha256} // '') =~ /^[0-9a-f]{64}$/ && $offer->{sha256} ne sha_file($SCRIPT)) {
        if (($state->{sonde_refusee} // '') eq $offer->{sha256}) {
            logline('Nouvelle version du script deja remise en arriere sur ce PC : pas redemandee.') if $night;
        } else {
            fetch_new_script($cfg, $key, $state, $offer);
        }
    }

    # Releve d'etat des imprimantes, au rythme choisi dans GLPI. Une erreur ici n'arrete pas le passage : elle est
    # signalee, et la suite (commandes, mise a jour de l'agent) se fait.
    if ($hello->{status} && $hello->{status}{due} && ref $hello->{status}{printers} eq 'ARRAY') {
        my $done = eval { send_status($cfg, $key, $hello->{status}); 1 };
        if (!$done) {
            my $error = $@ // 'sans detail';
            die "releve : $error" if first_pass();
            logline("Releve d etat interrompu : $error");
            queue_error('releve', 'exception', 'Releve interrompu', $error);
        }
    }

    # Commandes demandees depuis GLPI.
    if (ref $hello->{commands} eq 'ARRAY' && @{$hello->{commands}}) {
        run_commands($cfg, $key, $hello->{commands});
    }

    # Mise a jour de l'agent, si GLPI la demande.
    my $update = $hello->{update};
    my $rc = $update && ref $update eq 'HASH' ? prepare_update($cfg, $key, $update) : 0;
    # Nouveau TAG, en dernier : l'agent redemarre. Une installation qui commence passe avant, le TAG suivra.
    follow_tag($hello->{tag}) if $rc == 0;
    return $rc;
}

# Nouvelle version du script : telechargee, taille et empreinte controlees, puis essayee (compilation) avant d'etre
# laissee au lanceur.
sub fetch_new_script {
    my ($cfg, $key, $state, $offer) = @_;
    my ($c, undef, $st, $aborted) = request('GET', 'sonde', undef, cfg => $cfg, key => $key, file => $NEW);
    my $size = -f $NEW ? -s $NEW : 0;
    my $sha  = sha_file($NEW);
    my ($code, $message);
    if ($c != 200) {
        ($code, $message) = ('nouvelle_version', "telechargement refuse (code $c, $st)");
    } elsif ($aborted || (defined $offer->{size} && $offer->{size} =~ /^\d+$/ && $size != $offer->{size})) {
        ($code, $message) = ('telechargement', "telechargement incomplet ($size octets sur " . ($offer->{size} // '?') . ')');
    } elsif ($sha ne $offer->{sha256}) {
        ($code, $message) = ('empreinte', 'empreinte differente de celle annoncee par GLPI');
    } else {
        # Le nouveau script se compile-t-il avec le perl et les modules de CE PC ? Sinon il reste a cote. Appel sans
        # shell (liste d'arguments) : cmd.exe coupe une commande qui commence par deux chemins entre guillemets.
        my $check = "$NEW.verif";
        my $rc = -1;
        if (open my $saved, '>&', \*STDERR) {
            if (open STDERR, '>', $check) {
                $rc = system { $^X } $^X, '-c', $NEW;
                open STDERR, '>&', $saved;
            }
            close $saved;
        }
        my $out = read_file($check) // '';
        unlink $check;
        if ($rc != -1 && ($rc >> 8) != 0) {
            $out =~ s/\s+/ /g;
            ($code, $message) = ('compilation', 'ne demarre pas sur ce PC : ' . substr($out, 0, 300));
        }
    }
    if ($code) {
        unlink $NEW;
        logline("Nouvelle version du script de sonde refusee : $message.");
        queue_error('script', $code, "Nouvelle version refusee : $message", '');
        return 0;
    }
    $state->{sonde_new_sha} = $sha;
    write_json($STATE, $state);
    logline('Nouvelle version du script de sonde recue (' . ($offer->{version} // '?') . ') : en place au prochain passage.');
    return 1;
}

# Releve d'etat, en morceaux : chaque morceau reste petit, le dernier porte les totaux et les modules Perl absents.
sub send_status {
    my ($cfg, $key, $status) = @_;
    my @printers = @{$status->{printers}};
    my $chunk_size = ($status->{chunk} // '') =~ /^\d+$/ && $status->{chunk} > 0 ? $status->{chunk} : $CHUNK_DEFAULT;
    my @readings;
    my %modules;
    my $begin = time;
    # Fin du releve : $STATUS_BUDGET au plus ; pour un passage a son heure, assez tot pour que le passage finisse avant
    # le suivant, etalement compris ; jamais moins de 5 minutes.
    my $stop = $begin + $STATUS_BUDGET;
    $stop = $status_deadline if $status_deadline && $status_deadline < $stop;
    $stop = $begin + 300 if $stop < $begin + 300;
    foreach my $printer (@printers) {
        if (time > $stop) {
            push @readings, { id => $printer->{id}, ip => $printer->{ip}, ok => JSON::PP::false, error => 'temps du releve depasse, imprimante non lue' };
            next;
        }
        my $reading = eval { read_printer($printer) };
        $reading //= { id => $printer->{id}, ip => $printer->{ip}, ok => JSON::PP::false, error => 'lecture interrompue : ' . ($@ // '') };
        if (!$reading->{ok} && (my $module = missing_module($reading->{error} // '')) ne '') {
            push @{$modules{$module}}, $printer->{ip} if @{$modules{$module} // []} < 20;
        }
        push @readings, $reading;
    }
    my $read  = scalar grep { $_->{ok} } @readings;
    my $parts = @readings ? int((@readings + $chunk_size - 1) / $chunk_size) : 1;
    my ($sent_ok, $sent_all, $last_status) = (0, 1, '');
    foreach my $part (1 .. $parts) {
        my @chunk = @readings[($part - 1) * $chunk_size .. ($part * $chunk_size > @readings ? $#readings : $part * $chunk_size - 1)];
        @chunk = () unless @readings;
        my %payload = (readings => \@chunk, part => $part, parts => $parts, seconds => time - $begin);
        if ($part == $parts) {
            %payload = (%payload, total => scalar @readings, read_total => $read, modules => \%modules);
        }
        my ($c, $answer, $st) = api('status', \%payload, cfg => $cfg, key => $key);
        if ($answer && $answer->{ok} && ($answer->{printers} // -1) == scalar @chunk) {
            $sent_ok++;
        } else {
            $sent_all = 0;
            $last_status = $answer && $answer->{ok} ? 'recu incomplet' : ($answer && $answer->{error} ? $answer->{error} : "$st, code $c");
            queue_error('releve', $answer && $answer->{ok} ? 'tronque' : 'envoi', "Releve non recu par GLPI ($last_status)",
                "morceau $part sur $parts");
        }
    }
    $TALLY{releves}++;
    $TALLY{lues}     += $read;
    $TALLY{lectures} += scalar @printers;
    logline(sprintf('Releve d etat : %d imprimante(s) lue(s) sur %d en %d s, %s.', $read, scalar @printers, time - $begin,
        $sent_all ? ($parts > 1 ? "recu par GLPI en $parts morceaux" : 'recu par GLPI') : "NON recu en entier par GLPI ($sent_ok morceau(x) sur $parts, $last_status)"));
    return 1;
}

# Module Perl absent d'apres le texte d'une lecture : son nom, ou ''.
sub missing_module {
    my ($error) = @_;
    return $1 if $error =~ /([A-Za-z][\w:]*) perl module needs to be installed/i;
    if ($error =~ /Can't locate ([\w\/]+)\.pm/i) {
        (my $name = $1) =~ s{/}{::}g;
        return $name;
    }
    return '';
}

# Mise a jour de l'agent : installeur telecharge depuis GLPI, controle, commande ecrite pour le lanceur (code 10).
sub prepare_update {
    my ($cfg, $key, $update) = @_;
    my $target = $update->{version} // '';
    my $from   = agent_version();
    if ($target eq '' || ($update->{sha256} // '') !~ /^[0-9a-f]{64}$/ || ($update->{file} // '') !~ /^[A-Za-z0-9._-]+$/) {
        logline('Consigne de mise a jour incomplete : ignoree.');
        return 0;
    }
    # Interface locale de l'agent coupee par sa configuration : on ne peut pas savoir s'il est au repos. La nuit, il
    # l'est presque toujours ; on ne repousse pas indefiniment.
    my $config = agent_config();
    if (!($config && $config->{'no-httpd'})) {
        my ($idle, $why) = agent_idle();
        if (!$idle) {
            logline("Mise a jour vers $target reportee : $why.");
            api('result', { from => $from, to => $target, outcome => 'busy', reason => ($why =~ /injoignable/ ? 'unreachable' : 'busy'), message => $why }, cfg => $cfg, key => $key);
            return 0;
        }
    } else {
        logline('Interface locale de GLPI Agent coupee (no-httpd) : etat de l agent inconnu, mise a jour faite quand meme.');
    }
    # Le dossier de travail repart de zero, cree par ce script : rien de ce qui s'y trouvait (installeur garde apres un
    # echec precedent, ou fichier venu d'ailleurs) n'y reste.
    File::Path::remove_tree($WORK) if -d $WORK;
    mkdir $WORK;
    write_file($DOWNLOAD_MARK, time . "\n");
    my $file = File::Spec->catfile($WORK, $update->{file});
    logline("Mise a jour de GLPI Agent $from vers $target : telechargement depuis le serveur GLPI.");
    my ($c, undef, $st, $aborted) = request('GET', 'installer', undef, cfg => $cfg, key => $key, file => $file, timeout => 1800);
    my $size = -f $file ? -s $file : 0;
    my $sha  = sha_file($file);
    my ($reason, $msg) = ('', '');
    if ($c != 200) {
        ($reason, $msg) = ('download', "telechargement refuse ou interrompu ($st)");
    } elsif ($aborted || (($update->{size} // '') =~ /^\d+$/ && $size != $update->{size})) {
        ($reason, $msg) = ('incomplete', "$size octets sur " . ($update->{size} // '?'));
    } elsif ($sha ne $update->{sha256}) {
        ($reason, $msg) = ('checksum', 'empreinte differente de celle verifiee par GLPI : fichier refuse');
    }
    if ($reason ne '') {
        # Rien a garder : le dossier maj s'en va avec sa marque.
        File::Path::remove_tree($WORK);
        logline("Mise a jour vers $target abandonnee : $msg.");
        my (undef, $answer) = api('result', { from => $from, to => $target, outcome => 'failed', reason => $reason, status => ($reason eq 'download' ? $st : $msg), message => $msg }, cfg => $cfg, key => $key);
        queue_error('maj', 'compte_rendu', "mise a jour vers $target abandonnee : $msg", '') unless $answer && $answer->{ok};
        return 0;
    }
    # La commande d'installation, ecrite pour le lanceur : il la joue une fois ce script termine, quand plus rien
    # n'utilise les fichiers de l'agent. Memes reglages qu'avant : l'installeur relit ceux du poste.
    my $code_file = File::Spec->catfile($WORK, 'code.txt');
    my $log_file  = File::Spec->catfile($WORK, 'installeur.log');
    my $written;
    if ($WIN) {
        my $script = join("\r\n",
            '@echo off',
            'start "" /wait msiexec.exe /i "' . $file . '" /qn /norestart ADDLOCAL=' . ($update->{addlocal} // 'feat_AGENT,feat_NETINV') . ' /l*v "' . $log_file . '"',
            # Redirection en tete : "echo 0>fichier" serait lu comme une redirection du flux 0, et le code perdu.
            '>"' . $code_file . '" echo %ERRORLEVEL%',
            '');
        $written = write_file(File::Spec->catfile($WORK, 'commande.cmd'), $script);
    } else {
        my $q = sub { my $s = shift; $s =~ s/'/'\\''/g; "'$s'" };
        my $script = join("\n",
            '#!/bin/sh',
            $MAC
                ? 'installer -pkg ' . $q->($file) . ' -target / >' . $q->($log_file) . ' 2>&1'
                : 'perl ' . $q->($file) . ' --install --type=network --silent >' . $q->($log_file) . ' 2>&1',
            'echo $? >' . $q->($code_file),
            '');
        $written = write_file(File::Spec->catfile($WORK, 'commande.sh'), $script);
        chmod 0700, File::Spec->catfile($WORK, 'commande.sh') if $written;
    }
    $written &&= write_json(File::Spec->catfile($WORK, 'maj.json'), { from => $from, to => $target, file => $file, at => time });
    if (!$written) {
        # Disque plein, droits du dossier : rien ne sera installe, et GLPI le sait.
        my $error = "$!";
        File::Path::remove_tree($WORK);
        logline("Mise a jour vers $target abandonnee : commande d installation non ecrite ($error).");
        my (undef, $answer) = api('result', { from => $from, to => $target, outcome => 'failed', reason => 'files', message => $error }, cfg => $cfg, key => $key);
        queue_error('maj', 'compte_rendu', "mise a jour vers $target abandonnee : commande d installation non ecrite", $error) unless $answer && $answer->{ok};
        return 0;
    }
    # maj.json prend le relais de la marque : l'installation attend le lanceur.
    unlink $DOWNLOAD_MARK;
    logline("Installeur $update->{file} verifie (taille et SHA-256) : installation lancee par le lanceur.");
    return 10;
}

# Marque de telechargement laissee par un passage arrete net : retiree, et avec elle le dossier maj quand aucune
# installation n'y attend son compte rendu (pas de maj.json) : il ne contient que l'installeur a moitie telecharge.
sub clear_download_mark {
    return unless -e $DOWNLOAD_MARK;
    if (-f File::Spec->catfile($WORK, 'maj.json')) {
        unlink $DOWNLOAD_MARK;
    } else {
        File::Path::remove_tree($WORK);
    }
    return;
}

# Compte rendu apres l'installation, joue par le lanceur : la version que l'agent porte maintenant fait foi.
sub cmd_result {
    my ($cfg, $key) = load_identity();
    my $plan = read_json(File::Spec->catfile($WORK, 'maj.json'));
    return 0 unless $plan->{to};
    my $rc  = read_file(File::Spec->catfile($WORK, 'code.txt')) // '';
    $rc =~ s/\D//g;
    $rc = $rc eq '' ? -1 : int($rc);
    my $now_version = agent_version();
    my $ok = $now_version ne '' && version_number($now_version) eq version_number($plan->{to});
    my $message = $ok ? '' : "code de l'installeur $rc, version constatee " . ($now_version || 'inconnue');
    my $details = '';
    # Windows Installer occupe par une autre installation (1618), ou redemarrage demande pour finir (3010, 1641) : ce
    # n'est pas un echec, l'essai suivant (ou le redemarrage) finira le travail.
    my $busy = !$ok && $WIN ? ($rc == 1618 ? 'msi_busy' : ($rc == 3010 || $rc == 1641 ? 'reboot' : '')) : '';
    # Aucun code : l'installeur n'a pas pu finir (PC redemarre, eteint, lanceur arrete). Nouvel essai de lui-meme, trois
    # fois de suite au plus pour une meme version : au-dela, c'est un echec a regarder.
    my $state = read_json($STATE);
    my $cut   = !$ok && $rc == -1 ? 1 : 0;
    if ($cut) {
        $state->{maj_cut} = 0 if ($state->{maj_cut_to} // '') ne $plan->{to};
        $state->{maj_cut_to} = $plan->{to};
        $state->{maj_cut}    = ($state->{maj_cut} // 0) + 1;
        $busy = 'interrupted' if $state->{maj_cut} < 3;
        $message = 'installation interrompue (PC redemarre ou eteint)';
        write_json($STATE, $state);
    }
    if (!$ok && $busy eq '' && !$cut) {
        # La cause d'apres le journal de l'installeur (celui de msiexec est en UTF-16) : sa derniere erreur numerotee
        # ("Error 1316. ...", mot anglais quelle que soit la langue de Windows), sinon la premiere action en echec
        # ("Return value 3"), sinon - installeurs Linux et macOS - ses dernieres lignes d'erreur.
        my $tail = read_file(File::Spec->catfile($WORK, 'installeur.log')) // '';
        $tail = Encode::decode('UTF-16LE', substr($tail, 2)) if $tail =~ /^\xFF\xFE/;
        my @lines = split /\r?\n/, $tail;
        my @last;
        if (my ($error) = grep { /\bError \d{4}\./ } reverse @lines) {
            $error =~ s/^.*?\b(Error \d{4}\.)/$1/;
            push @last, $error;
        } elsif (my ($ended) = grep { /^Action ended .*: \S+\. Return value 3\./ } @lines) {
            push @last, "action $1 en echec" if $ended =~ /: (\S+)\. Return value 3\./;
        } else {
            @last = grep { /error|erreur|failed|echec/i } @lines;
            @last = @last[-3 .. -1] if @last > 3;
        }
        s/\s+/ /g foreach @last;
        $details = substr(join(' | ', @last), 0, 180) if @last;
        $message .= ' : ' . $details if $details ne '';
    }
    logline($ok ? "GLPI Agent mis a jour : $plan->{from} -> $plan->{to}."
        : $busy ne '' ? "Mise a jour vers $plan->{to} pas finie (code $rc) : nouvel essai ou redemarrage attendu."
        : "Mise a jour vers $plan->{to} en echec : $message" . ($message =~ /\.\z/ ? '' : '.'));
    if ($cfg->{endpoint} && $key =~ /^[0-9a-f]{64}$/) {
        my $payload = $busy ne ''
            ? { from => $plan->{from}, to => $plan->{to}, outcome => 'busy', reason => $busy, code => $rc, found => $now_version, message => "code $rc" }
            : { from => $plan->{from}, to => $plan->{to}, outcome => $ok ? 'done' : 'failed', reason => $ok ? '' : $cut ? 'interrupted' : 'install',
                code => $rc, found => $now_version, details => $details, message => $message };
        my (undef, $answer) = eval { api('result', $payload, cfg => $cfg, key => $key) };
        # GLPI injoignable a cet instant : le compte rendu part dans la file, il arrivera au passage suivant.
        if (!($answer && $answer->{ok})) {
            if ($ok) {
                queue_error('maj', 'compte_rendu_ok', "$plan->{from} -> $plan->{to}", '');
            } elsif ($busy eq '') {
                queue_error('maj', 'compte_rendu', "mise a jour vers $plan->{to} en echec : $message", $details);
            }
        }
    }
    if ($ok) {
        $state->{last_check} = time;
        delete @$state{qw(maj_cut maj_cut_to)};
        write_json($STATE, $state);
    }
    # L'installeur et son journal sont gardes apres un echec (reinstallation a la main, diagnostic) ; effaces sinon.
    # Jamais un fichier hors du dossier de travail, quoi que dise maj.json.
    if ($ok) {
        my $file = $plan->{file} // '';
        my ($vol, $dirs) = File::Spec->splitpath($file);
        my $parent = File::Spec->catpath($vol, $dirs, '');
        $parent =~ s{[\\/]+$}{};
        unlink $file if $file ne '' && lc $parent eq lc $WORK;
        unlink File::Spec->catfile($WORK, 'installeur.log');
    }
    unlink map { File::Spec->catfile($WORK, $_) } qw(maj.json code.txt commande.cmd commande.sh);
    # Dossier vide (mise a jour reussie) : il s'en va, rien n'y attend plus. Un dossier maj qui reste ferait croire au
    # fichier d'installation, relance pendant un passage, qu'une mise a jour est en cours. Apres un echec, l'installeur
    # garde le retient (rmdir ne retire qu'un dossier vide).
    rmdir $WORK;
    return 0;
}

# Imprimante d'un releve a la demande (test, capture) : communaute en argument (public par defaut), ou SNMP v3 par
# l'environnement (PG_SNMP_USER, PG_SNMP_AUTHPROTO, PG_SNMP_AUTHPASS, PG_SNMP_PRIVPROTO, PG_SNMP_PRIVPASS), pour
# qu'aucun mot de passe ne passe sur la ligne de commande.
sub manual_printer {
    my ($ip, $community) = @_;
    my %printer = (id => 0, ip => $ip);
    if (defined $ENV{PG_SNMP_USER} && $ENV{PG_SNMP_USER} ne '') {
        %printer = (%printer, version => '3', username => $ENV{PG_SNMP_USER},
            authprotocol => $ENV{PG_SNMP_AUTHPROTO} // '', authpassword => $ENV{PG_SNMP_AUTHPASS} // '',
            privprotocol => $ENV{PG_SNMP_PRIVPROTO} // '', privpassword => $ENV{PG_SNMP_PRIVPASS} // '');
    } else {
        %printer = (%printer, version => '2c', community => defined $community && $community ne '' ? $community : 'public');
    }
    return \%printer;
}

# Releve immediat, sans rien envoyer : pour le technicien qui veut voir ce que la sonde lit d'une imprimante.
sub cmd_test {
    my ($ip, $community) = @_;
    if (!defined $ip || $ip eq '') {
        print "Usage : test <adresse IP> [communaute]   (SNMP v3 : variables PG_SNMP_USER, PG_SNMP_AUTHPROTO...)\n";
        return 2;
    }
    my $reading = read_printer(manual_printer($ip, $community));
    print JSON::PP->new->utf8->canonical->pretty->encode($reading);
    return $reading->{ok} ? 0 : 1;
}

# Lignes .snmprec (format du simulateur snmpsim : OID|type|valeur) d'une table, avec le type exact de chaque valeur.
sub snmprec_lines {
    my ($snmp, $base) = @_;
    my $session = ref $snmp ? $snmp->{session} : undef;
    return () unless $session && $session->can('get_table') && $session->can('var_bind_types');
    my %options = (-baseoid => $base);
    $options{-maxrepetitions} = 10 if $session->version() != 0;
    my $table = $session->get_table(%options);
    return () unless ref $table eq 'HASH';
    my $types = $session->var_bind_types() || {};
    my %known = map { $_ => 1 } (2, 4, 6, 64, 65, 66, 67, 70);
    my @lines;
    foreach my $oid (keys %$table) {
        my $type  = $types->{$oid} // 4;
        my $value = $table->{$oid} // '';
        (my $clean = $oid) =~ s/^\.//;
        $type = 4 unless $known{$type};
        $value =~ s/^[.]// if $type == 6;
        push @lines, [$clean, $type == 4 ? "$clean|4x|" . unpack('H*', $value) : "$clean|$type|$value"];
    }
    return @lines;
}

# Capture en lecture seule de ce que Print Gestion lit d'une imprimante (systeme, Host-Resources, Printer-MIB), au
# format .snmprec : on la rejoue ensuite dans un simulateur pour reproduire une imprimante reelle. Le texte contient
# le nom, le lieu et le numero de serie de l'imprimante : a transmettre, jamais a publier.
# Rend (texte, nombre de valeurs) ou (undef, cause).
sub capture_text {
    my ($printer) = @_;
    my ($snmp, $error) = open_snmp($printer);
    return (undef, $error) unless $snmp;
    # Valeurs brutes : octets en hexadecimal, TimeTicks en centiemes, comme les envoie l'imprimante.
    $snmp->{session}->translate(0) if $snmp->{session} && $snmp->{session}->can('translate');
    my @lines;
    push @lines, snmprec_lines($snmp, $_) foreach ('.1.3.6.1.2.1.1', '.1.3.6.1.2.1.25.3', '.1.3.6.1.2.1.43');
    return (undef, 'rien a capturer (imprimante sans Printer-MIB, ou acces refuse)') unless @lines;
    my $by_oid = sub { my @x = split /\./, $a->[0]; my @y = split /\./, $b->[0];
        for my $i (0 .. ($#x < $#y ? $#x : $#y)) { return $x[$i] <=> $y[$i] if $x[$i] != $y[$i]; } return @x <=> @y; };
    return (join('', map { "$_->[1]\n" } sort $by_oid @lines), scalar @lines);
}

sub cmd_capture {
    my ($ip, $community, $file) = @_;
    if (!defined $ip || $ip eq '') {
        print "Usage : capture <adresse IP> [communaute] [fichier]   (SNMP v3 : variables PG_SNMP_USER...)\n";
        return 2;
    }
    my ($text, $count) = capture_text(manual_printer($ip, $community));
    if (!defined $text) {
        print "ERREUR $count\n";
        return 1;
    }
    $file = "capture-$ip.snmprec" unless defined $file && $file ne '';
    if (!write_file($file, $text)) {
        print "ERREUR fichier $file non ecrit\n";
        return 1;
    }
    print "OK $count valeurs : $file\n";
    return 0;
}

# ---------------------------------------------------------------- TAG de GLPI Agent

# Forme acceptee, la meme que dans GLPI : rien qui puisse sortir d'une ligne de configuration ou de commande.
my $TAG_OK = qr/\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}\z/;

# TAG configure maintenant, lu par l'agent lui-meme (registre sous Windows, fichiers ailleurs) ; undef : illisible.
sub agent_tag {
    my $config = eval { require GLPI::Agent::Config; GLPI::Agent::Config->new(options => {}) };
    return $config ? $config->{tag} // '' : undef;
}

# Texte d'une commande de Windows en francais, dans la page de code du DOS : les accents tombent, pas les lettres.
sub console_text {
    my ($text) = @_;
    $text =~ tr/\x82\x83\x85\x87\x88\x89\x8A\x8B\x8C\x90\x93\x96\x97\xFF/eaaceeeiiEouu /;
    return $text;
}

sub reg_exe {
    my ($args) = @_;
    my $out = `reg.exe $args 2>&1` // '';
    my $ok  = $? == 0 ? 1 : 0;
    return ($ok, console_text($out));
}

# Windows : dans chaque vue du registre (64 et 32 bits) ou l'ancien TAG est pose. Rend '' ou la cause.
sub write_tag_registry {
    my ($from, $value) = @_;
    my $name = '"HKLM\SOFTWARE\GLPI-Agent" /v tag';
    my %old;
    foreach my $view (64, 32) {
        my ($ok, $out) = reg_exe("query $name /reg:$view");
        $old{$view} = $1 if $ok && $out =~ /^\s*tag\s+REG_SZ\s+(\S+)\s*$/mi && lc $1 eq lc $from;
    }
    return 'ancien TAG introuvable dans le registre' unless %old;
    my $error = '';
    foreach my $view (keys %old) {
        my ($ok, $out) = reg_exe("add $name /t REG_SZ /d $value /f /reg:$view");
        $error = "registre non ecrit : $out" unless $ok;
    }
    $error = 'nouveau TAG non relu par GLPI Agent' if $error eq '' && (agent_tag() // '') ne $value;
    return '' if $error eq '';
    reg_exe("add $name /t REG_SZ /d $old{$_} /f /reg:$_") foreach keys %old;
    return $error;
}

# Remplacement d'un fichier en une fois, avec les droits et le proprietaire de l'ancien. Le fichier provisoire ne finit
# pas en .cfg : l'agent lit tous les .cfg du dossier. Rend '' ou la cause ; en cas d'echec, l'ancien n'a pas bouge.
sub replace_config {
    my ($path, $content) = @_;
    my $tmp  = "$path.pgtmp";
    my @stat = stat $path or return "$path : $!";
    unlink $tmp;
    sysopen(my $fh, $tmp, Fcntl::O_WRONLY() | Fcntl::O_CREAT() | Fcntl::O_EXCL(), 0600) or return "$tmp : $!";
    require IO::Handle;
    binmode $fh;
    my $ok = print $fh $content;
    $ok &&= $fh->flush && $fh->sync;
    $ok = close($fh) && $ok;
    return '' if $ok && chown($stat[4], $stat[5], $tmp) && chmod($stat[2] & 07777, $tmp) && rename $tmp, $path;
    my $error = "$!";
    unlink $tmp;
    return "$path non ecrit : $error";
}

# Linux et macOS : dans le fichier qui donne son TAG a l'agent. conf.d passe d'habitude apres agent.cfg, et son dernier
# fichier l'emporte ; une ligne commentee ne compte pas. L'agent relit apres chaque essai : si ce n'etait pas ce
# fichier-la, il est remis comme avant. Rend '' ou la cause.
sub write_tag_file {
    my ($value) = @_;
    my $config = agent_config();
    my $dir  = $config && $config->can('confdir') ? $config->confdir() // '' : '';
    my $copy = File::Spec->catfile($DIR, 'agent-avant-tag.cfg');
    my $error = "aucun fichier de $dir ne porte le TAG";
    require Cwd;
    foreach my $file (reverse(sort glob("$dir/conf.d/*.cfg")), "$dir/agent.cfg") {
        my $path = Cwd::abs_path($file) // $file;
        my $old  = read_file($path) // '';
        (my $new = $old) =~ s/^([ \t]*tag[ \t]*=[ \t]*)[^\r\n]*/$1$value/mg or next;
        # L'ancien fichier est garde dans le dossier de la sonde, lisible par root seul : il peut porter des mots de
        # passe.
        return "copie de $path impossible : $!" unless write_file($copy, $old);
        protect($copy);
        $error = replace_config($path, $new);
        return $error if $error ne '';
        return '' if (agent_tag() // '') eq $value;
        replace_config($path, $old);
        $error = "nouveau TAG non relu par GLPI Agent dans $path";
    }
    return $error;
}

# Le TAG de l'entite de ce PC a change dans GLPI ({value, from}) : pose a la place de l'ancien, jamais d'un autre, puis
# l'agent est relance une fois, au repos, et contacte GLPI. GLPI repete la consigne tant que l'agent envoie l'ancien
# TAG. Deux reperes dans l'etat, gardes meme quand la consigne disparait :
#  - tag_fait, le TAG avec lequel l'agent a ete relance : il ne l'est pas a chaque passage, meme si la consigne va et
#    vient (deux agents sous le meme identifiant) ; un TAG ecrit de nouveau l'efface ;
#  - tag_pose, "TAG vu par GLPI > TAG pose ici" : un second changement, arrive avant que l'agent ait pris le premier,
#    remplace le TAG pose par ce script. Sans cela, ni GLPI ni le PC ne reconnaitraient plus l'ancien.
# L'etat est relu ici, pas repris du debut du passage : un fichier d'installation relance pendant le releve y a ecrit.
sub follow_tag {
    my ($order) = @_;
    my $state = read_json($STATE);
    if (ref $order ne 'HASH') {
        return unless $state->{tag_ko_depuis};
        trouble_off($state, 'tag_ko', 'TAG de GLPI Agent : plus rien a changer');
        write_json($STATE, $state);
        return;
    }
    my ($value, $from) = map { defined $_ && !ref $_ ? $_ : '' } @$order{qw(value from)};
    my $current = agent_tag();
    my $error = '';
    if ($value !~ $TAG_OK || $from !~ $TAG_OK) {
        $error = 'consigne de GLPI illisible';
    } elsif (!defined $current) {
        $error = 'configuration de GLPI Agent illisible';
    } elsif (lc $current ne lc $value) {
        if (lc $current eq lc $from || lc "$from > $current" eq lc($state->{tag_pose} // '')) {
            $error = $WIN ? write_tag_registry($current, $value) : write_tag_file($value);
        } else {
            $error = "le TAG de ce PC ($current) n est pas celui que GLPI attend ($from)";
        }
        if ($error eq '') {
            logline("TAG de GLPI Agent change comme dans GLPI : $current -> $value.");
            $state->{tag_pose} = "$from > $value";
            delete @$state{qw(tag_fait tag_rappels)};
        }
    }
    if ($error ne '') {
        $error =~ s/[^\x20-\x7E]+/ /g;
        trouble_on($state, 'tag_ko', "TAG de GLPI Agent non change : $error");
        queue_error('tag', 'ecriture', $error, "$from -> $value");
        write_json($STATE, $state);
        return;
    }
    if (lc($state->{tag_fait} // '') ne lc $value) {
        return unless restart_for_tag($state, $from, $value);
    } elsif (($state->{tag_rappels} // 0) < 3) {
        # Agent relance a un passage precedent et GLPI voit encore l'ancien TAG : le contact d'alors n'a pas abouti. Il
        # est redemande, trois passages au plus, sans relancer l'agent.
        $state->{tag_rappels}++;
        write_json($STATE, $state);
        my ($ok, $text, $error_now) = run_command({ cmd => 'agent_now' });
        logline('Nouveau TAG pas encore vu par GLPI : ' . ($ok ? 'contact redemande.' : "contact pas encore fait ($error_now)."));
    }
    # Relu encore : la relance a pu durer quelques minutes.
    $state = read_json($STATE);
    if ($state->{tag_ko_depuis}) {
        trouble_off($state, 'tag_ko', 'TAG de GLPI Agent en place');
        write_json($STATE, $state);
    }
    return;
}

# L'agent ne lit son TAG qu'a son demarrage. Occupe (inventaire, decouverte), il est relance au passage suivant (rend
# 0) ; sinon la relance est demandee, et ne le sera plus pour ce TAG-la (rend 1). L'etat est ecrit ici dans les deux
# cas, avant la relance.
sub restart_for_tag {
    my ($state, $from, $value) = @_;
    my $config = agent_config();
    my $blind  = $config && $config->{'no-httpd'};
    if (!$blind) {
        my ($idle, $why) = agent_idle();
        if (!$idle) {
            trouble_on($state, 'tag_ko', "Nouveau TAG ecrit, GLPI Agent sera relance a un prochain passage : $why");
            write_json($STATE, $state);
            return 0;
        }
    }
    # Note avant de relancer : si l'etat ne s'ecrit pas, l'agent n'est pas relance, il le serait a chaque passage.
    $state->{tag_fait} = $value;
    delete $state->{tag_rappels};
    return 0 unless write_json($STATE, $state);
    my ($ok, $text, $error) = run_command({ cmd => 'agent_restart' });
    if (!$ok) {
        logline("Nouveau TAG : $error.");
        queue_error('tag', 'relance', $error, "$from -> $value");
        # Pas relance, il garde l'ancien TAG : redemander un contact ne servirait a rien.
        $state->{tag_rappels} = 3;
        write_json($STATE, $state);
        return 1;
    }
    if ($blind) {
        logline("Nouveau TAG : $text");
        return 1;
    }
    # Une minute au plus pour qu'il reponde, puis il contacte GLPI : c'est la que GLPI voit le nouveau TAG.
    foreach (1 .. 12) {
        last if (agent_idle())[0];
        sleep 5;
    }
    ($ok, $text, $error) = run_command({ cmd => 'agent_now' });
    logline('Nouveau TAG : GLPI Agent relance, ' . ($ok ? 'il contacte GLPI.' : "contact pas encore fait ($error)."));
    return 1;
}

# ---------------------------------------------------------------- commandes demandees depuis GLPI

# Une commande de la liste fermee, jouee ici. Rend (ok, texte du resultat, erreur).
sub run_command {
    my ($command) = @_;
    my $cmd = $command->{cmd} // '';
    if ($cmd eq 'test' || $cmd eq 'capture') {
        my $printer = $command->{printer};
        return (0, '', 'imprimante absente de la commande') unless ref $printer eq 'HASH' && ($printer->{ip} // '') =~ /^\d{1,3}(?:\.\d{1,3}){3}$/;
        if ($cmd eq 'test') {
            my $reading = read_printer($printer);
            return ($reading->{ok} ? 1 : 0, JSON::PP->new->utf8(0)->canonical->pretty->encode($reading), $reading->{ok} ? '' : ($reading->{error} // 'pas de reponse'));
        }
        my ($text, $count) = capture_text($printer);
        return defined $text ? (1, $text, '') : (0, '', $count);
    }
    if ($cmd eq 'journal') {
        my @lines = tail_lines($LOG, 300);
        # Juste apres une rotation du journal (1 Mo), ses lignes precedentes sont dans .old : completees jusqu'a 300.
        my @old = @lines < 300 && -f "$LOG.old" ? tail_lines("$LOG.old", 300 - scalar @lines) : ();
        my $err = File::Spec->catfile($DIR, 'sonde.err');
        my @errs = -s $err ? tail_lines($err, 40) : ();
        # GLPI Agent lui-meme : au repos, occupe ou injoignable, et la fin de son propre journal.
        my ($idle, $why) = eval { agent_idle() };
        my $agent_log = agent_log();
        my @agent = $agent_log ne '' && -f $agent_log ? map { mask_secrets($_) } tail_lines($agent_log, 150) : ();
        my $text = join("\n", "== $LOG (300 dernieres lignes)", @lines,
            @old ? ('', "== $LOG.old (lignes precedentes)", @old) : (),
            @errs ? ('', "== $err", @errs) : (),
            '', '== GLPI Agent : ' . ($idle ? 'au repos' : $why // 'etat inconnu') . ' ; journal '
                . (@agent ? "$agent_log (150 dernieres lignes)" : 'introuvable ou vide' . ($agent_log ne '' ? " ($agent_log)" : '')), @agent);
        return (1, error_text($text), '');
    }
    if ($cmd eq 'agent_now') {
        my ($ip, $port) = agent_address();
        # L'agent accepte la demande meme occupe, et ne la joue qu'une fois sa tache finie : le dire.
        my (undef, $busy) = eval { agent_idle() };
        $busy = '' unless ($busy // '') =~ /^agent occupe/;
        require LWP::UserAgent;
        my $ua = LWP::UserAgent->new(timeout => 20);
        $ua->no_proxy($ip);
        my $res = $ua->get("http://$ip:$port/now");
        if ($res->is_success) {
            # Page de l'agent (titre, OK, lien de retour) : seul ce qui sort de l'ordinaire est rapporte.
            my $text = $res->decoded_content // '';
            $text =~ s/<[^>]+>/ /g;
            $text =~ s/\b(?:GLPI-Agent|OK|Back)\b//g;
            $text =~ s/\s+/ /g;
            $text =~ s/^ | $//g;
            return (1, 'GLPI Agent a accepte la demande : ' . ($busy ne '' ? "$busy, il contactera GLPI une fois sa tache finie. Toujours rien plus tard : commande \"Relancer GLPI Agent\"."
                    : 'il contacte GLPI maintenant (inventaire, taches de decouverte et de releve).')
                . ($text ne '' ? ' Reponse : ' . substr($text, 0, 300) : ''), '');
        }
        # Refus de l'agent (adresse pas dans httpd-trust), ou agent qui ne repond pas du tout (service arrete).
        return (0, '', $res->code == 403
            ? "GLPI Agent refuse la demande (403) : son reglage httpd-trust doit autoriser $ip"
            : 'GLPI Agent ne repond pas (' . $res->status_line . ') : service arrete ?');
    }
    if ($cmd eq 'agent_restart') {
        my $out;
        if ($WIN) {
            $out = `powershell.exe -NoProfile -NonInteractive -Command "Get-Service | Where-Object { \$_.Name -like 'glpi-agent*' -or \$_.DisplayName -like 'GLPI Agent*' } | Select-Object -First 1 | Restart-Service -Force -PassThru | Select-Object -ExpandProperty Status" 2>&1`;
        } elsif ($MAC) {
            $out = `launchctl kickstart -k system/com.teclib.glpi-agent 2>&1`;
        } else {
            $out = `(systemctl restart glpi-agent || service glpi-agent restart) 2>&1`;
        }
        my $rc = $? >> 8;
        $out = error_text($out // '');
        $out =~ s/\s+/ /g;
        $out =~ s/^ | $//g;
        my ($idle) = eval { sleep 5; agent_idle() };
        return $rc == 0 ? (1, 'GLPI Agent relance' . ($idle ? ', il repond.' : ', il ne repond pas encore.') . ($out ne '' ? " ($out)" : ''), '')
            : (0, '', "relance refusee (code $rc) : " . substr($out, 0, 200));
    }
    return (0, '', "commande inconnue de ce script : $cmd");
}

sub run_commands {
    my ($cfg, $key, $commands) = @_;
    my $begin = time;
    foreach my $command (@$commands) {
        next unless ref $command eq 'HASH' && ($command->{id} // '') =~ /^\d+$/;
        my ($ok, $output, $error);
        if (time - $begin > $COMMAND_BUDGET) {
            ($ok, $output, $error) = (0, '', 'temps des commandes depasse sur ce passage');
        } else {
            ($ok, $output, $error) = eval { run_command($command) };
            ($ok, $output, $error) = (0, '', 'commande interrompue : ' . ($@ // '')) unless defined $ok;
        }
        $TALLY{commandes}++;
        # Textes de Windows (reseau, services) en cp1252 : ramenes en texte lisible par GLPI.
        my (undef, $answer) = api('cmdresult', { id => $command->{id}, ok => $ok ? JSON::PP::true : JSON::PP::false,
            output => substr(error_text($output // ''), 0, 2_000_000), error => substr(error_text($error // ''), 0, 250) }, cfg => $cfg, key => $key);
        logline(sprintf('Commande %s (#%d) demandee par GLPI : %s%s.', $command->{cmd} // '?', $command->{id}, $ok ? 'faite' : 'en echec',
            $answer && $answer->{ok} ? '' : ', resultat non recu par GLPI'));
    }
    return;
}

mkdir $DIR unless -d $DIR;
my $command = shift @ARGV // 'run';
my $rc;
if ($command eq 'test') {
    $rc = cmd_test(@ARGV);
} elsif ($command eq 'capture') {
    $rc = cmd_capture(@ARGV);
} elsif ($command eq 'enroll') {
    $rc = cmd_enroll();
} else {
    # Un seul passage a la fois : un releve long ne se double pas d'un second.
    my $lock_file = File::Spec->catfile($DIR, 'sonde.lock');
    my $lock;
    if (!open $lock, '>>', $lock_file) {
        # Dossier de la sonde inutilisable : rien ne peut s'ecrire, pas meme la file. Le lanceur le signale (code 3).
        print STDERR "Dossier $DIR inutilisable : $!\n";
        exit 3;
    }
    if (!flock $lock, LOCK_EX | LOCK_NB) {
        logline('Passage precedent encore en cours : celui-ci ne fait rien.') if $command eq 'run';
        exit 0;
    }
    $rc = eval { $command eq 'result' ? cmd_result() : cmd_run() };
    if (!defined $rc) {
        # Erreur inattendue : dans le journal, et dans la file pour GLPI. Le lanceur voit le code 250 : deja signale.
        # Pas 1 : perl, quand il s'arrete net, sort avec le dernier code d'erreur du systeme (1, 10, 25...), et le
        # lanceur doit pouvoir distinguer un arret net d'une erreur deja confiee a la file.
        my $error = $@ // 'sans detail';
        logline('Erreur inattendue : ' . $error);
        queue_error('script', 'exception', "Erreur inattendue ($command)", $error);
        $rc = $command eq 'run' && first_pass() ? 252 : 250;
    }
    close $lock;
}
exit $rc;
