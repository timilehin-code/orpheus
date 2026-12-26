param(
    [string]$BaseUrl = "http://localhost/orpheus/backend/public/api/playlists",
    [string]$PlaylistUrl = "https://music.youtube.com/playlist?list=PL4fGSI1pDJn6jXS_Tv_N9B8Z0HTRVJE0m",
    [string]$Slug = "",
    [int]$MaxPollSeconds = 180,
    [int]$PollIntervalSeconds = 3,
    [switch]$IncludePostChecks,
    [switch]$ClearLog
)

Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$logPath = Join-Path $PSScriptRoot "workers\worker.log"
if ($ClearLog -and (Test-Path $logPath)) {
    Clear-Content $logPath
}

function Invoke-ApiRequest {
    param(
        [Parameter(Mandatory = $true)][string]$Uri,
        [string]$Method = "GET",
        [hashtable]$Headers = @{},
        [string]$JsonBody = ""
    )

    $params = @{
        Uri             = $Uri
        Method          = $Method
        Headers         = $Headers
        UseBasicParsing = $true
    }
    if ($JsonBody -ne "") {
        $params.ContentType = "application/json"
        $params.Body = $JsonBody
    }

    try {
        $res = Invoke-WebRequest @params
        return [pscustomobject]@{
            StatusCode = [int]$res.StatusCode
            Headers    = $res.Headers
            RawBody    = [string]$res.Content
        }
    } catch {
        $response = $_.Exception.Response
        if (-not $response) {
            throw
        }

        $raw = ""
        try {
            $stream = $response.GetResponseStream()
            if ($stream) {
                $reader = New-Object System.IO.StreamReader($stream)
                $raw = $reader.ReadToEnd()
                $reader.Dispose()
            }
        } catch {
            $raw = ""
        }

        return [pscustomobject]@{
            StatusCode = [int]$response.StatusCode
            Headers    = $response.Headers
            RawBody    = $raw
        }
    }
}

function Fail-Test {
    param(
        [string]$Message,
        [string]$RawBody = ""
    )
    Write-Host "FAIL: $Message" -ForegroundColor Red
    if ($RawBody -ne "") {
        Write-Host "--- Raw Response ---" -ForegroundColor DarkGray
        Write-Host $RawBody
        Write-Host "--------------------" -ForegroundColor DarkGray
    }
    exit 1
}

function Parse-JsonOrFail {
    param(
        [pscustomobject]$Response,
        [string]$StepName
    )

    $trimmed = $Response.RawBody.Trim()
    if ($trimmed -notmatch '^[\{\[]') {
        Fail-Test "$StepName returned non-JSON output (likely a PHP warning or HTML error)." $Response.RawBody
    }

    try {
        return ($trimmed | ConvertFrom-Json)
    } catch {
        Fail-Test "$StepName returned malformed JSON." $Response.RawBody
    }
}

function Assert-NotRateLimited {
    param(
        [pscustomobject]$Response,
        [string]$StepName
    )
    if ($Response.StatusCode -eq 429) {
        $retry = $Response.Headers["Retry-After"]
        $waitMsg = if ($retry) { " (Retry-After: ${retry}s)" } else { "" }
        Fail-Test "$StepName hit rate limit HTTP 429$waitMsg. Wait before re-running or pass -Slug to poll without POSTing." $Response.RawBody
    }
}

# 1. Read-only slug validation checks (0 rate-limit hits)
foreach ($bad in @("not-valid", "00000000")) {
    $res = Invoke-ApiRequest -Uri "$BaseUrl/$bad"
    if ($res.StatusCode -ne 404) {
        Fail-Test "GET /$bad expected HTTP 404, got $($res.StatusCode)" $res.RawBody
    }
    Write-Host "PASS: GET /$bad -> HTTP 404" -ForegroundColor Green
}

# 2. CORS preflight (0 rate-limit hits)
$cors = Invoke-ApiRequest -Uri $BaseUrl -Method "OPTIONS" -Headers @{
    "Origin"                        = "http://localhost:5173"
    "Access-Control-Request-Method" = "POST"
}
$acao = $cors.Headers["Access-Control-Allow-Origin"]
if ($cors.StatusCode -ne 204 -or $acao -ne "http://localhost:5173") {
    Fail-Test "OPTIONS preflight expected 204 + ACAO http://localhost:5173, got HTTP $($cors.StatusCode) | ACAO=$acao" $cors.RawBody
}
Write-Host "PASS: OPTIONS preflight -> HTTP 204 | ACAO: $acao" -ForegroundColor Green

