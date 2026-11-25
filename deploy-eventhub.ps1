#Requires -Version 5.1
#Requires -RunAsAdministrator
$ErrorActionPreference = 'Stop'
function Run($program) {
    & $program @args
    if ($LASTEXITCODE -ne 0) { throw "$program failed (exit $LASTEXITCODE)." }
}

$os = Get-CimInstance Win32_OperatingSystem
if ($os.ProductType -ne 1) { throw 'Windows Server requires a separate Linux host or VM for this deployment.' }
$computer = Get-CimInstance Win32_ComputerSystem
$cpu = Get-CimInstance Win32_Processor | Select-Object -First 1
if (!$computer.HypervisorPresent -and !($cpu.VirtualizationFirmwareEnabled -and $cpu.SecondLevelAddressTranslationExtensions)) {
    throw 'Hardware virtualization unavailable. Enable Intel VT-x / AMD SVM in UEFI, or enable nested virtualization on the VM host. No installation started.'
}

$restart = $false
foreach ($feature in 'Microsoft-Windows-Subsystem-Linux','VirtualMachinePlatform') {
    $state = (Get-WindowsOptionalFeature -Online -FeatureName $feature).State
    if ($state -eq 'EnablePending') { $restart = $true }
    elseif ($state -ne 'Enabled') {
        $result = Enable-WindowsOptionalFeature -Online -FeatureName $feature -All -NoRestart
        if ($result.RestartNeeded) { $restart = $true }
    }
}
if ($restart) { Write-Host 'Restart Windows, then run this same command again.'; exit 3010 }
Run wsl.exe --update
foreach ($package in @(@('git.exe','Git.Git'),@('docker.exe','Docker.DockerDesktop'))) {
    if (!(Get-Command $package[0] -ErrorAction SilentlyContinue)) {
        Run winget.exe install --exact --id $package[1] --source winget --accept-source-agreements
        $env:Path = [Environment]::GetEnvironmentVariable('Path','Machine') + ';' + [Environment]::GetEnvironmentVariable('Path','User')
    }
}
Run docker desktop start
$engine = Run docker info --format '{{.OSType}}'
if ($engine -ne 'linux') { throw 'Switch Docker Desktop to Linux containers and run again.' }
Run docker compose version

