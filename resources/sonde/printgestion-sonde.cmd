@echo off
rem Print Gestion - lanceur du script de sonde (tache planifiee "Print Gestion - sonde", compte SYSTEM).
rem Toutes les 30 minutes et au demarrage : mise a jour de GLPI Agent la nuit, releve d etat des imprimantes,
rem commandes demandees depuis GLPI.
rem Ce qui empeche le script de tourner (GLPI Agent ou script introuvable, script arrete net, GLPI injoignable depuis
rem perl) est signale a GLPI par PowerShell, avec les premieres lignes d erreur : la sonde ne se tait jamais sans dire
rem pourquoi. Une nouvelle version du script qui rate son premier passage (arret net, erreur) est remplacee par l ancienne.
rem Aucun secret ici. Journal : %ProgramData%\PrintGestion\sonde.log
setlocal
set "PG=%ProgramData%\PrintGestion"
rem Droits du dossier reposes a chaque passage : systeme et administrateurs en ecriture, utilisateurs en lecture.
rem ProgramData laisserait tout utilisateur y deposer un fichier que ce lanceur lancerait avec les droits du systeme.
rem Seulement avec les droits du systeme ou d un administrateur eleve : un autre compte se fermerait la porte.
whoami /user /groups 2>nul | findstr /c:"S-1-5-18" /c:"S-1-16-12288" /c:"S-1-16-16384" >nul 2>&1
if errorlevel 1 goto droits_ok
icacls "%PG%" /setowner *S-1-5-32-544 /C /Q >nul 2>&1
icacls "%PG%" /inheritance:r /grant:r *S-1-5-18:(OI)(CI)F *S-1-5-32-544:(OI)(CI)F *S-1-5-32-545:(OI)(CI)RX /C /Q >nul 2>&1
:droits_ok
set "AGDIR="
for /f "tokens=2,*" %%a in ('reg query "HKLM\SOFTWARE\GLPI-Agent\Installer" /v InstallDir 2^>nul ^| findstr /i "InstallDir"') do set "AGDIR=%%b"
if not defined AGDIR set "AGDIR=%ProgramFiles%\GLPI-Agent\"
if not "%AGDIR:~-1%"=="\" set "AGDIR=%AGDIR%\"
set "PGPERL=%AGDIR%perl\bin\glpi-agent.exe"
if exist "%PGPERL%" goto agent_ok
>>"%PG%\sonde.log" echo [%DATE% %TIME%] GLPI Agent introuvable : rien a faire
call :signal perl_absent "GLPI Agent introuvable sur ce PC"
goto fin
:agent_ok
rem Nouvelle version du script recue et verifiee au passage precedent : mise en place, l ancienne gardee a cote.
set "PGNEW="
if not exist "%PG%\printgestion-sonde.pl.new" goto script_check
if exist "%PG%\printgestion-sonde.pl" copy /Y "%PG%\printgestion-sonde.pl" "%PG%\printgestion-sonde.pl.old" >nul
move /Y "%PG%\printgestion-sonde.pl.new" "%PG%\printgestion-sonde.pl" >nul
set "PGNEW=1"
:script_check
if exist "%PG%\printgestion-sonde.pl" goto script_ok
>>"%PG%\sonde.log" echo [%DATE% %TIME%] Script de sonde absent : rien a faire
call :signal script_absent "Script de sonde absent du PC"
goto fin
:script_ok
set "PATH=%AGDIR%perl\bin;%PATH%"
rem Depuis le dossier de l agent : c est la que sa configuration retrouve son dossier etc.
cd /d "%AGDIR%"
:run
"%PGPERL%" "%PG%\printgestion-sonde.pl" run 2>"%PG%\sonde.err"
set "PGRC=%ERRORLEVEL%"
rem 0 : passage normal ; 250 : erreur deja confiee a la file du script ; 251 : GLPI injoignable depuis le script
rem plusieurs passages de suite ; 252 : premier passage d une nouvelle version en erreur, l ancienne revient ;
rem 10 : l installeur officiel est verifie et pret (sa commande est la). Tout autre code : perl s est arrete net (il
rem sort alors avec le dernier code d erreur du systeme, 10 compris : d ou la commande verifiee).
if "%PGRC%"=="0" goto fin
if "%PGRC%"=="250" goto fin
if "%PGRC%"=="251" goto unreachable
if "%PGRC%"=="10" if exist "%PG%\maj\commande.cmd" goto installer
rem Arret net ou erreur juste apres la mise en place d une nouvelle version : l ancienne revient et repasse tout de suite ;
rem le script ne redemande plus cette version tant que celle du serveur ne change pas (marque sonde.retour).
if not defined PGNEW goto crash
if not exist "%PG%\printgestion-sonde.pl.old" goto crash
call :signal retour_arriere "code %PGRC%"
move /Y "%PG%\printgestion-sonde.pl.old" "%PG%\printgestion-sonde.pl" >nul
type nul >"%PG%\sonde.retour"
set "PGNEW="
goto run
:crash
call :signal script_crash "code %PGRC%"
goto fin
:unreachable
call :signal connexion_perl "GLPI injoignable depuis le script de sonde"
goto fin
:installer
rem Il s installe maintenant, quand plus rien n utilise les fichiers de l agent (ni ce dossier), puis le script
rem rend compte a GLPI.
cd /d "%PG%"
call "%PG%\maj\commande.cmd"
cd /d "%AGDIR%"
"%PGPERL%" "%PG%\printgestion-sonde.pl" result 2>"%PG%\sonde.err"
set "PGRC=%ERRORLEVEL%"
if "%PGRC%"=="0" goto fin
if "%PGRC%"=="250" goto fin
call :signal result_crash "code %PGRC%"
:fin
exit /b 0

