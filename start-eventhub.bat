@echo off
setlocal EnableExtensions DisableDelayedExpansion
set "repo=https://github.com/andrewananasik/product_test.git"
set "sshRepo=git@github.com:andrewananasik/product_test.git"
set "checkout=%USERPROFILE%\EventHub-Setup"

powershell.exe -NoProfile -Command "if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { exit 1 }"
if errorlevel 1 (
    echo Right-click this file and select Run as administrator.
    goto failed
)
where git.exe >nul 2>&1
if errorlevel 1 (
    where winget.exe >nul 2>&1
    if errorlevel 1 (
        echo Install Microsoft's App Installer to enable winget, then run this file again.
        goto failed
    )
    winget.exe install --exact --id Git.Git --source winget --accept-source-agreements
    if errorlevel 1 goto failed
    set "PATH=%ProgramFiles%\Git\cmd;%LOCALAPPDATA%\Programs\Git\cmd;%PATH%"
)
set "url=%repo%"
if exist "%USERPROFILE%\.ssh\eventhub_deploy" (
    set "url=%sshRepo%"
    set "GIT_SSH_COMMAND=ssh -i ~/.ssh/eventhub_deploy -o IdentitiesOnly=yes"
)
if not exist "%checkout%" (
    git.exe -c core.autocrlf=false clone "%url%" "%checkout%"
    if errorlevel 1 goto failed
)
if not exist "%checkout%\.git" goto unexpected
pushd "%checkout%" || goto failed
set "origin="
for /f "delims=" %%R in ('git.exe remote get-url origin') do set "origin=%%R"
if not "%origin%"=="%repo%" if not "%origin%"=="%sshRepo%" goto unexpected
git.exe diff --quiet HEAD --
if errorlevel 1 goto unexpected
if not exist "deploy-eventhub.ps1" (
    git.exe pull --ff-only origin main
    if errorlevel 1 goto failed
)
git.exe ls-files --error-unmatch deploy-eventhub.ps1 >nul
if errorlevel 1 goto unexpected
powershell.exe -NoProfile -ExecutionPolicy Bypass -File ".\deploy-eventhub.ps1"
set "result=%ERRORLEVEL%"
if "%result%"=="3010" echo Restart Windows and run this file again.
if "%result%"=="0" start "" "http://127.0.0.1:3000/"
pause
exit /b %result%

:unexpected
echo Unexpected repository or local changes in "%checkout%". Setup stopped.
:failed
pause
exit /b 1
