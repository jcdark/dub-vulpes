@echo off
rem ============================================================
rem  Supervisor do queue worker do fishDub
rem  Mantem o `php artisan queue:work` sempre no ar: se ele sair
rem  (sinal de queue:restart, crash, fim de processo), reinicia.
rem  Rode numa janela dedicada (duplo clique) ou em background.
rem  Sem isto, a fila acumula jobs e as conversoes ficam presas
rem  na tela de progresso (o worker precisa estar vivo).
rem ============================================================
cd /d "%~dp0.."
title fishDub queue worker
:loop
php artisan queue:work --tries=3 --timeout=1800
echo.
echo [queue-supervisor] queue:work saiu (code %errorlevel%) - reiniciando em 2s...
timeout /t 2 /nobreak >nul
goto loop
