<#
.SYNOPSIS
  Read-only HTTP smoke test for Smart Queue.

.DESCRIPTION
  Checks the main pages, public API, CSRF rejection and authentication redirects.
  It does NOT create tickets, users, services or counters, so it is safe to run
  against a database that already contains real data.

  By default it runs against the Docker setup (http://127.0.0.1:8080).
  For XAMPP, use the folder URL, for example:
    .\tests\smoke.ps1 -BaseUrl http://localhost/queue-management-system
  For PHP's built-in server:
    .\tests\smoke.ps1 -BaseUrl http://127.0.0.1:8000

  Optionally pass administrator credentials to test the authenticated pages:
    .\tests\smoke.ps1 -AdminEmail admin@example.com -AdminPassword 'YourPassword'

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File .\tests\smoke.ps1

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File .\tests\smoke.ps1 `
    -BaseUrl http://localhost/queue-management-system `
    -AdminEmail admin@example.com -AdminPassword 'AdminPass123'
#>
param(
    [string]$BaseUrl = 'http://127.0.0.1:8080',
    [string]$AdminEmail = '',
    [string]$AdminPassword = ''
)

$ErrorActionPreference = 'Stop'
$script:Pass = 0
$script:Fail = 0
$base = $BaseUrl.TrimEnd('/')

function Invoke-TestRequest {
    param(
        [string]$Method = 'GET',
        [string]$Url,
        [hashtable]$Body,
        [Microsoft.PowerShell.Commands.WebRequestSession]$Session
    )

    $params = @{
        Uri                = $Url
        Method             = $Method
        UseBasicParsing    = $true
        MaximumRedirection = 0
    }
    if ($Session) { $params['WebSession'] = $Session }
    if ($Body)    { $params['Body'] = $Body }

    try {
        $response = Invoke-WebRequest @params
        return [pscustomobject]@{
            Status  = [int]$response.StatusCode
            Body    = [string]$response.Content
            Headers = $response.Headers
        }
    }
    catch {
        # Windows PowerShell 5.1 throws MaximumRedirectExceeded for a 302 when
        # redirection is disabled; the response object is not always available.
        if ($_.FullyQualifiedErrorId -like 'MaximumRedirectExceeded*') {
            return [pscustomobject]@{ Status = 302; Body = ''; Headers = @{} }
        }

        $errorResponse = $_.Exception.Response
        if ($null -eq $errorResponse) { throw }

        $status = [int]$errorResponse.StatusCode
        $rawBody = ''

        # Windows PowerShell consumes the error stream before we can read it;
        # the body is available from ErrorDetails instead.
        if ($null -ne $_.ErrorDetails -and $_.ErrorDetails.Message) {
            $rawBody = [string]$_.ErrorDetails.Message
        }
        # PowerShell 7 / .NET Core
        elseif ($errorResponse.GetType().FullName -eq 'System.Net.Http.HttpResponseMessage') {
            $rawBody = $errorResponse.Content.ReadAsStringAsync().GetAwaiter().GetResult()
        }
        else {
            # Windows PowerShell 5.1 / .NET Framework
            try {
                $stream = $errorResponse.GetResponseStream()
                if ($stream) {
                    $reader = New-Object System.IO.StreamReader($stream)
                    $rawBody = $reader.ReadToEnd()
                    $reader.Dispose()
                }
            }
            catch { }
        }

        return [pscustomobject]@{
            Status  = $status
            Body    = [string]$rawBody
            Headers = $errorResponse.Headers
        }
    }
}

function Check {
    param(
        [string]$Label,
        [bool]$Condition,
        [string]$Detail = ''
    )
    if ($Condition) {
        $script:Pass++
        Write-Host ('PASS  ' + $Label) -ForegroundColor Green
    }
    else {
        $script:Fail++
        if ($Detail -ne '') {
            Write-Host ('FAIL  ' + $Label + '  [' + $Detail + ']') -ForegroundColor Red
        }
        else {
            Write-Host ('FAIL  ' + $Label) -ForegroundColor Red
        }
    }
}

function ConvertFrom-JsonSafe {
    param([string]$Text)
    try { return $Text | ConvertFrom-Json } catch { return $null }
}

Write-Host ''
Write-Host ('Smart Queue smoke test: ' + $base) -ForegroundColor Cyan
Write-Host ''

$session = New-Object Microsoft.PowerShell.Commands.WebRequestSession

# ---------------------------------------------------------------------------
# Static pages and assets
# ---------------------------------------------------------------------------
$r = Invoke-TestRequest -Url ($base + '/login.html') -Session $session
Check 'login.html loads' ($r.Status -eq 200 -and $r.Body -match 'Staff login') ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/visitor/index.html') -Session $session
Check 'visitor page loads' ($r.Status -eq 200 -and $r.Body -match 'Smart Queue') ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/display/index.html') -Session $session
Check 'display page loads' ($r.Status -eq 200 -and $r.Body -match 'Appels des tickets') ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/assets/css/app.css') -Session $session
Check 'shared CSS loads' ($r.Status -eq 200 -and $r.Body -match '#2455a4') ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/assets/js/login.js') -Session $session
Check 'login JavaScript loads' ($r.Status -eq 200 -and $r.Body -match 'csrf') ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/setup.php') -Session $session
Check 'setup page is reachable or locked' ($r.Status -eq 200 -or $r.Status -eq 403) ('status=' + $r.Status)

# ---------------------------------------------------------------------------
# Public API
# ---------------------------------------------------------------------------
$r = Invoke-TestRequest -Url ($base + '/api.php?action=token') -Session $session
$tokenJson = ConvertFrom-JsonSafe $r.Body
$visitorCsrf = if ($tokenJson) { [string]$tokenJson.csrf_token } else { '' }
Check 'GET api.php?action=token returns a token' ($r.Status -eq 200 -and $visitorCsrf.Length -eq 64) ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/api.php?action=services') -Session $session
$servicesJson = ConvertFrom-JsonSafe $r.Body
Check 'GET api.php?action=services works' ($r.Status -eq 200 -and $servicesJson -and $servicesJson.ok -eq $true) ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/api.php?action=board') -Session $session
$boardJson = ConvertFrom-JsonSafe $r.Body
Check 'GET api.php?action=board works' ($r.Status -eq 200 -and $boardJson -and $boardJson.ok -eq $true) ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/api.php?action=ticket&id=0&token=' + ('0' * 64)) -Session $session
$invalidIdJson = ConvertFrom-JsonSafe $r.Body
Check 'ticket with invalid id returns 400 invalid_id' ($r.Status -eq 400 -and $invalidIdJson.code -eq 'invalid_id') ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/api.php?action=ticket&id=1') -Session $session
$missingTokenJson = ConvertFrom-JsonSafe $r.Body
Check 'ticket without token returns 400 invalid_token' ($r.Status -eq 400 -and $missingTokenJson.code -eq 'invalid_token') ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/api.php?action=take') -Session $session
$wrongMethodJson = ConvertFrom-JsonSafe $r.Body
Check 'GET api.php?action=take returns 405' ($r.Status -eq 405 -and $wrongMethodJson.code -eq 'method_not_allowed') ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/api.php?action=does-not-exist') -Session $session
$unknownJson = ConvertFrom-JsonSafe $r.Body
Check 'unknown API action returns 404' ($r.Status -eq 404 -and $unknownJson.code -eq 'unknown_action') ('status=' + $r.Status)

$r = Invoke-TestRequest -Method POST -Url ($base + '/api.php?action=take') -Body @{ service_id = '1' } -Session $session
$takeCsrfJson = ConvertFrom-JsonSafe $r.Body
Check 'POST take without CSRF returns 403' ($r.status -eq 403 -and $takeCsrfJson.code -eq 'csrf') ('status=' + $r.Status)

$r = Invoke-TestRequest -Method POST -Url ($base + '/api.php?action=cancel') -Body @{ id = '1'; token = ('0' * 64) } -Session $session
$cancelCsrfJson = ConvertFrom-JsonSafe $r.Body
Check 'POST cancel without CSRF returns 403' ($r.status -eq 403 -and $cancelCsrfJson.code -eq 'csrf') ('status=' + $r.Status)

# ---------------------------------------------------------------------------
# Login / logout / protected pages
# ---------------------------------------------------------------------------
$r = Invoke-TestRequest -Url ($base + '/login.php?action=csrf') -Session $session
$loginTokenJson = ConvertFrom-JsonSafe $r.Body
$loginCsrf = if ($loginTokenJson) { [string]$loginTokenJson.csrf_token } else { '' }
Check 'GET login.php?action=csrf returns a token' ($r.Status -eq 200 -and $loginCsrf.Length -eq 64) ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/login.php') -Session $session
$loginGetJson = ConvertFrom-JsonSafe $r.Body
Check 'GET login.php (no action) returns 405' ($r.Status -eq 405 -and $loginGetJson.code -eq 'method_not_allowed') ('status=' + $r.Status)

$r = Invoke-TestRequest -Method POST -Url ($base + '/login.php') -Body @{
    email = 'nobody@example.com'
    password = 'not-a-real-password'
} -Session $session
$loginNoCsrfJson = ConvertFrom-JsonSafe $r.Body
Check 'POST login without CSRF returns 403' ($r.status -eq 403 -and $loginNoCsrfJson.code -eq 'csrf') ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/admin/index.php') -Session $session
Check 'admin dashboard redirects anonymous users' ($r.Status -eq 302) ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/admin/report.php') -Session $session
Check 'reports redirect anonymous users' ($r.Status -eq 302) ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/agent/index.php') -Session $session
Check 'agent desk redirects anonymous users' ($r.Status -eq 302) ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/agent/index.php?ajax=state') -Session $session
Check 'agent state redirects anonymous users' ($r.Status -eq 302) ('status=' + $r.Status)

$r = Invoke-TestRequest -Url ($base + '/logout.php') -Session $session
Check 'GET logout redirects' ($r.Status -eq 302) ('status=' + $r.Status)

# ---------------------------------------------------------------------------
# Optional authenticated checks (read-only)
# ---------------------------------------------------------------------------
if ($AdminEmail -ne '' -and $AdminPassword -ne '') {
    $adminSession = New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $r = Invoke-TestRequest -Url ($base + '/login.php?action=csrf') -Session $adminSession
    $adminTokenJson = ConvertFrom-JsonSafe $r.Body
    $adminCsrf = if ($adminTokenJson) { [string]$adminTokenJson.csrf_token } else { '' }

    $r = Invoke-TestRequest -Method POST -Url ($base + '/login.php') -Body @{
        csrf_token = $adminCsrf
        email      = $AdminEmail
        password   = $AdminPassword
    } -Session $adminSession
    $loginJson = ConvertFrom-JsonSafe $r.Body
    Check 'admin login succeeds' ($r.Status -eq 200 -and $loginJson -and $loginJson.ok -eq $true) ('status=' + $r.Status + ' body=' + $r.Body)

    $r = Invoke-TestRequest -Url ($base + '/admin/index.php') -Session $adminSession
    Check 'admin dashboard loads after login' ($r.Status -eq 200 -and $r.Body -match 'Admin dashboard') ('status=' + $r.Status)

    $adminPageCsrf = ''
    if ($r.Body -match 'name="csrf-token" content="([a-f0-9]{32,})"') { $adminPageCsrf = $Matches[1] }

    $r = Invoke-TestRequest -Url ($base + '/admin/report.php') -Session $adminSession
    Check 'report page loads after login' ($r.Status -eq 200 -and $r.Body -match 'Per service') ('status=' + $r.Status)

    $r = Invoke-TestRequest -Url ($base + '/agent/index.php') -Session $adminSession
    Check 'agent desk loads for an admin' ($r.Status -eq 200 -and $r.Body -match 'Agent desk') ('status=' + $r.Status)

    if ($adminPageCsrf -ne '') {
        $r = Invoke-TestRequest -Method POST -Url ($base + '/logout.php') -Body @{ csrf_token = $adminPageCsrf } -Session $adminSession
        Check 'POST logout redirects' ($r.Status -eq 302) ('status=' + $r.Status)

        $r = Invoke-TestRequest -Url ($base + '/admin/index.php') -Session $adminSession
        Check 'dashboard is protected after logout' ($r.Status -eq 302) ('status=' + $r.Status)
    }
    else {
        Check 'admin page contains a CSRF token' $false 'token not found'
    }
}

Write-Host ''
Write-Host ('PASS: ' + $script:Pass + '   FAIL: ' + $script:Fail) -ForegroundColor Cyan
if ($script:Fail -gt 0) { exit 1 }
exit 0

