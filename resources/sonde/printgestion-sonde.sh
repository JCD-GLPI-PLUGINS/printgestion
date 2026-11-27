#!/bin/sh
# Print Gestion - lanceur du script de sonde (cron.d sous Linux, launchd sous macOS, compte root).
# Toutes les 30 minutes et au demarrage : mise a jour de GLPI Agent la nuit, releve d etat des imprimantes.
# Ce qui empeche le script de tourner (GLPI Agent ou script introuvable, script arrete net) est signale a GLPI par
# curl, avec les premieres lignes d erreur : la sonde ne se tait jamais sans dire pourquoi.
# Aucun secret ici. Journal : /var/log/printgestion-sonde.log
PG=/var/lib/printgestion
PG_LOG=/var/log/printgestion-sonde.log
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
export PATH

pg_ligne() { printf '[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$1" >> "$PG_LOG" 2>/dev/null; }

# Signalement de secours a GLPI (a=report), avec la cle de la sonde lue dans son fichier et passee a curl par son
# entree, jamais sur la ligne de commande (visible de tous dans la liste des processus). Rien ne peut echouer ici :
# un signalement impossible laisse une ligne dans le journal.
pg_signal() {
  if [ ! -f "$PG/sonde.key" ] || [ ! -f "$PG/sonde.cfg" ]; then return 0; fi
  pg_url=$(sed -n 's/.*"endpoint"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$PG/sonde.cfg" | head -n 1)
  if [ -z "$pg_url" ]; then return 0; fi
  if [ -s "$PG/sonde.err" ]; then pg_det=$(head -n 6 "$PG/sonde.err"); else pg_det=$(tail -n 5 "$PG_LOG" 2>/dev/null); fi
  pg_det=$(printf '%s' "$pg_det" | tr '\n\r\t"\\' '|    ' | cut -c1-900)
  pg_corps=$(printf '{"events":[{"source":"lanceur","code":"%s","message":"%s","details":"%s","count":1}]}' "$1" "$2" "$pg_det")
  if command -v curl >/dev/null 2>&1 \
    && { printf 'X-PrintGestion-Key: '; tr -d ' \r\n' < "$PG/sonde.key"; printf '\n'; } \
      | curl -s -m 60 -H @- -H 'Content-Type: application/json' --data-binary "$pg_corps" "$pg_url?a=report" 2>/dev/null \
      | grep -q '"ok":true'; then
    pg_ligne "Signale a GLPI par le lanceur : $1 ($2)"
  else
    pg_ligne "Signalement a GLPI impossible depuis le lanceur : $1 ($2)"
  fi
  return 0
}

# Le perl de l agent sous macOS ; celui du systeme sous Linux (le paquet de l agent s en sert aussi).
if [ -x /Applications/GLPI-Agent/bin/perl ]; then PG_PERL=/Applications/GLPI-Agent/bin/perl; else PG_PERL=perl; fi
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
# Nouvelle version du script recue au passage precedent : mise en place avant de le lancer.
if [ -f "$PG/printgestion-sonde.pl.new" ]; then mv -f "$PG/printgestion-sonde.pl.new" "$PG/printgestion-sonde.pl"; fi
if [ ! -f "$PG/printgestion-sonde.pl" ]; then
  pg_ligne "Script de sonde absent : rien a faire"
  pg_signal script_absent "Script de sonde absent du PC"
  exit 0
fi
cd "$PG" || exit 0
"$PG_PERL" "$PG/printgestion-sonde.pl" run 2>"$PG/sonde.err"
pg_rc=$?
# 0 : passage normal ; 250 : erreur deja confiee a la file du script ; 10 : l installeur officiel est verifie et pret
# (sa commande est la). Tout autre code : perl s est arrete net (il sort alors avec le dernier code d erreur du
# systeme, 10 compris : d ou la commande verifiee).
case "$pg_rc" in
  0|250) ;;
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
