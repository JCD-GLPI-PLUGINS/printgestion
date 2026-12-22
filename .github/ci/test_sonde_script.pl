#!/usr/bin/perl
# Script de sonde (1.0.4), sans GLPI ni agent : ses sous-programmes joues pour de vrai dans un dossier jetable, avec
# une horloge et une attente simulees (aucune vraie attente, aucun appel reseau).
#  - un passage attend son tour d'etalement AVANT de lire sa cle et son etat ; rien n'est ecrit avant l'attente ;
#  - une pose faite pendant l'attente (fichier d'installation relance) l'interrompt : le passage part avec la nouvelle
#    cle et garde ce que la pose a ecrit (enroll_sha) ;
#  - le bilan de la veille s'ecrit une fois, apres l'attente, et le bilan du jour repart de ce passage ;
#  - la fin du releve se compte depuis l'heure d'avant l'attente ;
#  - marque de telechargement : posee pendant le telechargement, retiree quand maj.json prend le relais, retiree (avec
#    le dossier maj) quand un passage la trouve orpheline ; dossier maj retire apres une mise a jour reussie, garde
#    apres un echec (installeur garde) ;
#  - champ facultatif « catchup » : 0 a 3 h (heure du PC), 1 pour le rattrapage d'une nuit manquee, absent sinon ;
#  - horloge du PC reculee pendant l'attente : jamais plus de 10 minutes de sommeil ;
#  - file d'erreurs transmise : une ligne seulement pour des erreurs qui attendaient d'un passage precedent ;
#  - GLPI injoignable (reponse faite par LWP) : aucune ligne « reponse illisible » ;
#  - TAG de l'entite change dans GLPI (1.0.5) : pose a la place de l'ancien dans la configuration de l'agent (fichiers
#    temporaires ; double du registre Windows, jamais celui du poste), relu, l'agent relance une seule fois et au repos ;
#    au moindre doute, l'ancien TAG reste ; plusieurs changements de suite, consigne qui va et vient, fichier d'installation
#    relance entre-temps ;
#  - nouvelle version du script qui rate son premier passage, meme sur une erreur rattrapee : code 252, et le lanceur
#    (copie jouee dans un dossier jetable) remet l'ancienne.
#
# Usage : perl test_sonde_script.pl <resources/sonde/printgestion-sonde.pl> — code de sortie 1 au moindre echec.

use strict;
use warnings;
use File::Temp ();
use File::Spec;
use File::Path ();
use POSIX ();
use Time::Local ();
use Digest::SHA ();
use JSON::PP ();

our $NOW;
our @TRACE;
our $SLEEP_HOOK;
BEGIN {
    # Horloge et attente simulees, posees avant la compilation du script : ses appels a time et sleep passent ici.
    *CORE::GLOBAL::time  = sub () { defined $main::NOW ? $main::NOW : CORE::time() };
    *CORE::GLOBAL::sleep = sub (;$) {
        my $s = shift // 0;
        push @main::TRACE, "sleep $s";
        $main::NOW += $s;
        $main::SLEEP_HOOK->() if $main::SLEEP_HOOK;
        return $s;
    };
}

my $script_path = shift @ARGV // File::Spec->catfile('resources', 'sonde', 'printgestion-sonde.pl');
open my $fh, '<:raw', $script_path or die "Script introuvable : $script_path\n";
my $source = do { local $/; <$fh> };
close $fh;
$source =~ s/\r\n/\n/g;

our $TEST_DIR = File::Temp::tempdir(CLEANUP => 1);
# Dossier de la sonde et journal dans le dossier jetable ; pas de lancement du passage (la fin du script s'en va).
my $whole = $source;
my $n = 0;
$n += ($source =~ s/^my \$DIR\s*=.*$/my \$DIR = \$main::TEST_DIR;/m);
$n += ($source =~ s/^my \$LOG\s*=.*$/my \$LOG = File::Spec->catfile(\$DIR, 'sonde.log');/m);
# Acces pour l'essai, dans la portee du script : fin du releve du passage, remise a zero du bilan du passage, systeme.
$n += ($source =~ s/^mkdir \$DIR unless -d \$DIR;.*\z/sub test_deadline { return \$status_deadline }\nsub test_reset { %TALLY = (); \$status_deadline = 0; return }\nsub test_windows { (\$WIN) = \@_; return }\n/ms);
die "Script de sonde : lignes attendues introuvables (DIR, LOG, lancement), $n sur 3\n" unless $n == 3;
{
    no strict;
    no warnings;
    eval "package main;\n$source\n1;" or die "Script de sonde non charge : $@\n";
}

my $failures = 0;
sub check {
    my ($what, $got, $expected) = @_;
    my $json = JSON::PP->new->canonical->allow_nonref;
    my $ok = $json->encode($got) eq $json->encode($expected);
    $failures++ unless $ok;
    print(($ok ? 'OK   ' : 'ECHEC') . " $what" . ($ok ? '' : "\n      attendu : " . $json->encode($expected) . "\n      obtenu  : " . $json->encode($got)) . "\n");
}

