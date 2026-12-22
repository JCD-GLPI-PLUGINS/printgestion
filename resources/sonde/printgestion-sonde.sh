#!/bin/sh
# Print Gestion - lanceur du script de sonde (cron.d sous Linux, launchd sous macOS, compte root).
# Toutes les 30 minutes et au demarrage : mise a jour de GLPI Agent la nuit, releve d etat des imprimantes, commandes
# demandees depuis GLPI.
# Ce qui empeche le script de tourner (GLPI Agent ou script introuvable, script arrete net, GLPI injoignable depuis
# perl) est signale a GLPI par curl, avec les premieres lignes d erreur : la sonde ne se tait jamais sans dire
# pourquoi. Une nouvelle version du script qui rate son premier passage (arret net, erreur) est remplacee par l ancienne.
# Pose dans le dossier de la sonde, lisible et modifiable par root seul.
# Aucun secret ici. Journal : /var/log/printgestion-sonde.log
PG=/var/lib/printgestion
PG_LOG=/var/log/printgestion-sonde.log
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
export PATH
umask 077

pg_ligne() { printf '[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$1" >> "$PG_LOG" 2>/dev/null; }

# Un seul lanceur a la fois (Linux, cron) : un passage long ne se double pas, meme pendant l installation de l agent.
# launchd (macOS) ne lance jamais deux fois le meme service.
if command -v flock >/dev/null 2>&1 && [ -d "$PG" ]; then
  exec 9>"$PG/lanceur.lock"
  if ! flock -n 9; then exit 0; fi
fi

# Le perl de l agent sous macOS ; celui du systeme sous Linux (le paquet de l agent s en sert aussi).
if [ -x /Applications/GLPI-Agent/bin/perl ]; then PG_PERL=/Applications/GLPI-Agent/bin/perl; else PG_PERL=perl; fi

# Signalement de secours a GLPI (a=report), avec la cle de la sonde passee a curl par un fichier de reglages du dossier
# de la sonde (root seul), jamais sur la ligne de commande (visible de tous dans la liste des processus). Corps fait
# par perl s il repond, sinon en ASCII. Rien ne peut echouer ici : un signalement impossible laisse une ligne dans le
# journal. Transmis = GLPI l a enregistre.
pg_signal() {
  if [ ! -f "$PG/sonde.key" ] || [ ! -f "$PG/sonde.cfg" ]; then return 0; fi
  pg_url=$(sed -n 's/.*"endpoint"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$PG/sonde.cfg" | head -n 1)
  if [ -z "$pg_url" ]; then return 0; fi
  if [ -s "$PG/sonde.err" ]; then pg_det=$(head -n 6 "$PG/sonde.err"); else pg_det=$(tail -n 5 "$PG_LOG" 2>/dev/null); fi
  pg_det=$(printf '%s' "$pg_det" | tr '\n\r\t' '|  ' | LC_ALL=C tr -cd '\040-\176' | cut -c1-900)
  pg_corps=$("$PG_PERL" -MJSON::PP -e 'print JSON::PP->new->ascii->encode({events => [{source => "lanceur", code => $ARGV[0], message => $ARGV[1], details => $ARGV[2], count => 1}]})' "$1" "$2" "$pg_det" 2>/dev/null)
  if [ -z "$pg_corps" ]; then
    pg_det=$(printf '%s' "$pg_det" | tr '"\\' '  ')
    pg_corps=$(printf '{"events":[{"source":"lanceur","code":"%s","message":"%s","details":"%s","count":1}]}' "$1" "$2" "$pg_det")
  fi
  pg_ok=non
  if command -v curl >/dev/null 2>&1; then
    { printf 'header = "X-PrintGestion-Key: '; tr -cd '0-9a-f' < "$PG/sonde.key"; printf '"\n'; } > "$PG/signal.curl"
    if curl -s -m 60 -K "$PG/signal.curl" -H 'Content-Type: application/json' --data-binary "$pg_corps" "$pg_url?a=report" 2>/dev/null \
      | grep -q '"received":[1-9]'; then
      pg_ok=oui
    fi
    rm -f "$PG/signal.curl"
  fi
  if [ "$pg_ok" = oui ]; then
    pg_ligne "Signale a GLPI par le lanceur : $1 ($2)"
  else
    pg_ligne "Signalement a GLPI impossible depuis le lanceur : $1 ($2)"
  fi
  return 0
}

if [ ! -d /usr/share/glpi-agent/lib ] && [ ! -x /Applications/GLPI-Agent/bin/perl ]; then
  pg_ligne "GLPI Agent introuvable : rien a faire"
  pg_signal perl_absent "GLPI Agent introuvable sur ce PC"
  exit 0
fi
if ! command -v "$PG_PERL" >/dev/null 2>&1; then
  pg_ligne "perl introuvable : rien a faire"
  pg_signal perl_absent "perl introuvable sur ce PC"
  exit 0
fi
# Nouvelle version du script recue et verifiee au passage precedent : mise en place, l ancienne gardee a cote.
pg_nouveau=non
if [ -f "$PG/printgestion-sonde.pl.new" ]; then
  if [ -f "$PG/printgestion-sonde.pl" ]; then cp -f "$PG/printgestion-sonde.pl" "$PG/printgestion-sonde.pl.old"; fi
  mv -f "$PG/printgestion-sonde.pl.new" "$PG/printgestion-sonde.pl"
  pg_nouveau=oui
fi
if [ ! -f "$PG/printgestion-sonde.pl" ]; then
  pg_ligne "Script de sonde absent : rien a faire"
  pg_signal script_absent "Script de sonde absent du PC"
  exit 0
fi
cd "$PG" || exit 0
while :; do
  "$PG_PERL" "$PG/printgestion-sonde.pl" run 2>"$PG/sonde.err"
  pg_rc=$?
  # Arret net, ou erreur dite par le script (252), juste apres la mise en place d une nouvelle version : l ancienne
  # revient et repasse tout de suite ; le script ne redemande plus cette version tant que celle du serveur ne change
  # pas (marque sonde.retour). 10 sans commande d installation est un arret net.
  case "$pg_rc" in
    0|250|251) break ;;
    10) if [ -f "$PG/maj/commande.sh" ]; then break; fi ;;
  esac
  if [ "$pg_nouveau" = oui ] && [ -f "$PG/printgestion-sonde.pl.old" ]; then
    pg_signal retour_arriere "code $pg_rc"
    mv -f "$PG/printgestion-sonde.pl.old" "$PG/printgestion-sonde.pl"
    : > "$PG/sonde.retour"
    pg_nouveau=non
    continue
  fi
  break
