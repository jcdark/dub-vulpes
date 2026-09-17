# Encerra sobras do Dub Volpes / fishDub antes da instalacao (chamado pelo
# customInit do installer.nsh). Mata os processos no contexto comum e, so se
# sobrar algo inalcançavel (ex.: php.exe elevado orfao de uma execucao como
# admin), repete a limpeza elevado — o Windows mostra UM prompt de UAC.
# Depois remove a pasta do legado fishDub 0.1.0 e os atalhos antigos.
#
# Uso: powershell -NoProfile -ExecutionPolicy Bypass -File kill-app.ps1 `
#        -InstallDir "<INSTDIR>" [-LegacyDir "<...>\Programs\fishdub"]

param(
    [Parameter(Mandatory = $true)][string]$InstallDir,
    [string]$LegacyDir = ''
)

function Get-Leftovers {
    Get-Process -ErrorAction SilentlyContinue | Where-Object {
        ($_.Name -eq 'dub-volpes') -or
        ($_.Name -eq 'fishdub') -or
        ($_.Name -eq 'php' -and (
            (-not $_.Path) -or
            ($_.Path -and $_.Path.StartsWith($InstallDir, [System.StringComparison]::CurrentCultureIgnoreCase)) -or
            ($LegacyDir -and $_.Path -and $_.Path.StartsWith($LegacyDir, [System.StringComparison]::CurrentCultureIgnoreCase))
        ))
    }
}

function Remove-LegacyFiles {
    # Pasta + atalhos do fishDub 0.1.0 (mesmo app com nome antigo)
    try {
        if ($LegacyDir -and (Test-Path -LiteralPath $LegacyDir)) {
            Remove-Item -LiteralPath $LegacyDir -Recurse -Force -ErrorAction SilentlyContinue
        }
        $lnks = @(
            (Join-Path ([Environment]::GetFolderPath('Desktop')) 'fishDub.lnk'),
            (Join-Path ([Environment]::GetFolderPath('CommonDesktopDirectory')) 'fishDub.lnk'),
            (Join-Path ([Environment]::GetFolderPath('StartMenu')) 'fishDub.lnk'),
            (Join-Path ([Environment]::GetFolderPath('CommonStartMenu')) 'fishDub.lnk')
        )
        foreach ($lnk in $lnks) {
            if ($lnk -and (Test-Path -LiteralPath $lnk)) {
                Remove-Item -LiteralPath $lnk -Force -ErrorAction SilentlyContinue
            }
        }
    } catch { }
}

$leftovers = Get-Leftovers
if ($leftovers) {
    $leftovers | Stop-Process -Force -ErrorAction SilentlyContinue
    Start-Sleep -Milliseconds 800

    $stillAlive = Get-Leftovers
    if ($stillAlive) {
        # Sobrou processo que o contexto comum nao alcanca (elevado): repete a
        # limpeza como admin — o Windows mostra UM prompt de UAC. Se o usuario
        # recusar, seguimos e o instalador mostra o dialogo padrao dele.
        $self = $MyInvocation.MyCommand.Definition
        try {
            Start-Process -FilePath 'powershell.exe' -Verb RunAs -Wait -WindowStyle Hidden -ErrorAction Stop -ArgumentList @(
                '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', "`"$self`"",
                '-InstallDir', "`"$InstallDir`"", '-LegacyDir', "`"$LegacyDir`""
            )
        } catch {
            # UAC recusado ou indisponivel: nada mais a fazer aqui
            exit 0
        }
        Start-Sleep -Milliseconds 500
    }
}

Remove-LegacyFiles
exit 0
