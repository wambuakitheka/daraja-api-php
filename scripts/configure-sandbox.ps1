& {
    $ErrorActionPreference = "Stop"

    $root = Split-Path -Parent $PSScriptRoot
    $local = Join-Path $root "config.local.json"
    $example = Join-Path $root "config.example.json"

    $source = if (Test-Path $local) { $local } else { $example }

    $existing = [IO.File]::ReadAllText($source) | ConvertFrom-Json

    function Read-Secret {
        param([string]$Label, [string]$Existing)

        while ($true) {
            $prompt = $Label

            if ($Existing) {
                $prompt += " [Enter to keep existing]"
            }

            $secure = Read-Host $prompt -AsSecureString
            $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)

            try {
                $value = [Runtime.InteropServices.Marshal]::PtrToStringBSTR(
                    $pointer
                ).Trim()
            }
            finally {
                [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer)
                $secure.Dispose()
            }

            if (-not $value -and $Existing) {
                return $Existing
            }

            if ($value -match '^[!-~]+$') {
                return $value
            }

            Write-Host "Enter a valid non-empty credential."
        }
    }

    Write-Host "`n=============================================="
    Write-Host "WAMBULABS - PHP DARAJA SANDBOX CONFIGURATION"
    Write-Host "=============================================="
    Write-Host "Use sandbox credentials only."
    Write-Host "Do not run this utility inside a transcript."

    $key = Read-Secret "Consumer Key" $existing.consumer_key

    $secret = Read-Secret "Consumer Secret" $existing.consumer_secret

    $passkey = Read-Secret "M-Pesa Express Passkey" $existing.passkey

    do {
        $shortcode = Read-Host "Sandbox shortcode [$($existing.shortcode)]"

        if (-not $shortcode) {
            $shortcode = $existing.shortcode
        }
    } while ($shortcode -notmatch '^[0-9]{5,7}$')

    $callback = Read-Host "PHP HTTPS callback origin [Enter to keep or configure later]"

    if (-not $callback) {
        $callback = $existing.callback_base
    }

    $values = [ordered]@{
        consumer_key = $key
        consumer_secret = $secret
        shortcode = $shortcode
        passkey = $passkey
        callback_base = ([string]$callback).TrimEnd("/")
    }

    $json = $values | ConvertTo-Json -Compress

    Write-Host "`nVerifying sandbox OAuth..."

    $previous = $ErrorActionPreference

    try {
        $ErrorActionPreference = "Continue"
        $json | & php.exe (Join-Path $PSScriptRoot "verify-oauth.php")
        $code = $LASTEXITCODE
    }
    finally {
        $ErrorActionPreference = $previous
    }

    if ($code -ne 0) {
        throw "Configuration not saved. Existing credentials preserved."
    }

    $temp = Join-Path $root (
        "config.local." + [guid]::NewGuid().ToString("N") + ".tmp"
    )

    try {
        [IO.File]::WriteAllText(
            $temp,
            ($values | ConvertTo-Json),
            (New-Object System.Text.UTF8Encoding($false))
        )

        if (Test-Path $local) {
            [IO.File]::Replace($temp, $local, [NullString]::Value)
        }
        else {
            [IO.File]::Move($temp, $local)
        }
    }
    finally {
        if (Test-Path $temp) {
            Remove-Item $temp -Force
        }
    }

    Write-Host "`nPrivate configuration: SAVED"
    Write-Host "OAuth credentials: VERIFIED"
    Write-Host "Access token: NOT DISPLAYED"
    Write-Host "Shortcode and passkey: PENDING STK TEST"

    if ($values.callback_base) {
        Write-Host "Callback origin: CONFIGURED"
    }
    else {
        Write-Host "Callback origin: PENDING"
    }

    Write-Host "Environment: SANDBOX"
    Write-Host "No STK Push was initiated."
}
