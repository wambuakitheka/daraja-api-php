# Minimal dotenv reader/writer. No variable interpolation or evaluation.
function Read-DarajaEnv {
    param([Parameter(Mandatory=$true)][string]$Path)
    $values = [ordered]@{}
    foreach ($raw in [IO.File]::ReadAllLines($Path)) {
        $line = $raw.Trim().TrimStart([char]0xFEFF)
        if (-not $line -or $line.StartsWith("#")) { continue }
        if ($line -cnotmatch '^([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$') {
            throw "Invalid .env syntax."
        }
        $name = $Matches[1]
        $value = $Matches[2].Trim()
        if ($values.Contains($name)) { throw "Duplicate .env variable." }
        if ($value.StartsWith('"')) {
            try {
                $parsed = (ConvertFrom-Json -InputObject ('{"value":' + $value + '}')).value
                if ($null -ne $parsed -and $parsed -isnot [string]) {
                    throw "Invalid quoted value."
                }
                $value = [string]$parsed
            }
            catch { throw "Invalid double-quoted .env value." }
        }
        elseif ($value.StartsWith("'")) {
            if ($value.Length -lt 2 -or -not $value.EndsWith("'")) {
                throw "Invalid single-quoted .env value."
            }
            $value = $value.Substring(1, $value.Length - 2)
        }
        else { $value = ($value -replace '\s+#.*$', '').Trim() }
        $values[$name] = $value
    }
    return $values
}

function Get-DarajaConfig {
    param($Values)
    $shortcode = [string]$Values["DARAJA_SHORTCODE"]
    if (-not $shortcode) { $shortcode = "174379" }

    return [ordered]@{
        consumer_key = [string]$Values["DARAJA_CONSUMER_KEY"]
        consumer_secret = [string]$Values["DARAJA_CONSUMER_SECRET"]
        shortcode = $shortcode
        passkey = [string]$Values["DARAJA_PASSKEY"]
        callback_base = [string]$Values["DARAJA_CALLBACK_BASE_URL"]
    }
}

function Set-DarajaConfig {
    param($Values, $Config)
    $Values["DARAJA_CONSUMER_KEY"] = [string]$Config.consumer_key
    $Values["DARAJA_CONSUMER_SECRET"] = [string]$Config.consumer_secret
    $Values["DARAJA_SHORTCODE"] = [string]$Config.shortcode
    $Values["DARAJA_PASSKEY"] = [string]$Config.passkey
    $Values["DARAJA_CALLBACK_BASE_URL"] = [string]$Config.callback_base
}

function Write-DarajaEnv {
    param([string]$Path, $Values, [switch]$NewOnly)
    $lines = @(
        "# Private local sandbox configuration. Never commit this file."
        "# Double-quoted values use JSON string escaping; no interpolation."
    )
    foreach ($key in $Values.Keys) {
        if ($key -cnotmatch '^[A-Za-z_][A-Za-z0-9_]*$') {
            throw "Invalid environment variable name."
        }
        $quoted = ConvertTo-Json -InputObject ([string]$Values[$key]) -Compress
        $lines += "$key=$quoted"
    }
    $temp = Join-Path ([IO.Path]::GetDirectoryName($Path)) (
        ".env." + [guid]::NewGuid().ToString("N") + ".tmp"
    )
    try {
        [IO.File]::WriteAllText(
            $temp, (($lines -join "`n") + "`n"),
            (New-Object System.Text.UTF8Encoding($false))
        )
        if (Test-Path -LiteralPath $Path) {
            if ($NewOnly) { throw "Local .env already exists." }
            [IO.File]::Replace($temp, $Path, [NullString]::Value)
        }
        else { [IO.File]::Move($temp, $Path) }
    }
    finally { if (Test-Path -LiteralPath $temp) { Remove-Item -LiteralPath $temp -Force } }
}