done
# 0 : passage normal ; 250 : erreur deja confiee a la file du script ; 251 : GLPI injoignable depuis le script
# plusieurs passages de suite ; 252 : premier passage d une nouvelle version en erreur, l ancienne est revenue ;
# 10 : l installeur officiel est verifie et pret (sa commande est la). Tout autre code : perl s est arrete net (il sort
# alors avec le dernier code d erreur du systeme, 10 compris : d ou la commande verifiee).
case "$pg_rc" in
  0|250) ;;
  251) pg_signal connexion_perl "GLPI injoignable depuis le script de sonde" ;;
  10)
    if [ -f "$PG/maj/commande.sh" ]; then
      # Il s installe maintenant, puis le script rend compte a GLPI.
      sh "$PG/maj/commande.sh"
      if [ -x /Applications/GLPI-Agent/bin/perl ]; then PG_PERL=/Applications/GLPI-Agent/bin/perl; fi
      "$PG_PERL" "$PG/printgestion-sonde.pl" result 2>"$PG/sonde.err"
      pg_rc=$?
      case "$pg_rc" in 0|250) ;; *) pg_signal result_crash "code $pg_rc" ;; esac
    else
      pg_signal script_crash "code $pg_rc"
    fi
    ;;
  *) pg_signal script_crash "code $pg_rc" ;;
esac
exit 0