# Sous-programmes du script entoures pour noter l'ordre, ou remplaces (reseau, agent, droits du dossier).
my %orig;
sub wrap {
    my ($name, $code) = @_;
    no strict 'refs';
    no warnings 'redefine';
    $orig{$name} //= \&{"main::$name"};
    *{"main::$name"} = $code;
}
my $base = sub { (File::Spec->splitpath($_[0]))[2] };
wrap('load_identity', sub { push @TRACE, 'load_identity'; $orig{load_identity}->(@_) });
wrap('read_json',     sub { push @TRACE, 'read_json ' . $base->($_[0]); $orig{read_json}->(@_) });
wrap('write_json',    sub { push @TRACE, 'write_json ' . $base->($_[0]); $orig{write_json}->(@_) });
wrap('daily_summary', sub { push @TRACE, 'daily_summary'; $orig{daily_summary}->(@_) });
wrap('secure_dir',    sub { 1 });
our @RUN_PASS;
wrap('run_pass', sub {
    my ($cfg, $key, $state) = @_;
    push @TRACE, 'run_pass';
    push @RUN_PASS, { key => $key, enroll_sha => $state->{enroll_sha} // '', deadline => main::test_deadline() };
    return 0;
});

my $dir   = $TEST_DIR;
my $cfg_f = File::Spec->catfile($dir, 'sonde.cfg');
my $key_f = File::Spec->catfile($dir, 'sonde.key');
my $st_f  = File::Spec->catfile($dir, 'etat.json');
my $log_f = File::Spec->catfile($dir, 'sonde.log');
my $work  = File::Spec->catdir($dir, 'maj');
my $mark  = File::Spec->catfile($work, 'telechargement.encours');
my $J     = JSON::PP->new->utf8->canonical;
sub put  { my ($p, $c) = @_; open my $o, '>:raw', $p or die "$p : $!"; print $o $c; close $o; }
sub slurp { my ($p) = @_; open my $i, '<:raw', $p or return ''; local $/; my $c = <$i>; close $i; return $c; }
sub state_now { my $c = slurp($st_f); return $c eq '' ? {} : $J->decode($c); }

my $K1 = 'a' x 64;
my $K2 = 'b' x 64;
my @today = localtime(CORE::time());
my $at_0707 = Time::Local::timelocal(0, 7, 10, $today[3], $today[4], $today[5]);   # 10:07:00, heure du PC
my $today     = POSIX::strftime('%Y-%m-%d', localtime $at_0707);
my $yesterday = POSIX::strftime('%Y-%m-%d', localtime($at_0707 - 86400));
my $offset1   = main::spread_offset($K1);
die "Cle d'essai : decalage trop court pour l'essai ($offset1 s)\n" if $offset1 < 20;

sub fresh {
    File::Path::remove_tree($work);
    unlink $log_f;
    put($cfg_f, '{"endpoint":"https://glpi.example.test/plugins/printgestion/front/probe.php","computer":"PC-ACCUEIL"}');
    put($key_f, "$K1\n");
    put($st_f, $J->encode({ last_hello => $at_0707 - 1800, enroll_sha => 'ancienne', bilan => { date => $yesterday, passages => 3, joint => 3 } }));
    @TRACE = ();
    @RUN_PASS = ();
    $SLEEP_HOOK = undef;
    $main::NOW = $at_0707;
    main::test_reset();
}
sub first_index { my ($what) = @_; for my $i (0 .. $#TRACE) { return $i if $TRACE[$i] eq $what } return -1; }

# ── 1. Passage a son heure, sans rien pendant l'attente ─────────────────────────
fresh();
main::cmd_run();
my $first_sleep = first_index("sleep 5");
my ($last_sleep) = grep { $TRACE[$_] =~ /^sleep / } reverse 0 .. $#TRACE;
check('avant l\'attente : seulement la cle, la configuration et l\'etat, pour la calculer, rien d\'ecrit',
    [@TRACE[0 .. $first_sleep - 1]], ['load_identity', 'read_json sonde.cfg', 'read_json etat.json']);
my $slept = 0;
$slept += $_ for map { /^sleep (\d+)$/ ? $1 : () } @TRACE;
check('attente : le decalage de la sonde, par pas de 5 s', $slept, $offset1);
check('pendant l\'attente : seulement le regard sur une pose (etat relu), rien d\'ecrit',
    [grep { !/^sleep / } @TRACE[$first_sleep .. $last_sleep + 1]], [('read_json etat.json') x scalar(grep { /^sleep / } @TRACE)]);
check('apres l\'attente : cle, etat, bilan de la veille, debut du passage note, puis le passage',
    [@TRACE[$last_sleep + 2 .. $last_sleep + 7]],
    ['load_identity', 'read_json sonde.cfg', 'read_json etat.json', 'daily_summary', 'write_json etat.json', 'run_pass']);
check('fin du releve comptee depuis l\'heure d\'avant l\'attente (10:07 + 20 min)', $RUN_PASS[0]{deadline}, $at_0707 + 1200);
my @bilans = grep { /Bilan du / } split /\n/, slurp($log_f);
check('bilan de la veille : une ligne', [map { /Bilan du (\S+)/ ? $1 : () } @bilans], [$yesterday]);
check('bilan du jour : repart de ce passage', state_now()->{bilan}, { date => $today, passages => 1 });

# ── 2. Pose pendant l'attente (fichier d'installation relance) ──────────────────
fresh();
my $steps = 0;
$SLEEP_HOOK = sub {
    return unless ++$steps == 2;
    # Ce que fait cmd_enroll : la cle d'abord, puis l'etat (enroll_sha, enrolled_at, ligne d'etat oubliee).
    put($key_f, "$K2\n");
    my $s = state_now();
    $s->{enroll_sha}  = 'nouvelle';
    $s->{enrolled_at} = $main::NOW;
    $s->{last_check}  = $main::NOW;
    put($st_f, $J->encode($s));
};
main::cmd_run();
check('pose pendant l\'attente : attente interrompue au pas suivant', scalar(grep { /^sleep / } @TRACE), 2);
check('le passage part avec la nouvelle cle et garde ce que la pose a ecrit', [$RUN_PASS[0]{key}, $RUN_PASS[0]{enroll_sha}], [$K2, 'nouvelle']);
my $end = state_now();
check('etat final : enroll_sha et enrolled_at de la pose gardes (relancer le meme fichier reste reconnu)', [$end->{enroll_sha}, $end->{enrolled_at} ? 1 : 0], ['nouvelle', 1]);
@bilans = grep { /Bilan du / } split /\n/, slurp($log_f);
check('bilan de la veille : toujours une seule ligne', scalar @bilans, 1);

# ── 3. Passage hors de son heure (demarrage du PC, a la main) : pas d'attente ───
fresh();
$main::NOW = $at_0707 + 15 * 60;   # 10:22, plus de 10 min apres l'heure prevue
main::cmd_run();
check('hors de son heure : aucune attente, aucune fin de releve avancee', [scalar(grep { /^sleep / } @TRACE), $RUN_PASS[0]{deadline}], [0, 0]);

# ── 4. Marque de telechargement orpheline (PC eteint pendant le telechargement) ─
fresh();
mkdir $work;
put($mark, "1\n");
put(File::Spec->catfile($work, 'agent.msi'), 'debut');
my $seen_at_wait;
$SLEEP_HOOK = sub { $seen_at_wait //= [-e $mark ? 1 : 0, -d $work ? 1 : 0] };
main::cmd_run();
check('marque orpheline : retiree avec le dossier maj avant l\'attente', $seen_at_wait, [0, 0]);
fresh();
mkdir $work;
put($mark, "1\n");
put(File::Spec->catfile($work, 'maj.json'), '{"to":"1.15"}');
main::cmd_run();
check('marque orpheline a cote de maj.json : marque retiree, installation a rendre gardee', [-e $mark ? 1 : 0, -f File::Spec->catfile($work, 'maj.json') ? 1 : 0], [0, 1]);

# ── 5. Telechargement de l'installeur : la marque, puis maj.json ───────────────
my $content = 'installeur officiel';
my $update  = { version => '1.15', sha256 => Digest::SHA::sha256_hex($content), size => length $content, file => 'agent.msi' };
my $mark_during;
wrap('agent_config', sub { {} });
wrap('agent_idle',   sub { (1, '') });
wrap('agent_version', sub { '1.14' });
our @API;
wrap('api', sub { push @API, [@_[0, 1]]; return (200, { ok => 1 }, 'OK'); });
wrap('request', sub {
    my ($method, $action, $payload, %opt) = @_;
    $mark_during = -e $mark ? 1 : 0;
    put($opt{file}, $opt{corrupt} ? 'autre' : $content) if $opt{file};
    return (200, '', 'OK', 0);
});
fresh();
my $rc = main::prepare_update({}, $K1, $update);
check('installeur verifie : code 10, marque pendant le telechargement, maj.json ensuite, marque retiree',
    [$rc, $mark_during, -f File::Spec->catfile($work, 'maj.json') ? 1 : 0, -e $mark ? 1 : 0], [10, 1, 1, 0]);
fresh();
$rc = main::prepare_update({}, $K1, { %$update, sha256 => '0' x 64 });
check('empreinte refusee : dossier maj retire, marque comprise', [$rc, -d $work ? 1 : 0], [0, 0]);

# ── 6. Compte rendu de l'installation : dossier maj retire apres un succes ─────
fresh();
mkdir $work;
put(File::Spec->catfile($work, 'agent.msi'), $content);
put(File::Spec->catfile($work, 'maj.json'), $J->encode({ from => '1.14', to => '1.15', file => File::Spec->catfile($work, 'agent.msi') }));
put(File::Spec->catfile($work, 'code.txt'), "0\n");
wrap('agent_version', sub { '1.15' });
main::cmd_result();
check('mise a jour reussie : dossier maj retire', -d $work ? 1 : 0, 0);
fresh();
mkdir $work;
put(File::Spec->catfile($work, 'agent.msi'), $content);
put(File::Spec->catfile($work, 'maj.json'), $J->encode({ from => '1.14', to => '1.15', file => File::Spec->catfile($work, 'agent.msi') }));
put(File::Spec->catfile($work, 'code.txt'), "1603\n");
wrap('agent_version', sub { '1.14' });
main::cmd_result();
check('mise a jour en echec : installeur garde, maj.json retire', [-f File::Spec->catfile($work, 'agent.msi') ? 1 : 0, -f File::Spec->catfile($work, 'maj.json') ? 1 : 0], [1, 0]);

# ── 7. Champ « catchup » de la verification de nuit ────────────────────────────
wrap('run_pass', $orig{run_pass});
wrap('agent_reachable', sub { undef });
wrap('flush_queue', sub { 1 });
wrap('note_state', sub { });
my $hello_of = sub {
    my ($when, $last_check) = @_;
    fresh();
    $main::NOW = $when;
    my $s = state_now();
    $s->{last_check} = $last_check;
    @API = ();
    main::run_pass($J->decode(slurp($cfg_f)), $K1, $s, 1, 1);
    my ($hello) = grep { $_->[0] eq 'hello' } @API;
    return [($hello->[1]{night} // 0) ? 1 : 0, exists $hello->[1]{catchup} ? $hello->[1]{catchup} : 'absent'];
};
my $at_0307 = Time::Local::timelocal(0, 7, 3, $today[3], $today[4], $today[5]);   # jour de changement d'heure compris
check('3 h du PC : nuit, catchup 0', $hello_of->($at_0307, $at_0307 - 3600), [1, 0]);
check('nuit manquee (derniere verification il y a 2 jours) : rattrapage, catchup 1', $hello_of->($at_0707, $at_0707 - 2 * 86400), [1, 1]);
check('journee ordinaire : ni nuit ni catchup', $hello_of->($at_0707, $at_0707 - 3600), [0, 'absent']);

# ── 8. Horloge du PC reculee pendant l'attente (synchronisation de l'heure) ────
wrap('run_pass', sub { push @TRACE, 'run_pass'; push @RUN_PASS, { key => $_[1] }; return 0; });
fresh();
my $turns = 0;
$SLEEP_HOOK = sub { $main::NOW -= 2 * 3600 if ++$turns == 2 };
main::cmd_run();
$slept = 0;
$slept += $_ for map { /^sleep (\d+)$/ ? $1 : () } @TRACE;
check('horloge reculee de 2 h pendant l\'attente : 10 min de sommeil au plus, puis le passage',
    [$slept <= 605 ? 1 : 0, scalar @RUN_PASS], [1, 1]);

# ── 9. File d'erreurs transmise : une ligne seulement pour des erreurs qui attendaient ─
my $queue_f = File::Spec->catfile($dir, 'erreurs.json');
wrap('api', sub { my ($action, $payload) = @_; return (200, { ok => 1, received => scalar @{$payload->{events} // []} }, 'OK'); });
my $flush_lines = sub {
    my ($first) = @_;
    fresh();
    put($queue_f, $J->encode({ events => [{ source => 'agent', code => 'injoignable', message => 'x', first => $first, last => $first, count => 1 }] }));
    $orig{flush_queue}->({}, $K1);
    return [scalar(grep { /transmise/ } split /\n/, slurp($log_f)), -e $queue_f ? 1 : 0];
};
check('erreur de ce passage-ci envoyee aussitot (agent arrete qui dure) : file videe, aucune ligne', $flush_lines->($^T + 5), [0, 0]);
check('erreurs qui attendaient d\'un passage precedent (GLPI de retour) : file videe, une ligne', $flush_lines->($^T - 1800), [1, 0]);

# ── 10. GLPI injoignable : pas de « reponse illisible », GLPI n'a rien repondu ───
wrap('request', sub { return (500, "500 Can't connect to glpi.example.test:443\n", "500 Can't connect to glpi.example.test:443", 0, 1) });
fresh();
my (undef, $nothing) = $orig{api}->('hello', {}, cfg => {}, key => $K1);
check('connexion impossible (reponse faite par LWP) : rien a lire, aucune ligne « illisible »',
    [defined $nothing ? 1 : 0, scalar(grep { /illisible/ } split /\n/, slurp($log_f))], [0, 0]);
wrap('request', sub { return (503, "<html>Maintenance</html>", '503 Service Unavailable', 0, 0) });
$orig{api}->('hello', {}, cfg => {}, key => $K1);
check('page renvoyee par le serveur (maintenance) : une ligne « illisible » avec son debut',
    scalar(grep { /illisible pour hello \(code 503\) : <html>Maintenance/ } split /\n/, slurp($log_f)), 1);

# ── 11. Pas d'attente juste apres la pose, ni pour une sonde jamais jointe ───────
wrap('run_pass', sub { push @TRACE, 'run_pass'; push @RUN_PASS, { key => $_[1] }; return 0; });
foreach my $case (['pose il y a 10 minutes', { last_hello => $at_0707 - 1800, enrolled_at => $at_0707 - 600 }], ['GLPI jamais joint', {}]) {
    fresh();
    put($st_f, $J->encode($case->[1]));
    main::cmd_run();
    check("$case->[0] : le passage part tout de suite", [scalar(grep { /^sleep / } @TRACE), scalar @RUN_PASS], [0, 1]);
}

# ── 12. Releve trop long : arrete assez tot pour finir avant le passage suivant ──
my ($late_key) = sort { main::spread_offset($b) <=> main::spread_offset($a) } map { $_ x 64 } 0 .. 9, 'a' .. 'f';
my ($last_read, $sent);
wrap('read_printer', sub { $last_read = $main::NOW; $main::NOW += 60; return { id => $_[0]{id}, ip => $_[0]{ip}, ok => JSON::PP::true }; });
wrap('api', sub { my ($action, $payload) = @_; $sent += @{$payload->{readings}}; return (200, { ok => 1, printers => scalar @{$payload->{readings}} }, 'OK'); });
wrap('run_pass', sub { my ($cfg, $key) = @_; main::send_status($cfg, $key, { printers => [map { { id => $_, ip => "192.0.2.$_" } } 1 .. 60] }); return 0; });
fresh();
put($key_f, "$late_key\n");
main::cmd_run();
check('releve de 60 imprimantes a 1 min chacune, apres la plus longue attente : plus aucune lecture apres 10:27, toutes rendues a GLPI',
    [main::spread_offset($late_key) > 400 ? 1 : 0, $last_read <= $at_0707 + 1200 ? 1 : 0, $sent], [1, 1, 60]);

# ── 13. Passage qui plante : bilan garde, fin de passage non notee, erreur rendue au lanceur ─
wrap('run_pass', sub { die "panne du passage\n" });
fresh();
my $ended = eval { main::cmd_run(); 1 };
my $crash = $@;
check('passage plante : l\'erreur remonte au lanceur, pas de fin de passage, le passage compte dans le bilan',
    [$ended ? 1 : 0, $crash, exists state_now()->{run_end} ? 1 : 0, state_now()->{bilan}{passages}], [0, "panne du passage\n", 0, 1]);

# ── 14. TAG de l'entite change dans GLPI : Linux et macOS ───────────────────────
# Configuration de l'agent, lue comme lui : agent.cfg, puis les .cfg du dossier inclus par ordre de nom ; la derniere
# definition l'emporte, une ligne commentee ne compte pas. Sous Windows : le double du registre (vue 64 bits).
our $CONF = File::Spec->catdir($dir, 'etc');
our (%REG, $REG_KO, $CONFIG_KO);
{
    package GLPI::Agent::Config;
    $INC{'GLPI/Agent/Config.pm'} = 1;
    sub new {
        die "configuration illisible\n" if $main::CONFIG_KO;
        my $self = bless { tag => undef }, shift;
        if (%main::REG) { $self->{tag} = $main::REG{64} } else { $self->load("$main::CONF/agent.cfg") }
        return $self;
    }
    sub load {
        my ($self, $file) = @_;
        foreach my $line (split /\n/, main::slurp($file)) {
            if ($line =~ /^\s*([\w-]+)\s*=\s*(.*)$/) {
                my ($k, $v) = ($1, $2);
                $v =~ s/\s+$//;
                if ($v =~ /^(['"])(.*?)\1/) { $v = $2 } else { $v =~ s/\s*#.+$// }
                $self->{$k} = $v;
            } elsif ($line =~ /^\s*include\s+"([^"]+)"/) {
                $self->load($_) foreach sort glob("$main::CONF/$1/*.cfg");
            }
        }
    }
    sub confdir { return $main::CONF }
}
my (@COMMANDS, $busy, $refuse);
wrap('agent_config', $orig{agent_config});
wrap('agent_idle', sub { return $busy ? (0, 'agent occupe (running task Inventory)') : (1, '') });
wrap('run_command', sub { push @COMMANDS, $_[0]{cmd}; return $refuse ? (0, '', 'relance refusee (code 1)') : (1, 'fait', '') });
wrap('write_json', $orig{write_json});
my $ORDER  = { value => 'CABINET-2', from => 'CABINET' };
my $main_f = "$CONF/agent.cfg";
my $inst_f = "$CONF/conf.d/00-install.cfg";
my $copy_f = File::Spec->catfile($dir, 'agent-avant-tag.cfg');
my $INSTALL = "server = https://glpi.example.test/\ntag = CABINET\npassword = secret\n";
# Une configuration neuve : agent.cfg d'origine et les fichiers donnes ; etat et journal vides.
sub conf {
    my (%files) = @_;
    fresh();
    main::test_windows(0);
    %REG = ();
    ($REG_KO, $CONFIG_KO, $busy, $refuse) = (0, 0, 0, 0);
    @COMMANDS = ();
    unlink $queue_f, $copy_f;
    File::Path::remove_tree($CONF);
    File::Path::make_path("$CONF/conf.d");
    put($main_f, "# server = x\n#tag = MODELE\ntag =\ninclude \"conf.d\"\n");
    put("$CONF/$_", $files{$_}) foreach keys %files;
    return {};
}
sub queued { my $q = slurp($queue_f); return $q eq '' ? [] : [map { "$_->{source}/$_->{code} x$_->{count} : $_->{details}" } @{$J->decode($q)->{events}}]; }
sub tag_lines { return scalar grep { /TAG/ } split /\n/, slurp($log_f) }
sub left { opendir my $d, "$CONF/conf.d"; my @f = sort grep { !/^\./ } readdir $d; return \@f; }

my $state = conf('conf.d/00-install.cfg' => $INSTALL, 'conf.d/90-printgestion.cfg' => "httpd-trust = 127.0.0.1\n");
chmod 0640, $inst_f;
my $mode = (stat $inst_f)[2];
main::follow_tag($ORDER);
check('conf.d : seule la ligne du TAG change, memes droits, rien d\'autre laisse dans le dossier',
    [slurp($inst_f), (stat $inst_f)[2], left()], ["server = https://glpi.example.test/\ntag = CABINET-2\npassword = secret\n", $mode, ['00-install.cfg', '90-printgestion.cfg']]);
check('copie de l\'ancien fichier gardee hors de conf.d', slurp($copy_f), $INSTALL);
check('agent relance puis contact demande, une fois', \@COMMANDS, ['agent_restart', 'agent_now']);
check('journal : le changement et la relance', [map { /\] (.*)/ ? $1 : () } split /\r?\n/, slurp($log_f)],
    ['TAG de GLPI Agent change comme dans GLPI : CABINET -> CABINET-2.', 'Nouveau TAG : GLPI Agent relance, il contacte GLPI.']);
main::follow_tag($ORDER) for 1 .. 5;
check('GLPI repete la consigne (contact rate) : ni ecriture ni nouvelle relance, contact redemande a trois passages au plus',
    [\@COMMANDS, tag_lines(), queued()], [['agent_restart', ('agent_now') x 4], 5, []]);

$state = conf('agent.cfg' => "server = https://glpi.example.test/\n#tag = AUTRE\n  tag='cabinet' # pose a la main\r\ninclude \"conf.d\"\n");
main::follow_tag($ORDER);
check('agent.cfg seul, guillemets, casse et commentaire : change, ligne commentee intacte', slurp($main_f), "server = https://glpi.example.test/\n#tag = AUTRE\n  tag=CABINET-2\r\ninclude \"conf.d\"\n");

$state = conf('conf.d/00-install.cfg' => $INSTALL, 'agent.cfg' => "include \"conf.d\"\ntag = CABINET\n");
main::follow_tag($ORDER);
check('TAG repris apres conf.d : le fichier essaye d\'abord est remis, le bon est change', [slurp($inst_f), slurp($main_f), scalar @COMMANDS], [$INSTALL, "include \"conf.d\"\ntag = CABINET-2\n", 2]);

$state = conf('conf.d/00-install.cfg' => "tag = MAIRIE\n");
main::follow_tag($ORDER) for 1 .. 3;
check('le PC porte un autre TAG que celui attendu : rien ne change, une ligne au journal, erreur comptee pour GLPI',
    [slurp($inst_f), \@COMMANDS, tag_lines(), queued(), -e $copy_f ? 1 : 0], ["tag = MAIRIE\n", [], 1, ['tag/ecriture x3 : CABINET -> CABINET-2'], 0]);
main::follow_tag(undef);
check('la consigne disparait : l\'ennui se referme au journal', [tag_lines(), exists state_now()->{tag_ko_depuis} ? 1 : 0], [2, 0]);

foreach my $bad (['espace', 'CABINET 2'], ['commande', 'X&calc'], ['ligne de plus', "X\nserver=x"], ['saut de ligne final', "X\n"], ['option', '-X'], ['101 caracteres', 'A' x 101], ['vide', ''], ['liste', ['X']]) {
    $state = conf('conf.d/00-install.cfg' => $INSTALL);
    main::follow_tag({ value => $bad->[1], from => 'CABINET' });
    check("TAG refuse sur le PC ($bad->[0]) : rien ne change", [slurp($inst_f), \@COMMANDS, scalar @{queued()}], [$INSTALL, [], 1]);
}
$state = conf('conf.d/00-install.cfg' => $INSTALL);
$CONFIG_KO = 1;
main::follow_tag($ORDER);
check('configuration de l\'agent illisible : rien ne change', [slurp($inst_f), \@COMMANDS, scalar @{queued()}], [$INSTALL, [], 1]);

$state = conf('conf.d/00-install.cfg' => $INSTALL);
mkdir "$inst_f.pgtmp";
main::follow_tag($ORDER);
check('fichier provisoire impossible : l\'ancien fichier n\'a pas bouge, erreur pour GLPI', [slurp($inst_f), \@COMMANDS, scalar @{queued()}], [$INSTALL, [], 1]);
$state = conf('conf.d/00-install.cfg' => $INSTALL);
wrap('write_file', sub { return $_[0] eq $copy_f ? 0 : $orig{write_file}->(@_) });
main::follow_tag($ORDER);
check('copie de l\'ancien fichier impossible (disque plein) : rien ne change', [slurp($inst_f), \@COMMANDS], [$INSTALL, []]);
wrap('write_file', $orig{write_file});

$state = conf('conf.d/00-install.cfg' => $INSTALL);
$busy = 1;
main::follow_tag($ORDER) for 1 .. 3;
check('agent occupe trois passages : TAG ecrit une fois, relance remise, deux lignes au journal', [slurp($inst_f) =~ /^tag = CABINET-2$/m ? 1 : 0, \@COMMANDS, tag_lines()], [1, [], 2]);
$busy = 0;
main::follow_tag($ORDER) for 1 .. 2;
check('passages suivants, agent au repos : une seule relance', \@COMMANDS, ['agent_restart', ('agent_now') x 2]);

# Plusieurs changements de suite, l'agent n'ayant pas encore pu prendre le premier : GLPI voit toujours le TAG d'avant.
my $THIRD = { value => 'CABINET-3', from => 'CABINET' };
$state = conf('conf.d/00-install.cfg' => $INSTALL);
$busy = 1;
main::follow_tag($ORDER);
main::follow_tag($THIRD);
$busy = 0;
main::follow_tag($THIRD) for 1 .. 2;
check('deux changements, agent occupe : le dernier TAG est pose, une relance, aucune erreur', [slurp($inst_f) =~ /^tag = (.*)$/m, \@COMMANDS, queued()], ['CABINET-3', ['agent_restart', ('agent_now') x 2], []]);
$state = conf('conf.d/00-install.cfg' => $INSTALL);
$busy = 1;
main::follow_tag($ORDER);
main::follow_tag(undef);
$busy = 0;
main::follow_tag($THIRD);
check('change, remis comme avant, change encore, agent occupe : pareil', [slurp($inst_f) =~ /^tag = (.*)$/m, \@COMMANDS, queued()], ['CABINET-3', ['agent_restart', 'agent_now'], []]);
$state = conf('conf.d/00-install.cfg' => $INSTALL);
$busy = 1;
main::follow_tag($ORDER);
put($inst_f, "tag = MAIRIE\n");
main::follow_tag($THIRD);
check('TAG change a la main entre les deux : il reste', [slurp($inst_f), \@COMMANDS, queued()], ["tag = MAIRIE\n", [], ['tag/ecriture x1 : CABINET -> CABINET-3']]);
# Deux agents sous le meme identifiant (PC clone, second agent lance a la main) : GLPI voit l'ancien TAG puis le nouveau,
# tour a tour.
$state = conf('conf.d/00-install.cfg' => $INSTALL);
foreach my $order ($ORDER, undef, $ORDER, undef, $ORDER) { main::follow_tag($order) }
check('la consigne va et vient, le TAG est en place : une seule relance', \@COMMANDS, ['agent_restart', ('agent_now') x 3]);
# Ancien fichier d'installation relance entre-temps : l'ancien TAG revient, l'agent repart avec lui.
$state = conf('conf.d/00-install.cfg' => $INSTALL);
main::follow_tag($ORDER);
put($inst_f, $INSTALL);
main::follow_tag($ORDER) for 1 .. 2;
check('ancien TAG revenu sur le PC : change de nouveau, l\'agent relance de nouveau, une fois', [slurp($inst_f) =~ /^tag = (.*)$/m, \@COMMANDS], ['CABINET-2', [('agent_restart', 'agent_now') x 2, 'agent_now']]);

$state = conf('conf.d/00-install.cfg' => $INSTALL);
$refuse = 1;
main::follow_tag($ORDER) for 1 .. 2;
check('relance refusee : dite a GLPI une fois, pas retentee a chaque passage', [\@COMMANDS, queued()], [['agent_restart'], ['tag/relance x1 : CABINET -> CABINET-2']]);
$state = conf('conf.d/00-install.cfg' => $INSTALL);
wrap('write_json', sub { return $_[0] eq $st_f ? 0 : $orig{write_json}->(@_) });
main::follow_tag($ORDER);
check('etat impossible a ecrire : pas de relance (elle se repeterait)', \@COMMANDS, []);
wrap('write_json', $orig{write_json});

# ── 15. La meme chose sous Windows, avec un double du registre ──────────────────
our @REG_CALLS;
check('cause donnee par reg.exe : les lettres accentuees restent', console_text("Erreur\xFF: Acc\x8As refus\x82."), 'Erreur : Acces refuse.');
wrap('reg_exe', sub {
    my ($args) = @_;
    push @REG_CALLS, $args;
    my ($verb, $view) = $args =~ m{^(query|add) "HKLM\\SOFTWARE\\GLPI-Agent" /v tag .*/reg:(64|32)$} or die "commande inattendue : $args\n";
    return (0, "ERREUR : cle introuvable\r\n") unless defined $REG{$view};
    return (1, "\r\nHKEY_LOCAL_MACHINE\\SOFTWARE\\GLPI-Agent\r\n    tag    REG_SZ    $REG{$view}\r\n\r\n") if $verb eq 'query';
    return (0, "ERREUR : acces refuse\r\n") if $REG_KO;
    $args =~ m{^add "HKLM\\SOFTWARE\\GLPI-Agent" /v tag /t REG_SZ /d ([A-Za-z0-9._-]+) /f /reg:} or die "commande inattendue : $args\n";
    $REG{$view} = $1;
    return (1, '');
});
sub windows { my $s = conf(); main::test_windows(1); %REG = @_; @REG_CALLS = (); return $s; }
$state = windows(64 => 'cabinet', 32 => undef);
main::follow_tag($ORDER);
check('registre 64 bits : TAG change, agent relance', [$REG{64}, $REG{32}, \@COMMANDS], ['CABINET-2', undef, ['agent_restart', 'agent_now']]);
check('registre : la vue sans TAG n\'est jamais ecrite', [grep { /^add/ } @REG_CALLS], ['add "HKLM\SOFTWARE\GLPI-Agent" /v tag /t REG_SZ /d CABINET-2 /f /reg:64']);
$state = windows(64 => 'CABINET', 32 => 'CABINET');
main::follow_tag($ORDER);
check('ancien TAG dans les deux vues : les deux changent', [@REG{64, 32}], ['CABINET-2', 'CABINET-2']);
$state = windows(64 => 'CABINET', 32 => 'CABINET');
$busy = 1;
main::follow_tag($ORDER);
$busy = 0;
main::follow_tag($THIRD);
check('registre, deux changements, agent occupe : le dernier TAG dans les deux vues, une relance', [@REG{64, 32}, \@COMMANDS, queued()], ['CABINET-3', 'CABINET-3', ['agent_restart', 'agent_now'], []]);
$state = windows(64 => 'CABINET', 32 => 'MAIRIE');
main::follow_tag($ORDER);
check('une vue porte un autre TAG : elle reste', [@REG{64, 32}], ['CABINET-2', 'MAIRIE']);
$state = windows(64 => 'MAIRIE', 32 => 'CABINET');
main::follow_tag($ORDER);
check('l\'agent porte un autre TAG : rien n\'est ecrit', [@REG{64, 32}, scalar(grep { /^add/ } @REG_CALLS), queued()], ['MAIRIE', 'CABINET', 0, ['tag/ecriture x1 : CABINET -> CABINET-2']]);
$state = windows(64 => 'CABINET', 32 => undef);
$REG_KO = 1;
main::follow_tag($ORDER);
check('ecriture refusee : ancien TAG en place, aucune relance, erreur pour GLPI', [$REG{64}, \@COMMANDS, queued()], ['CABINET', [], ['tag/ecriture x1 : CABINET -> CABINET-2']]);
$state = windows(64 => 'CABINET', 32 => 'CABINET');
my $real_tag = \&main::agent_tag;
my $reads = 0;
wrap('agent_tag', sub { return ++$reads > 1 ? 'CABINET' : $real_tag->() });
main::follow_tag($ORDER);
check('l\'agent ne relit pas la nouvelle valeur : les deux vues remises comme avant', [@REG{64, 32}, \@COMMANDS], ['CABINET', 'CABINET', []]);
wrap('agent_tag', $real_tag);
main::test_windows(0);
%REG = ();

# ── 16. Place du TAG dans le passage : apres tout le reste, jamais pendant une installation ─
my ($update_rc, @followed);
wrap('run_pass', $orig{run_pass});
wrap('prepare_update', sub { return $update_rc });
wrap('follow_tag', sub { push @followed, $_[0] });
wrap('api', sub { return (200, { ok => 1, tag => $ORDER, update => { version => '1.15' } }, 'OK') });
foreach my $case ([10, 0], [0, 1]) {
    $state = conf('conf.d/00-install.cfg' => $INSTALL);
    ($update_rc, @followed) = ($case->[0]);
    my $code = main::run_pass($J->decode(slurp($cfg_f)), $K1, $state, 1, 1);
    check("mise a jour de l'agent rendue avec le code $case->[0] : " . ($case->[1] ? 'le TAG suit' : 'le TAG attend le passage suivant'), [$code, scalar @followed], $case);
}
wrap('follow_tag', $orig{follow_tag});
# Fichier d'installation relance pendant le releve (jusqu'a 20 minutes) : ce qu'il a note dans l'etat doit rester, sinon
# le relancer une fois de plus serait refuse (cle deja utilisee).
my $pose = sub { my $s = state_now(); $s->{$_[0]} = $_[1]; put($st_f, $J->encode($s)) };
wrap('api', sub { return (200, { ok => 1, tag => $ORDER, status => { due => 1, printers => [] } }, 'OK') });
wrap('send_status', sub { $pose->(enroll_sha => 'pendant le releve'); return 1 });
$state = conf('conf.d/00-install.cfg' => $INSTALL);
wrap('run_command', sub { push @COMMANDS, $_[0]{cmd}; $pose->(enrolled_at => 1234) if $_[0]{cmd} eq 'agent_restart'; return (1, 'fait', '') });
main::run_pass($J->decode(slurp($cfg_f)), $K1, state_now(), 1, 1);
check('pose faite pendant le releve, puis pendant la relance de l\'agent : son etat reste, le TAG est change',
    [@{state_now()}{qw(enroll_sha enrolled_at)}, slurp($inst_f) =~ /^tag = (.*)$/m, \@COMMANDS], ['pendant le releve', 1234, 'CABINET-2', ['agent_restart', 'agent_now']]);

# ── 17. Premier passage d'une nouvelle version du script ────────────────────────
# Le script entier, dans son propre perl et un dossier jetable, sans reseau : son passage est remplace.
sub first_run {
    my ($pass, $state) = @_;
    my $script = File::Spec->catfile($dir, 'printgestion-sonde.pl');
    my $code = $whole;
    my $k = 0;
    $k += ($code =~ s/^my \$DIR\s*=.*$/my \$DIR = '$dir';/m);
    $k += ($code =~ s/^my \$LOG\s*=.*$/my \$LOG = '$log_f';/m);
    $k += ($code =~ s/^sub secure_dir \{/sub secure_dir { return 1 }\nsub real_secure_dir {/m);
    $k += ($code =~ s/^sub run_pass \{/sub run_pass { $pass }\nsub real_run_pass {/m);
    die "Script de sonde : lignes attendues introuvables pour le passage seul, $k sur 4\n" unless $k == 4;
    fresh();
    put($script, $code);
    my $sha = Digest::SHA::sha256_hex($code);
    put($st_f, $J->encode({ map { $_ => $state->{$_} eq 'moi' ? $sha : $state->{$_} } keys %$state }));
    my $rc = system { $^X } $^X, $script, 'run';
    my $after = state_now();
    unlink $script;
    return [$rc >> 8, ($after->{script_ok} // '') eq $sha ? 1 : 0];
}
{
    no warnings 'redefine';
    my $boum = 'die "panne\n"';
    check('nouvelle version, premier passage en erreur : code 252, version pas validee', first_run($boum, { sonde_new_sha => 'moi', script_ok => 'ancienne' }), [252, 0]);
    check('nouvelle version, premier passage normal : validee', first_run('return 0', { sonde_new_sha => 'moi' }), [0, 1]);
    check('version deja validee, erreur plus tard : code 250, elle reste', first_run($boum, { sonde_new_sha => 'moi', script_ok => 'moi' }), [250, 1]);
    check('version posee par le fichier d\'installation, erreur : code 250', first_run($boum, {}), [250, 0]);
}
# Releve interrompu par une erreur (rattrapee d'habitude) pendant ce premier passage : le passage echoue aussi.
wrap('api', sub { return (200, { ok => 1, status => { due => 1, printers => [] } }, 'OK') });
wrap('send_status', sub { die "module absent\n" });
foreach my $case (['premier passage d\'une nouvelle version', 1], ['version deja en place', 0]) {
    $state = conf('conf.d/00-install.cfg' => $INSTALL);
    wrap('first_pass', sub { return $case->[1] });
    my $done = eval { main::run_pass($J->decode(slurp($cfg_f)), $K1, $state, 1, 1); 1 } ? 1 : 0;
    check("releve en erreur, $case->[0] : " . ($case->[1] ? 'le passage echoue' : 'le passage continue, erreur pour GLPI'), [$done, scalar @{queued()}], $case->[1] ? [0, 0] : [1, 1]);
}

# ── 18. Le lanceur Linux et macOS remet l'ancien script ─────────────────────────
(my $launcher_path = $script_path) =~ s/\.pl$/.sh/;
if ($^O ne 'MSWin32') {
    my $pg = File::Spec->catdir($dir, 'pg');
    my $launch = sub {
        my ($code, $installer) = @_;
        File::Path::remove_tree($pg);
        File::Path::make_path("$pg/maj");
        my $text = slurp($launcher_path);
        my $k = 0;
        $k += ($text =~ s{^PG=.*$}{PG='$pg'}m);
        $k += ($text =~ s{^PG_LOG=.*$}{PG_LOG='$pg/sonde.log'}m);
        $k += ($text =~ s{/usr/share/glpi-agent/lib}{$pg}g);
        die "Lanceur : lignes attendues introuvables, $k sur 3\n" unless $k == 3;
        put("$pg/lanceur.sh", $text);
        # Sans sonde.key, le lanceur ne signale rien : aucun appel reseau.
        put("$pg/printgestion-sonde.pl", "open my \$f, '>>', '$pg/passages'; print \$f 'ancien '; exit 0;\n");
        put("$pg/printgestion-sonde.pl.new", "open my \$f, '>>', '$pg/passages'; print \$f \"nouveau-\$ARGV[0] \"; exit(\$ARGV[0] eq 'run' ? $code : 0);\n");
        put("$pg/maj/commande.sh", "exit 0\n") if $installer;
        system('sh', "$pg/lanceur.sh");
        return [slurp("$pg/passages"), slurp("$pg/printgestion-sonde.pl") =~ /ancien/ ? 'ancien' : 'nouveau', -e "$pg/sonde.retour" ? 1 : 0];
    };
    check('lanceur : premier passage en erreur (252) : l\'ancien revient et passe tout de suite', $launch->(252), ['nouveau-run ancien ', 'ancien', 1]);
    check('lanceur : arret net (255) : pareil', $launch->(255), ['nouveau-run ancien ', 'ancien', 1]);
    check('lanceur : 10 sans commande d\'installation, donc un arret net : pareil', $launch->(10), ['nouveau-run ancien ', 'ancien', 1]);
    check('lanceur : 10 avec sa commande : installation, compte rendu, le nouveau reste', $launch->(10, 1), ['nouveau-run nouveau-result ', 'nouveau', 0]);
    check('lanceur : passage normal, erreur deja en file, GLPI injoignable : le nouveau reste', [map { $launch->($_)->[1] } 0, 250, 251], [('nouveau') x 3]);
}

# ---------------------------------------------------------------- journal rapatrie, « Inventaire immediat »
{
    # Le vrai sous-programme : les essais precedents l'ont remplace par un double.
    my $run = $orig{run_command} // \&run_command;
    my $agent_log = File::Spec->catfile($TEST_DIR, 'glpi-agent.log');
    put($agent_log, join('', map { "[debug] ligne $_\n" } 1 .. 200)
        . "[info] server https://atelier:MotSecret1\@glpi.exemple.fr/ password=MotSecret2 snmp community: MotSecret3 token => 'MotSecret4'\n[info] tache NetInventory\n");
    wrap('agent_config', sub { return { logfile => $agent_log } });
    my $state = [0, 'agent occupe (status: running task NetInventory)'];
    wrap('agent_idle', sub { return @$state });
    my ($ok, $text) = $run->({ cmd => 'journal' });
    my @parts = split /^== /m, $text;
    my ($head, @lines) = split /\n/, $parts[-1];
    check('journal rapatrie : etat de GLPI Agent et fin de son journal, en dernier', [$ok, $head =~ /^GLPI Agent : agent occupe \(status: running task NetInventory\) ; journal .*glpi-agent\.log \(150 dernieres lignes\)$/ ? 1 : 0, scalar @lines, $lines[0], $lines[-1]],
        [1, 1, 150, '[debug] ligne 53', '[info] tache NetInventory']);
    check('journal rapatrie : aucun mot de passe, le reste de la ligne lisible', [$text =~ /MotSecret/ ? 1 : 0, $text =~ m{https://\*\*\*\@glpi\.exemple\.fr/ password=\*\*\*} ? 1 : 0], [0, 1]);
    $state = [1, ''];
    unlink $agent_log;
    (undef, $text) = $run->({ cmd => 'journal' });
    check('agent sans journal : dit, le journal de la sonde arrive quand meme', $text =~ /^== GLPI Agent : au repos ; journal introuvable ou vide \(.*glpi-agent\.log\)$/m ? 1 : 0, 1);

    package Reponse { sub new { bless {}, shift } sub is_success { 1 } sub decoded_content { '<html><head><title>GLPI-Agent</title></head><body>OK <a href="/">Back</a></body></html>' } }
    package AgentWeb { sub new { bless {}, shift } sub no_proxy { } sub get { Reponse->new } }
    local $INC{'LWP/UserAgent.pm'} = 'double';
    no warnings 'redefine', 'once';
    local *LWP::UserAgent::new = sub { AgentWeb->new };
    my ($now_ok, $answer) = $run->({ cmd => 'agent_now' });
    check('inventaire immediat, agent au repos : il contacte GLPI maintenant', [$now_ok, $answer], [1, 'GLPI Agent a accepte la demande : il contacte GLPI maintenant (inventaire, taches de decouverte et de releve).']);
    $state = [0, 'agent occupe (status: running task NetInventory)'];
    (undef, $answer) = $run->({ cmd => 'agent_now' });
    check('inventaire immediat, agent occupe : acceptee, mais pas avant la fin de sa tache', $answer =~ /agent occupe .*une fois sa tache finie.*Relancer GLPI Agent/ ? 1 : 0, 1);
}

print $failures == 0 ? "\nTout est bon.\n" : "\n$failures echec(s).\n";
exit($failures == 0 ? 0 : 1);