$repo = 'https://github.com/andrewananasik/product_test.git'
$dir = Join-Path $env:USERPROFILE 'eventhub-acceptance'
if (Test-Path (Join-Path $PSScriptRoot '.git')) {
    $dir = $PSScriptRoot
}
if (!(Test-Path -LiteralPath $dir)) { Run git -c core.autocrlf=false clone $repo $dir }
Set-Location -LiteralPath $dir
if ((Run git remote get-url origin) -notin @($repo,'git@github.com:andrewananasik/product_test.git') -or (Run git status --porcelain --untracked-files=no)) {
    throw "Unexpected origin or modified checkout: $dir"
}
Run git -c core.autocrlf=false submodule update --init --recursive
Set-Location eventhub
$doubles = '../tz/product-test-main'
if (!(Test-Path "$doubles/.env")) { Copy-Item "$doubles/.env.example" "$doubles/.env" }
$bx = @('-p','eventhub-bitrix','-f','../bitrix-env/docker-compose.yml','-f','docker/bitrix.local.yaml')
$portOwners = @{
    8588='eventhub-bitrix/nginx'; 3000='eventhub/web'; 8090='eventhub/api'
    8081='eventhub-doubles/gateway'; 8025='eventhub-doubles/mailpit'
    1025='eventhub-doubles/toxiproxy'; 8474='eventhub-doubles/toxiproxy'
}
$blockers = @{}
$published = @{}
foreach ($id in @(Run docker ps -q --no-trunc)) {
    $container = (Run docker inspect $id | Out-String | ConvertFrom-Json)
    $labels = $container.Config.Labels
    $owner = "$($labels.'com.docker.compose.project')/$($labels.'com.docker.compose.service')"
    foreach ($mapping in $container.NetworkSettings.Ports.PSObject.Properties) {
        if ($mapping.Name -notlike '*/tcp') { continue }
        foreach ($binding in $mapping.Value) {
            if ($binding.HostIp -notin @('0.0.0.0','127.0.0.1','::','')) { continue }
            $port = [int]$binding.HostPort
            if (!$portOwners.ContainsKey($port)) { continue }
            $published[$port] = $true
            if ($owner -ne $portOwners[$port]) {
                $blockers[$id] = $container.Name.TrimStart('/')
                Write-Host "Port $port is used by Docker container $($blockers[$id]) (project/service $owner)."
            }
        }
    }
}
foreach ($listener in Get-NetTCPConnection -State Listen) {
    $port = [int]$listener.LocalPort
    if ($portOwners.ContainsKey($port) -and !$published.ContainsKey($port) -and $listener.LocalAddress -in @('0.0.0.0','127.0.0.1','::')) {
        throw "Port $port is held by Windows process PID $($listener.OwningProcess). No containers stopped."
    }
}
if ($blockers.Count) {
    if ((Read-Host 'Stop the listed containers to continue? Type Y and press Enter') -ne 'Y') {
        throw 'Installation cancelled. No containers stopped.'
    }
    foreach ($id in $blockers.Keys) {
        Run docker stop $id
        Write-Host "To restart later: docker start $($blockers[$id])"
    }
}
Run docker compose @bx up -d --wait nginx
$php = @('exec','-T','--user','bitrix','--workdir','/opt/www','php')
function Test-BitrixAdministrator {
    $probe = @'
<?php
if (!is_file('bitrix/.settings.php')) { echo 'pending'; exit; }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli('mysql', 'eventhub_bitrix', 'eventhub-bitrix-local', 'eventhub_bitrix');
    $row = $db->query("SELECT 1 FROM b_user u JOIN b_user_group g ON g.USER_ID=u.ID WHERE u.ACTIVE='Y' AND g.GROUP_ID=1 LIMIT 1")->fetch_row();
    echo $row ? 'ready' : 'pending';
} catch (mysqli_sql_exception $error) {
    if ($error->getCode() === 1146) { echo 'pending'; exit; }
    fwrite(STDERR, "Bitrix database check failed: ".$error->getCode().PHP_EOL);
    exit(1);
}
'@
    $result = $probe | docker compose @bx @php php
    if ($LASTEXITCODE -ne 0) { throw 'Unable to verify the Bitrix administrator.' }
    return $result -eq 'ready'
}
if (!(Test-BitrixAdministrator)) {
    Run docker compose @bx @php sh -ec 'if [ ! -s index.php ] && [ ! -s bitrixsetup.php ]; then wget -O bitrixsetup.tmp https://www.1c-bitrix.ru/download/scripts/bitrixsetup.php && mv bitrixsetup.tmp bitrixsetup.php; fi'
    docker compose @bx @php test -s index.php
    $url = if ($LASTEXITCODE -eq 0) { 'http://127.0.0.1:8588/index.php' } else { 'http://127.0.0.1:8588/bitrixsetup.php?lang=ru' }
    Write-Host "Complete Bitrix Start at $url. DB host: mysql; existing database and user: eventhub_bitrix; DB password: eventhub-bitrix-local. Create the administrator."
    Start-Process $url
    do {
        Read-Host 'Finish the wizard in the browser, then press Enter to check'
        $ready = Test-BitrixAdministrator
        if (!$ready) { Write-Host "Administrator not found yet. Continue at $url" }
    } until ($ready)
}
$OutputEncoding = [Text.UTF8Encoding]::new($false)
Get-Content bitrix/seed.php -Encoding UTF8 -Raw | docker compose @bx @php php
if ($LASTEXITCODE -ne 0) { throw 'Bitrix seed failed.' }
$env:GATEWAY_PORT = '127.0.0.1:8081'
$env:MAILPIT_UI_PORT = '127.0.0.1:8025'
$env:SMTP_PORT = '127.0.0.1:1025'
$env:TOXIPROXY_API_PORT = '127.0.0.1:8474'
Run docker compose -f "$doubles/docker-compose.yml" up -d --wait gateway mailpit toxiproxy
Run docker compose -f compose.yaml -f docker/payments.local.yaml up -d --build --wait
if ((Invoke-RestMethod http://127.0.0.1:8090/api/health).status -ne 'ok') { throw 'API health check failed.' }
for ($i=0; $i -lt 30; $i++) {
    $catalog = (Invoke-WebRequest -UseBasicParsing http://127.0.0.1:8090/api/events).Content
    if ($catalog.Contains('"demo-one-seat"')) {
        $null = Invoke-WebRequest -UseBasicParsing http://127.0.0.1:3000/
        Write-Host 'EventHub ready: http://127.0.0.1:3000/'
        exit 0
    }
    Start-Sleep -Seconds 2
}
throw 'Demo event missing after sync. Check docker compose logs content-sync.'
