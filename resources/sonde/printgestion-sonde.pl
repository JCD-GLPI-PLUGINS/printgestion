#!/usr/bin/perl
# Print Gestion - script de sonde : mise a jour de GLPI Agent et releve d'etat des imprimantes.
#
# Pose sur le PC d'une sonde par le fichier d'installation de Print Gestion (ou par la consigne de la sonde), lance
# par une tache planifiee (Windows), une ligne de cron.d (Linux) ou un service launchd (macOS), toutes les 30 minutes
# et au demarrage du PC. Il tourne avec le perl de GLPI Agent et ses propres modules : rien a installer en plus.
#
# Ce qu'il fait, et rien d'autre :
#  - il demande a GLPI ce qu'il attend de lui (front/probe.php, cle propre a cette sonde) ;
#  - la nuit (3 h, ou au premier passage apres une nuit manquee), il compare la version de l'agent a celle du parc ;
#    si GLPI le demande, il telecharge l'installeur officiel DEPUIS LE SERVEUR GLPI, controle son empreinte SHA-256,
#    verifie que l'agent est au repos, puis rend la main au lanceur (code 10) qui installe et rend compte ;
#  - au rythme des releves de l'entite (bloc 4 de l'onglet Deploiement Agent), il lit l'etat des imprimantes que
#    GLPI lui confie (erreurs, alertes, texte de l'ecran, consommables) et l'envoie tel quel : c'est GLPI qui
#    interprete. Une imprimante qui ne repond pas ne bloque pas les autres.
#
# Ses propres erreurs (GLPI injoignable, releve interrompu ou non recu, GLPI Agent arrete, nouvelle version refusee,
# erreur inattendue) vont dans une file, erreurs.json, envoyee a GLPI au debut du passage suivant et videe seulement
# quand GLPI l'a toute recue : rien ne se perd pendant une coupure. Ce que le script ne peut pas dire (perl
# introuvable, script arrete net), le lanceur le signale lui-meme. Signaler une erreur ne fait jamais echouer le
# passage : chaque ecriture de la file est protegee.
#
# Aucun mot de passe dans ce fichier. La cle de la sonde est dans sonde.key, lisible par le seul compte systeme.
# Les messages du journal sont en ASCII : il se lit dans n'importe quelle console.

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
use File::Spec;
use JSON::PP;
use Digest::SHA;
use POSIX ();

use constant SONDE_VERSION => 2;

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

# File d'erreurs bornee : la meme erreur se compte, elle ne s'ajoute pas.
my $QUEUE_MAX = 50;

# Bornes : un poste qui suit beaucoup d'imprimantes ne doit pas tourner indefiniment.
my $STATUS_BUDGET = 20 * 60;
my $NIGHT_HOUR    = 3;
my $CATCH_UP      = 26 * 3600;
my $AGENT_PORT    = 62354;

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