rem Signalement de secours a GLPI (a=report), avec la cle de la sonde lue dans son fichier : jamais sur la ligne de
rem commande. Les premieres lignes d erreur de perl (sonde.err), sinon la fin du journal, partent en detail, en ASCII.
rem Seulement des cmdlets : ca passe aussi en mode de langage restreint. Rien ne peut echouer ici : un signalement
rem impossible laisse une ligne dans le journal, et le lanceur se termine. Transmis = GLPI l a enregistre.
:signal
set "PGCODE=%~1"
set "PGMSG=%~2"
powershell.exe -NoProfile -NonInteractive -Command "try { $d = Join-Path $env:ProgramData 'PrintGestion'; $k = (Get-Content -LiteralPath (Join-Path $d 'sonde.key') -Raw).Trim(); $c = Get-Content -LiteralPath (Join-Path $d 'sonde.cfg') -Raw | ConvertFrom-Json; $t = ''; $e = Join-Path $d 'sonde.err'; $l = Join-Path $d 'sonde.log'; if ((Test-Path -LiteralPath $e) -and ((Get-Item -LiteralPath $e).Length -gt 0)) { $t = (Get-Content -LiteralPath $e -TotalCount 6) -join ' | ' } elseif (Test-Path -LiteralPath $l) { $t = (Get-Content -LiteralPath $l -Tail 5) -join ' | ' }; $t = $t -replace '[^\x20-\x7E]', ' '; if ($t.Length -gt 900) { $t = $t.Substring(0, 900) }; $b = ConvertTo-Json -Compress -Depth 4 @{ events = @(@{ source = 'lanceur'; code = $env:PGCODE; message = $env:PGMSG; details = $t; count = 1 }) }; try { [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor 3072 } catch { }; $r = Invoke-WebRequest -UseBasicParsing -Uri ($c.endpoint + '?a=report') -Method Post -Headers @{ 'X-PrintGestion-Key' = $k } -ContentType 'application/json; charset=utf-8' -Body $b -TimeoutSec 60; $j = ConvertFrom-Json $r.Content; if ($j.ok -and $j.received -ge 1) { exit 0 } else { exit 1 } } catch { exit 1 }" >nul 2>&1
if errorlevel 1 goto signal_ko
>>"%PG%\sonde.log" echo [%DATE% %TIME%] Signale a GLPI par le lanceur : %PGCODE% (%PGMSG%)
exit /b 0
:signal_ko
>>"%PG%\sonde.log" echo [%DATE% %TIME%] Signalement a GLPI impossible depuis le lanceur : %PGCODE% (%PGMSG%)
exit /b 0
