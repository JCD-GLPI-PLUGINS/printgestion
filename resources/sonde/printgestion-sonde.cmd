@echo off
rem Print Gestion - lanceur du script de sonde (tache planifiee "Print Gestion - sonde", compte SYSTEM).
rem Toutes les 30 minutes et au demarrage : mise a jour de GLPI Agent la nuit, releve d etat des imprimantes.
rem Ce qui empeche le script de tourner (GLPI Agent ou script introuvable, script arrete net) est signale a GLPI
rem par PowerShell, avec les premieres lignes d erreur : la sonde ne se tait jamais sans dire pourquoi.
rem Aucun secret ici. Journal : %ProgramData%\PrintGestion\sonde.log
setlocal
set "PG=%ProgramData%\PrintGestion"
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
rem Nouvelle version du script recue au passage precedent : mise en place avant de le lancer.
if exist "%PG%\printgestion-sonde.pl.new" move /Y "%PG%\printgestion-sonde.pl.new" "%PG%\printgestion-sonde.pl" >nul
if exist "%PG%\printgestion-sonde.pl" goto script_ok
>>"%PG%\sonde.log" echo [%DATE% %TIME%] Script de sonde absent : rien a faire
call :signal script_absent "Script de sonde absent du PC"
goto fin
:script_ok
set "PATH=%AGDIR%perl\bin;%PATH%"
rem Depuis le dossier de l agent : c est la que sa configuration retrouve son dossier etc.
cd /d "%AGDIR%"
"%PGPERL%" "%PG%\printgestion-sonde.pl" run 2>"%PG%\sonde.err"
set "PGRC=%ERRORLEVEL%"
rem 0 : passage normal ; 250 : erreur deja confiee a la file du script ; 10 : l installeur officiel est verifie et
rem pret (sa commande est la). Tout autre code : perl s est arrete net (il sort alors avec le dernier code d erreur
rem du systeme, 10 compris : d ou la commande verifiee).
if "%PGRC%"=="0" goto fin
if "%PGRC%"=="250" goto fin
if "%PGRC%"=="10" if exist "%PG%\maj\commande.cmd" goto installer
call :signal script_crash "code %PGRC%"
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
rem commande. Les premieres lignes d erreur de perl (sonde.err), sinon la fin du journal, partent en detail. Rien ne
rem peut echouer ici : un signalement impossible laisse une ligne dans le journal, et le lanceur se termine.
:signal
set "PGCODE=%~1"
set "PGMSG=%~2"
powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "try { $d = Join-Path $env:ProgramData 'PrintGestion'; $k = ([IO.File]::ReadAllText((Join-Path $d 'sonde.key'))).Trim(); $c = [IO.File]::ReadAllText((Join-Path $d 'sonde.cfg')) | ConvertFrom-Json; $t = ''; $e = Join-Path $d 'sonde.err'; $l = Join-Path $d 'sonde.log'; if ((Test-Path -LiteralPath $e) -and ((Get-Item -LiteralPath $e).Length -gt 0)) { $t = (Get-Content -LiteralPath $e -TotalCount 6) -join ' | ' } elseif (Test-Path -LiteralPath $l) { $t = (Get-Content -LiteralPath $l -Tail 5) -join ' | ' }; if ($t.Length -gt 900) { $t = $t.Substring(0, 900) }; $b = ConvertTo-Json -Compress -Depth 4 @{ events = @(@{ source = 'lanceur'; code = $env:PGCODE; message = $env:PGMSG; details = $t; count = 1 }) }; [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor 3072; $r = Invoke-WebRequest -UseBasicParsing -Uri ($c.endpoint + '?a=report') -Method Post -Headers @{ 'X-PrintGestion-Key' = $k } -ContentType 'application/json; charset=utf-8' -Body ([Text.Encoding]::UTF8.GetBytes($b)) -TimeoutSec 60; if ((ConvertFrom-Json $r.Content).ok) { exit 0 } else { exit 1 } } catch { exit 1 }" >nul 2>&1
if errorlevel 1 goto signal_ko
>>"%PG%\sonde.log" echo [%DATE% %TIME%] Signale a GLPI par le lanceur : %PGCODE% (%PGMSG%)
exit /b 0
:signal_ko
>>"%PG%\sonde.log" echo [%DATE% %TIME%] Signalement a GLPI impossible depuis le lanceur : %PGCODE% (%PGMSG%)
exit /b 0