# 3. Optional bad-URL checks (2 POSTs)
if ($IncludePostChecks) {
    $badUrls = @(
        "https://example.com/not-a-playlist",
        "https://music.youtube.com/playlist?list=RDCLAK5uy_kmPRjHDECIcuVwnKsx2Ng7fyNgFKWNJFs"
    )
    foreach ($u in $badUrls) {
        $body = @{ url = $u } | ConvertTo-Json -Compress
        $res = Invoke-ApiRequest -Uri $BaseUrl -Method "POST" -JsonBody $body
        Assert-NotRateLimited $res "POST bad URL ($u)"
        $null = Parse-JsonOrFail $res "POST bad URL ($u)"
        if ($res.StatusCode -ne 422) {
            Fail-Test "POST bad URL expected HTTP 422, got $($res.StatusCode)" $res.RawBody
        }
        Write-Host "PASS: Bad URL rejected -> HTTP 422" -ForegroundColor Green
    }
}

# 4. Submit playlist (1 POST) OR reuse an existing -Slug (0 POSTs)
$targetSlug = $Slug.Trim()
$submitBody = @{ url = $PlaylistUrl } | ConvertTo-Json -Compress

if ($targetSlug -eq "") {
    $submitRes = Invoke-ApiRequest -Uri $BaseUrl -Method "POST" -JsonBody $submitBody
    Assert-NotRateLimited $submitRes "POST /api/playlists"
    if ($submitRes.StatusCode -notin @(200, 201)) {
        Fail-Test "POST /api/playlists expected 200 or 201, got HTTP $($submitRes.StatusCode)" $submitRes.RawBody
    }

    $job = Parse-JsonOrFail $submitRes "POST /api/playlists"
    if (-not $job.PSObject.Properties["slug"] -or $job.slug -notmatch '^[a-f0-9]{8}$') {
        Fail-Test "POST /api/playlists returned an invalid or missing slug." $submitRes.RawBody
    }

    $targetSlug = $job.slug
    Write-Host "PASS: POST /api/playlists -> HTTP $($submitRes.StatusCode) | slug=$targetSlug status=$($job.status)" -ForegroundColor Green

    if ($IncludePostChecks) {
        $dupRes = Invoke-ApiRequest -Uri $BaseUrl -Method "POST" -JsonBody $submitBody
        Assert-NotRateLimited $dupRes "Duplicate POST check"
        $dup = Parse-JsonOrFail $dupRes "Duplicate POST check"
        if ($dup.slug -ne $targetSlug) {
            Fail-Test "Duplicate submit returned different slug: expected $targetSlug, got $($dup.slug)" $dupRes.RawBody
        }
        Write-Host "PASS: Duplicate submit returned same slug ($targetSlug)" -ForegroundColor Green
    }
} else {
    Write-Host "INFO: Using existing slug '$targetSlug' (0 POST requests consumed)" -ForegroundColor Cyan
}

# 5. Poll GET /api/playlists/{slug} until completed or failed
$elapsed = 0
$state = $null

while ($elapsed -le $MaxPollSeconds) {
    $pollRes = Invoke-ApiRequest -Uri "$BaseUrl/$targetSlug"
    if ($pollRes.StatusCode -ne 200) {
        Fail-Test "GET /$targetSlug expected HTTP 200, got $($pollRes.StatusCode)" $pollRes.RawBody
    }

    $state = Parse-JsonOrFail $pollRes "GET /$targetSlug"
    Write-Host "[${elapsed}s] status=$($state.status) progress=$($state.processed_count)/$($state.track_count) truncated=$($state.is_truncated)"

    if ($state.status -eq "completed") {
        break
    }
    if ($state.status -eq "failed") {
        Fail-Test "Playlist failed: $($state.error_message)"
    }

    Start-Sleep -Seconds $PollIntervalSeconds
    $elapsed += $PollIntervalSeconds
}

if (-not $state -or $state.status -ne "completed") {
    Fail-Test "Timed out after ${MaxPollSeconds}s waiting for slug '$targetSlug' to complete."
}

# 6. Validate track payload shape
$tracks = @($state.tracks)
if ($tracks.Count -eq 0) {
    Fail-Test "Playlist completed with 0 tracks."
}

$first = $tracks[0]
if (-not $first.PSObject.Properties["links"]) {
    Fail-Test "First track is missing the links object."
}
foreach ($p in @("spotify", "apple_music", "youtube_music")) {
    if (-not $first.links.PSObject.Properties[$p]) {
        Fail-Test "First track is missing links.$p"
    }
}

Write-Host "PASS: Completed with $($tracks.Count) tracks." -ForegroundColor Green
Write-Host "First track:" -ForegroundColor Cyan
$first | ConvertTo-Json -Depth 4

# 7. Tail worker log (uses $PSScriptRoot so it always resolves to backend\workers\worker.log)
if (Test-Path $logPath) {
    Write-Host "--- worker.log (tail 10) ---" -ForegroundColor DarkGray
    Get-Content $logPath -Tail 10
}