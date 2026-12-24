# Builds the Shrine Blessings mod: checks the server half with chim's "pack" in WSL, then copies the mod into an MO2 mod folder.
# Usage: .\build.ps1 -ModFolder "<MO2 folder>\mods\Shrine Blessings" [-Distro DwemerAI4Skyrim3] [-Chim /opt/chim]
#          [-Compile -CompilerPath "<Skyrim>\Papyrus Compiler\PapyrusCompiler.exe" -ImportDirs "<CHIM_API.psc folder>;<Skyrim>\Data\Source\Scripts"]
#          [-Zip "shrine-blessings.zip"]
# -Compile compiles Scripts\Source\*.psc into Scripts\ with the Creation Kit's PapyrusCompiler. -ImportDirs lists the
# folders that hold CHIM_API.psc, the Skyrim and SKSE script sources and TESV_Papyrus_Flags.flg. Without -Compile, the
# .pex files already in Scripts\ are copied. -Zip writes a release zip of the built mod folder (Data-relative layout for
# MO2 and Vortex).
param(
    [Parameter(Mandatory = $true)][string]$ModFolder,
    [string]$Distro = 'DwemerAI4Skyrim3',
    [string]$Chim = '/opt/chim',
    [switch]$Compile,
    [string]$CompilerPath = '',
    [string]$ImportDirs = '',
    [string]$Zip = ''
)
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$server = Join-Path $root 'CHIM/Plugins/shrine-blessings'

# pack reads the folder the way the game will, checks every PHP file with php -l and prints its folder hash; a problem stops the build.
$wslPath = (& wsl.exe -d $Distro -- wslpath -a ($server -replace '\\', '/')).Trim()
& wsl.exe -d $Distro -- php "$Chim/bin/plugins.php" pack $wslPath
if ($LASTEXITCODE -ne 0) { throw "pack refused CHIM/Plugins/shrine-blessings" }

if ($Compile) {
    if ($CompilerPath -eq '' -or -not (Test-Path -LiteralPath $CompilerPath)) { throw '-Compile needs -CompilerPath, the path of PapyrusCompiler.exe' }
    $outDir = Join-Path $root 'Scripts'
    $imports = (@((Join-Path $root 'Scripts\Source')) + ($ImportDirs -split ';' | Where-Object { $_ -ne '' })) -join ';'
    foreach ($psc in Get-ChildItem -Path (Join-Path $root 'Scripts\Source') -Filter *.psc -File -ErrorAction SilentlyContinue) {
        & $CompilerPath $psc.FullName '-f=TESV_Papyrus_Flags.flg' "-i=$imports" "-o=$outDir"
        if ($LASTEXITCODE -ne 0) { throw "PapyrusCompiler failed on $($psc.Name)" }
    }
}

$target = Join-Path $ModFolder 'CHIM/Plugins/shrine-blessings'
if (Test-Path $target) { Remove-Item -LiteralPath $target -Recurse -Force }
New-Item -ItemType Directory -Force -Path $target | Out-Null
Copy-Item -Path (Join-Path $server '*') -Destination $target -Recurse -Force
foreach ($pex in Get-ChildItem -Path (Join-Path $root 'Scripts') -Filter *.pex -File -ErrorAction SilentlyContinue) {
    New-Item -ItemType Directory -Force -Path (Join-Path $ModFolder 'Scripts') | Out-Null
    Copy-Item -LiteralPath $pex.FullName -Destination (Join-Path $ModFolder 'Scripts') -Force
}
Get-ChildItem -Path $root -Filter *.esp -File | Copy-Item -Destination $ModFolder -Force
"Copied to $ModFolder"

if ($Zip -ne '') {
    # MO2's own meta.ini is not part of the mod.
    Compress-Archive -Path (Get-ChildItem -LiteralPath $ModFolder | Where-Object Name -ne 'meta.ini').FullName -DestinationPath $Zip -Force
    "Zipped to $Zip"
}
