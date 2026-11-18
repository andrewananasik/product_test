param(
    [string]$WebUrl = 'http://localhost:3000',
    [string]$ApiUrl = 'http://localhost:8090'
)

$ErrorActionPreference = 'Stop'
$projectPath = Split-Path $PSScriptRoot -Parent
Push-Location $projectPath
$previousEncoding = $OutputEncoding
$OutputEncoding = [System.Text.UTF8Encoding]::new($false)
$bitrixCompose = @('-p', 'eventhub-bitrix', '-f', '../bitrix-env/docker-compose.yml', '-f', 'docker/bitrix.local.yaml')
$client = [System.Net.Http.HttpClient]::new()
$client.Timeout = [TimeSpan]::FromSeconds(15)
$createdRegistrationId = $null
$initialPublication = $null

function Set-BitrixPublication([string]$Active = 'status') {
    $output = Get-Content -LiteralPath "$PSScriptRoot/bitrix-publication.php" -Raw -Encoding utf8 |
        docker compose @bitrixCompose exec -T --user bitrix --workdir /opt/www php php -- $Active
    if ($LASTEXITCODE -ne 0) { throw 'Bitrix publication update failed.' }
    return ($output | ConvertFrom-Json)
}

function Request([string]$Url, [int]$Expected, [string]$Token = '', [string]$Method = 'GET') {
    $request = [System.Net.Http.HttpRequestMessage]::new([System.Net.Http.HttpMethod]::new($Method), $Url)
    if ($Token) { $request.Headers.Authorization = [System.Net.Http.Headers.AuthenticationHeaderValue]::new('Bearer', $Token) }
    $response = $client.SendAsync($request).GetAwaiter().GetResult()
    try {
        $body = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult()
        if ([int]$response.StatusCode -ne $Expected) { throw "$Method $Url expected $Expected, got $([int]$response.StatusCode)" }
        return $body
    } finally { $response.Dispose(); $request.Dispose() }
}

function Wait-Publication([bool]$Published) {
    $watch = [System.Diagnostics.Stopwatch]::StartNew()
    do {
        $snapshot = Request "$ApiUrl/api/events/demo-one-seat" 200 'local-demo-alice' | ConvertFrom-Json
        if ($snapshot.published -eq $Published) { return }
        Start-Sleep -Seconds 1
    } while ($watch.Elapsed.TotalSeconds -lt 60)
    throw 'Bitrix synchronization exceeded one minute.'
}

try {
    $initialPublication = (Set-BitrixPublication).active
    if ($initialPublication -ne 'Y') { throw 'Publish the demo event before running this test.' }
    $before = Request "$ApiUrl/api/events/demo-one-seat" 200 'local-demo-alice' | ConvertFrom-Json
    $registrationId = $before.registrationId
    if (!$registrationId) {
        $record = Request "$ApiUrl/api/events/demo-one-seat/registrations" 201 'local-demo-alice' 'POST' | ConvertFrom-Json
        $registrationId = $record.registrationId
        $createdRegistrationId = $registrationId
    }
    $null = Request "$WebUrl/events/demo-one-seat?participant=guest" 200
    $null = Set-BitrixPublication 'N'
    Wait-Publication $false
    foreach ($path in @('/', '/?participant=guest', '/?participant=invalid', '/?participant=alice&participant=bob', '/events/demo-one-seat?participant=guest')) {
        $html = Request "$WebUrl$path" 410
        if (!$html.Contains('Мероприятие снято с публикации')) { throw 'The 410 document is missing its message.' }
        if ($html.Contains('local-demo-')) { throw 'A server token leaked into HTML.' }
    }
    $null = Request "$ApiUrl/api/events/demo-one-seat" 410
    $null = Request "$ApiUrl/api/me/registrations" 401
    $mine = Request "$ApiUrl/api/me/registrations" 200 'local-demo-alice' | ConvertFrom-Json
    if (!($mine.registrations | Where-Object registrationId -eq $registrationId)) { throw 'The registration disappeared.' }
    $account = Request "$WebUrl/my-registrations?participant=alice" 200
    if (!$account.Contains('Ваша запись сохранена')) { throw 'The account did not retain the unpublished event.' }
    $detail = Request "$WebUrl/events/demo-one-seat?participant=alice" 200
    if (!$detail.Contains('Отменить запись')) { throw 'The registered participant cannot manage her seat.' }
    Write-Output 'PASS: guest document is 410; Alice can open her saved registration.'

    $null = Set-BitrixPublication 'Y'
    Wait-Publication $true
    $null = Request "$WebUrl/events/demo-one-seat?participant=guest" 200
    $after = Request "$ApiUrl/api/events/demo-one-seat" 200 'local-demo-alice' | ConvertFrom-Json
    if ($after.registrationId -ne $registrationId) { throw 'Registration identity changed.' }
    Write-Output 'PASS: republishing restores guest HTTP 200 and preserves the registration ID.'
} finally {
    try {
        if ($initialPublication) { $null = Set-BitrixPublication $initialPublication }
        if ($createdRegistrationId) {
            $null = Request "$ApiUrl/api/events/demo-one-seat/registrations/$createdRegistrationId" 204 'local-demo-alice' 'DELETE'
        }
    } finally {
        $client.Dispose()
        $OutputEncoding = $previousEncoding
        Pop-Location
    }
}
