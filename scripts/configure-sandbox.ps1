& {
    $ErrorActionPreference = "Stop"

    $root = Split-Path -Parent $PSScriptRoot
    $local = Join-Path $root ".env"
    $example = Join-Path $root ".env.example"
    . (Join-Path $PSScriptRoot "env.ps1")

    $source = if (Test-Path -LiteralPath $local) { $local } else { $example }
    $values = Read-DarajaEnv $source
    $existing = Get-DarajaConfig $values

    function Read-Secret {
        param([string]$Label, [string]$Existing)
        while ($true) {
            $prompt = $Label
            if ($Existing) { $prompt += " [Enter to keep existing]" }
            $secure = Read-Host $prompt -AsSecureString
            $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
            try {
                $value = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer).Trim()
            }
            finally {
                [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer)
                $secure.Dispose()
            }
            if (-not $value -and $Existing) { return $Existing }
            if ($value -match '^[!-~]+$') { return $value }
            Write-Host "Enter a valid non-empty credential."
        }
    }

    Write-Host "WAMBULABS - DARAJA SANDBOX CONFIGURATION"
    Write-Host "Use sandbox credentials only. Do not run inside a transcript."

    $key = Read-Secret "Consumer Key" $existing.consumer_key
    $secret = Read-Secret "Consumer Secret" $existing.consumer_secret
    $passkey = Read-Secret "M-Pesa Express Passkey" $existing.passkey
    do {
        $shortcode = Read-Host "Sandbox shortcode [$($existing.shortcode)]"
        if (-not $shortcode) { $shortcode = $existing.shortcode }
    } while ($shortcode -notmatch '^[0-9]{5,7}$')

    $callback = Read-Host "HTTPS callback origin [Enter to keep or configure later]"
    if (-not $callback) { $callback = $existing.callback_base }

    $config = [ordered]@{
        consumer_key = $key
        consumer_secret = $secret
        shortcode = $shortcode
        passkey = $passkey
        callback_base = ([string]$callback).TrimEnd("/")
    }

    $json = $config | ConvertTo-Json -Compress
    Write-Host "Verifying sandbox OAuth..."
    $previous = $ErrorActionPreference
    try {
        $ErrorActionPreference = "Continue"
        $json | & php.exe (Join-Path $PSScriptRoot "verify-oauth.php")
        $code = $LASTEXITCODE
    }
    finally { $ErrorActionPreference = $previous }

    if ($code -ne 0) { throw "Configuration not saved. Existing credentials preserved." }

    Set-DarajaConfig $values $config
    Write-DarajaEnv $local $values

    Write-Host "Private .env configuration: SAVED"
    Write-Host "OAuth credentials: VERIFIED"
    Write-Host "Access token: NOT DISPLAYED"
    Write-Host "Shortcode and passkey: PENDING STK TEST"
    if ($config.callback_base) { Write-Host "Callback origin: CONFIGURED" }
    else { Write-Host "Callback origin: PENDING" }
    Write-Host "Environment: SANDBOX"
    Write-Host "No STK Push was initiated."
}