# La file envoyee a GLPI, videe seulement quand il a tout recu. Faux si elle attend encore.
sub flush_queue {
    my ($cfg, $key) = @_;
    my $queue = eval { read_queue() } // [];
    return 1 unless @$queue;
    my ($code, $data, $status) = eval { api('report', { events => $queue }, cfg => $cfg, key => $key) };
    if ($data && $data->{ok} && ($data->{received} // -1) == scalar @$queue) {
        unlink $QUEUE;
        logline(sprintf('%d erreur(s) de la sonde transmise(s) a GLPI.', scalar @$queue));
        return 1;
    }
    return 0;
}

# La cle ne doit etre lisible que par le compte systeme : SYSTEM et Administrateurs (SID, pas les noms traduits)
# sous Windows, root sous Linux et macOS.
sub protect {
    my ($path) = @_;
    if ($WIN) {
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
    my $url = $cfg->{endpoint} . '?a=' . $action . ($opt{query} // '');
    my $req = HTTP::Request->new($method => $url);
    $req->header('X-PrintGestion-Key' => $opt{key}) if defined $opt{key};
    $req->header('X-PrintGestion-Enroll' => $opt{enroll}) if defined $opt{enroll};
    $req->header('User-Agent' => 'PrintGestion-sonde/' . SONDE_VERSION);
    if (defined $payload) {
        $req->header('Content-Type' => 'application/json');
        $req->content($JSON->encode($payload));
    }
    my $ua = http();
    my $res = $client_kind eq 'agent'
        ? $ua->request($req, $opt{file}, undef, $opt{timeout})
        : $ua->request($req, $opt{file});
    return ($res->code, $opt{file} ? '' : ($res->decoded_content(charset => 'none') // ''), $res->status_line);
}

# Appel de la page de GLPI : la reponse est du JSON, refus compris (" cle refusee ").
sub api {
    my ($action, $payload, %opt) = @_;
    my ($code, $body, $status) = request('POST', $action, $payload, %opt);
    my $data = $body =~ /^\s*\{/ ? eval { $JSON->decode($body) } : undef;
    return ($code, ref $data eq 'HASH' ? $data : undef, $status);
}

# ---------------------------------------------------------------- agent au repos

sub agent_idle {
    my $port = $AGENT_PORT;
    my $config = agent_config();
    $port = $config->{'httpd-port'} if $config && $config->{'httpd-port'} && $config->{'httpd-port'} =~ /^\d+$/;
    require LWP::UserAgent;
    my $ua = LWP::UserAgent->new(timeout => 10);
    $ua->no_proxy('127.0.0.1');
    my $res = $ua->get("http://127.0.0.1:$port/status");
    return (0, 'agent injoignable sur 127.0.0.1:' . $port) unless $res->is_success;
    my $text = $res->decoded_content // '';
    return $text =~ /waiting/ ? (1, '') : (0, 'agent occupe (' . substr($text, 0, 60) . ')');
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
        computer => $cfg->{computer} // '',
        platform => platform(),
        asset    => asset(),
        agent    => agent_version(),
        deviceid => agent_deviceid(),
        sonde    => SONDE_VERSION,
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
    my ($code, $data, $status) = api('enroll', hello_payload($cfg, auto => ($ENV{PG_AUTO} // '1') eq '1' ? 1 : 0), cfg => $cfg, enroll => $token);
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
    $state->{last_check} = time;
    write_json($STATE, $state);
    logline('Sonde enregistree aupres de GLPI (' . $cfg->{endpoint} . ').');
    print "OK\n";
    return 0;
}

sub cmd_run {
    my ($cfg, $key) = load_identity();
    if (!$cfg->{endpoint} || $key !~ /^[0-9a-f]{64}$/) {
        logline('Sonde non enregistree (sonde.cfg ou sonde.key absent) : rien a faire.');
        return 0;
    }
    # Le passage precedent s'est-il termine normalement ? GLPI referme alors les erreurs de script et de lanceur.
    my $state = read_json($STATE);
    my $previous_ok = !$state->{run_start} || ($state->{run_end} // 0) >= $state->{run_start} ? 1 : 0;
    $state->{run_start} = time;
    queue_error('script', 'fichiers', "etat.json non ecrit dans $DIR", "$!") unless write_json($STATE, $state);
    my $rc = run_pass($cfg, $key, $state, $previous_ok);
    # Fin normale du passage (mise a jour confiee au lanceur comprise) : notee pour le passage suivant.
    my $end = read_json($STATE);
    $end->{run_end} = time;
    write_json($STATE, $end);
    return $rc;
}

sub run_pass {
    my ($cfg, $key, $state, $previous_ok) = @_;
    my $now   = time;
    my $hour  = (localtime $now)[2];
    my $night = $hour == $NIGHT_HOUR || !$state->{last_check} || $now - $state->{last_check} > $CATCH_UP ? 1 : 0;

    # Une installation interrompue (PC eteint pendant la mise a jour) : son compte rendu d'abord.
    if (-f File::Spec->catfile($WORK, 'maj.json')) {
        logline('Compte rendu d une mise a jour precedente, interrompue avant la fin.');
        cmd_result();
    }

    # GLPI Agent repond-il ? Sinon, plus d'inventaire ni de decouverte sur ce PC : a dire a GLPI.
    my $agent_up = agent_reachable();
    if (defined $agent_up && !$agent_up) {
        logline('GLPI Agent ne repond pas sur son interface locale (service arrete ?) : signale a GLPI.');
        queue_error('agent', 'injoignable', 'GLPI Agent ne repond pas sur 127.0.0.1', '');
    }

    # Les erreurs en attente d'abord : GLPI les recoit avant d'apprendre que ce passage-ci se passe bien.
    flush_queue($cfg, $key);

    my %extra = (night => $night, previous_ok => $previous_ok);
    $extra{agent_up} = $agent_up if defined $agent_up;
    my ($code, $hello, $status) = api('hello', hello_payload($cfg, %extra), cfg => $cfg, key => $key);
    if (!$hello) {
        logline("GLPI n'a pas repondu correctement ($status) : rien n'est fait, nouvel essai au prochain passage.");
        # Signale a GLPI quand la liaison revient : depuis quand, combien de passages manques.
        queue_error('connexion', 'injoignable', $status, "code $code");
        return 0;
    }
    if (!$hello->{ok}) {
        logline('GLPI refuse cette sonde (' . ($hello->{error} // 'sans motif') . ") : cle retiree dans GLPI, ou sonde a reinstaller.");
        return 0;
    }
    $state->{last_hello} = $now;
    # Ce que la verification de nuit a conclu, meme quand il n'y a rien a faire : le journal le dit.
    my %check = (
        uptodate    => 'GLPI Agent ' . agent_version() . ' est dans la version du parc : rien a faire.',
        manual      => 'version ' . ($hello->{target} // '?') . ' disponible ; mise a jour laissee au technicien (bouton dans GLPI).',
        noinstaller => 'installeur de la version ' . ($hello->{target} // '?') . ' absent du serveur GLPI : rien n est fait.',
    );
    logline('Verification de version : ' . $check{$hello->{check}}) if $hello->{check} && $check{$hello->{check}};
    $state->{last_check} = $now if $night && !$hello->{update};
    write_json($STATE, $state);

    # Nouvelle version de ce script : deposee a cote, le lanceur la met en place au passage suivant.
    if ($hello->{sonde} && ($hello->{sonde}{version} // 0) > SONDE_VERSION && ($hello->{sonde}{sha256} // '') =~ /^[0-9a-f]{64}$/) {
        my $new = File::Spec->catfile($DIR, 'printgestion-sonde.pl.new');
        my ($c) = request('GET', 'sonde', undef, cfg => $cfg, key => $key, file => $new);
        my $sha = -f $new ? Digest::SHA->new(256)->addfile($new, 'b')->hexdigest : '';
        if ($c == 200 && $sha eq $hello->{sonde}{sha256}) {
            logline('Nouvelle version du script de sonde recue (' . $hello->{sonde}{version} . ') : en place au prochain passage.');
        } else {
            unlink $new;
            logline("Nouvelle version du script de sonde refusee (code $c, empreinte differente ou telechargement interrompu).");
            queue_error('script', 'nouvelle_version', "Nouvelle version refusee (code $c)", '');
        }
    }

    # Releve d'etat des imprimantes, au rythme de l'entite. Une erreur ici n'arrete pas le passage : elle est
    # signalee, et la mise a jour de l'agent suit.
    if ($hello->{status} && $hello->{status}{due} && ref $hello->{status}{printers} eq 'ARRAY') {
        my $done = eval {
            my @printers = @{$hello->{status}{printers}};
            my @readings;
            my $begin = time;
            foreach my $printer (@printers) {
                if (time - $begin > $STATUS_BUDGET) {
                    push @readings, { id => $printer->{id}, ip => $printer->{ip}, ok => JSON::PP::false, error => 'temps du releve depasse, imprimante non lue' };
                    next;
                }
                my $reading = eval { read_printer($printer) };
                $reading //= { id => $printer->{id}, ip => $printer->{ip}, ok => JSON::PP::false, error => 'lecture interrompue : ' . ($@ // '') };
                push @readings, $reading;
            }
            my $read = scalar grep { $_->{ok} } @readings;
            my ($c, $answer, $st) = api('status', { readings => \@readings, seconds => time - $begin }, cfg => $cfg, key => $key);
            my $received = $answer && $answer->{ok};
            logline(sprintf('Releve d etat : %d imprimante(s) lue(s) sur %d en %d s, %s.', $read, scalar @printers, time - $begin,
                $received ? 'recu par GLPI' : "NON recu par GLPI ($st)"));
            queue_error('releve', 'envoi', "Releve non recu par GLPI ($st)", "code $c") unless $received;
            1;
        };
        if (!$done) {
            my $error = $@ // 'sans detail';
            logline("Releve d etat interrompu : $error");
            queue_error('releve', 'exception', 'Releve interrompu', $error);
        }
    }

    # Mise a jour de l'agent, si GLPI la demande.
    my $update = $hello->{update};
    return 0 unless $update && ref $update eq 'HASH';
    my $target = $update->{version} // '';
    my $from   = agent_version();
    if ($target eq '' || ($update->{sha256} // '') !~ /^[0-9a-f]{64}$/ || ($update->{file} // '') !~ /^[A-Za-z0-9._-]+$/) {
        logline('Consigne de mise a jour incomplete : ignoree.');
        return 0;
    }
    my ($idle, $why) = agent_idle();
    if (!$idle) {
        logline("Mise a jour vers $target reportee : $why.");
        api('result', { from => $from, to => $target, outcome => 'busy', reason => ($why =~ /injoignable/ ? 'unreachable' : 'busy'), message => $why }, cfg => $cfg, key => $key);
        return 0;
    }
    mkdir $WORK unless -d $WORK;
    # Le dossier de travail repart vide : l'installeur garde apres un echec precedent n'y reste pas. Lu par readdir
    # plutot que glob, qui coupe aux espaces et lit autrement les barres obliques inverses de Windows.
    if (opendir my $dh, $WORK) {
        unlink grep { -f $_ } map { File::Spec->catfile($WORK, $_) } grep { $_ ne '.' && $_ ne '..' } readdir $dh;
        closedir $dh;
    }
    my $file = File::Spec->catfile($WORK, $update->{file});
    logline("Mise a jour de GLPI Agent $from vers $target : telechargement depuis le serveur GLPI.");
    my ($c, undef, $st) = request('GET', 'installer', undef, cfg => $cfg, key => $key, file => $file, timeout => 1800);
    my $sha = -f $file ? Digest::SHA->new(256)->addfile($file, 'b')->hexdigest : '';
    if ($c != 200 || $sha ne $update->{sha256}) {
        unlink $file;
        my $reason = $c != 200 ? 'download' : 'checksum';
        my $msg = $c != 200 ? "telechargement refuse ou interrompu ($st)" : 'empreinte differente de celle verifiee par GLPI : fichier refuse';
        logline("Mise a jour vers $target abandonnee : $msg.");
        my (undef, $answer) = api('result', { from => $from, to => $target, outcome => 'failed', reason => $reason, status => $st, message => $msg }, cfg => $cfg, key => $key);
        queue_error('maj', 'compte_rendu', "mise a jour vers $target abandonnee : $msg", '') unless $answer && $answer->{ok};
        return 0;
    }
    # La commande d'installation, ecrite pour le lanceur : il la joue une fois ce script termine, quand plus rien
    # n'utilise les fichiers de l'agent. Memes reglages qu'avant : l'installeur relit ceux du poste.
    my $code_file = File::Spec->catfile($WORK, 'code.txt');
    my $log_file  = File::Spec->catfile($WORK, 'installeur.log');
    my $script;
    if ($WIN) {
        $script = join("\r\n",
            '@echo off',
            'start "" /wait msiexec.exe /i "' . $file . '" /qn /norestart ADDLOCAL=' . ($update->{addlocal} // 'feat_AGENT,feat_NETINV') . ' /l*v "' . $log_file . '"',
            # Redirection en tete : "echo 0>fichier" serait lu comme une redirection du flux 0, et le code perdu.
            '>"' . $code_file . '" echo %ERRORLEVEL%',
            '');
        write_file(File::Spec->catfile($WORK, 'commande.cmd'), $script);
    } else {
        my $q = sub { my $s = shift; $s =~ s/'/'\\''/g; "'$s'" };
        $script = join("\n",
            '#!/bin/sh',
            $MAC
                ? 'installer -pkg ' . $q->($file) . ' -target / >' . $q->($log_file) . ' 2>&1'
                : 'perl ' . $q->($file) . ' --install --type=network --silent >' . $q->($log_file) . ' 2>&1',
            'echo $? >' . $q->($code_file),
            '');
        write_file(File::Spec->catfile($WORK, 'commande.sh'), $script);
        chmod 0700, File::Spec->catfile($WORK, 'commande.sh');
    }
    write_json(File::Spec->catfile($WORK, 'maj.json'), { from => $from, to => $target, file => $file, at => time });
    logline("Installeur $update->{file} verifie (SHA-256) : installation lancee par le lanceur.");
    return 10;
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
    if (!$ok) {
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
    logline($ok ? "GLPI Agent mis a jour : $plan->{from} -> $plan->{to}." : "Mise a jour vers $plan->{to} en echec : $message" . ($message =~ /\.\z/ ? '' : '.'));
    if ($cfg->{endpoint} && $key =~ /^[0-9a-f]{64}$/) {
        my (undef, $answer) = eval { api('result', { from => $plan->{from}, to => $plan->{to}, outcome => $ok ? 'done' : 'failed', reason => $ok ? '' : 'install',
            code => $rc, found => $now_version, details => $details, message => $message },
            cfg => $cfg, key => $key) };
        # GLPI injoignable a cet instant : le compte rendu part dans la file, il arrivera au passage suivant.
        if (!($answer && $answer->{ok})) {
            if ($ok) {
                queue_error('maj', 'compte_rendu_ok', "$plan->{from} -> $plan->{to}", '');
            } else {
                queue_error('maj', 'compte_rendu', "mise a jour vers $plan->{to} en echec : $message", $details);
            }
        }
    }
    if ($ok) {
        my $state = read_json($STATE);
        $state->{last_check} = time;
        write_json($STATE, $state);
    }
    # L'installeur et son journal sont gardes apres un echec (reinstallation a la main, diagnostic) ; effaces sinon.
    if ($ok) {
        unlink $plan->{file} if $plan->{file};
        unlink File::Spec->catfile($WORK, 'installeur.log');
    }
    unlink map { File::Spec->catfile($WORK, $_) } qw(maj.json code.txt commande.cmd commande.sh);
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
# format .snmprec : on la rejoue ensuite dans un simulateur pour reproduire une imprimante reelle. Le fichier contient
# le nom, le lieu et le numero de serie de l'imprimante : a transmettre, jamais a publier.
sub cmd_capture {
    my ($ip, $community, $file) = @_;
    if (!defined $ip || $ip eq '') {
        print "Usage : capture <adresse IP> [communaute] [fichier]   (SNMP v3 : variables PG_SNMP_USER...)\n";
        return 2;
    }
    my ($snmp, $error) = open_snmp(manual_printer($ip, $community));
    if (!$snmp) {
        print "ERREUR $error\n";
        return 1;
    }
    # Valeurs brutes : octets en hexadecimal, TimeTicks en centiemes, comme les envoie l'imprimante.
    $snmp->{session}->translate(0) if $snmp->{session} && $snmp->{session}->can('translate');
    my @lines;
    push @lines, snmprec_lines($snmp, $_) foreach ('.1.3.6.1.2.1.1', '.1.3.6.1.2.1.25.3', '.1.3.6.1.2.1.43');
    if (!@lines) {
        print "ERREUR rien a capturer (imprimante sans Printer-MIB, ou acces refuse)\n";
        return 1;
    }
    my $by_oid = sub { my @x = split /\./, $a->[0]; my @y = split /\./, $b->[0];
        for my $i (0 .. ($#x < $#y ? $#x : $#y)) { return $x[$i] <=> $y[$i] if $x[$i] != $y[$i]; } return @x <=> @y; };
    $file = "capture-$ip.snmprec" unless defined $file && $file ne '';
    if (!write_file($file, join('', map { "$_->[1]\n" } sort $by_oid @lines))) {
        print "ERREUR fichier $file non ecrit\n";
        return 1;
    }
    print 'OK ' . scalar(@lines) . " valeurs : $file\n";
    return 0;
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
        $rc = 250;
    }
    close $lock;
}
exit $rc;
