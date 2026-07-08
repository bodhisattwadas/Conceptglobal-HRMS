param(
    [switch]$SkipInstaller
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$ProjectRoot = Split-Path -Parent $PSScriptRoot
Push-Location $ProjectRoot
try {
    python -m PyInstaller packaging/pyinstaller.spec --clean --noconfirm

    if ($SkipInstaller) {
        Write-Host "PyInstaller build complete: dist\TimesheetDesktop.exe"
        exit 0
    }

    $iscc = Get-Command ISCC.exe -ErrorAction SilentlyContinue
    if (-not $iscc) {
        $candidates = @(
            "${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe",
            "$env:ProgramFiles\Inno Setup 6\ISCC.exe"
        )
        $isccPath = $candidates | Where-Object { Test-Path $_ } | Select-Object -First 1
    } else {
        $isccPath = $iscc.Source
    }

    if (-not $isccPath) {
        throw "Inno Setup 6 compiler was not found. Install Inno Setup 6, then rerun this script to create dist\installer\TimesheetDesktop-Setup.exe."
    }

    & $isccPath packaging\windows-installer.iss
    Write-Host "Installer build complete: dist\installer\TimesheetDesktop-Setup.exe"
} finally {
    Pop-Location
}

