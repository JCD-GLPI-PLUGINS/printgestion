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
#  - GLPI injoignable (reponse faite par LWP) : aucune ligne « reponse illisible ».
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
my $n = 0;
$n += ($source =~ s/^my \$DIR\s*=.*$/my \$DIR = \$main::TEST_DIR;/m);
$n += ($source =~ s/^my \$LOG\s*=.*$/my \$LOG = File::Spec->catfile(\$DIR, 'sonde.log');/m);
# Deux acces pour l'essai, dans la portee du script : fin du releve du passage, remise a zero du bilan du passage.
$n += ($source =~ s/^mkdir \$DIR unless -d \$DIR;.*\z/sub test_deadline { return \$status_deadline }\nsub test_reset { %TALLY = (); \$status_deadline = 0; return }\n/ms);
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

print $failures == 0 ? "\nTout est bon.\n" : "\n$failures echec(s).\n";
exit($failures == 0 ? 0 : 1);
