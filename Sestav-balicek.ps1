$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.IO.Compression.FileSystem

$source = Join-Path $PSScriptRoot 'zdroj'
$manifestFile = Join-Path $source 'pkg_seaichat.xml'
[xml] $manifest = Get-Content -LiteralPath $manifestFile -Raw
$version = [string] $manifest.extension.version
if ($version -notmatch '^\d+(?:\.\d+){2,3}$') {
    throw 'Neplatná verze v manifestu balíčku.'
}

$name = 'pkg_seaichat_local_v' + $version.Replace('.', '_') + '.zip'
$destination = Join-Path $PSScriptRoot $name
$temporary = Join-Path $PSScriptRoot ('.' + [guid]::NewGuid().ToString('N') + '.zip')
$compression = [IO.Compression.CompressionLevel]::Optimal

try {
    $package = [IO.Compression.ZipFile]::Open($temporary, [IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($fileName in @('pkg_seaichat.xml', 'script.php', 'ZMENY.txt')) {
            $file = Join-Path $source $fileName
            [IO.Compression.ZipFileExtensions]::CreateEntryFromFile($package, $file, $fileName, $compression) | Out-Null
        }

        foreach ($item in $manifest.extension.files.file) {
            $archiveName = $item.InnerText
            if ($archiveName -notmatch '^[a-z0-9_]+\.zip$') {
                throw ('Neplatná položka manifestu: ' + $archiveName)
            }
            $directory = Join-Path $source ([IO.Path]::GetFileNameWithoutExtension($archiveName))
            $inputFiles = Get-ChildItem -LiteralPath $directory -Recurse -File | Sort-Object FullName
            if (!$inputFiles) {
                throw ('Chybí zdrojové soubory: ' + $archiveName)
            }

            $data = [IO.MemoryStream]::new()
            try {
                $subpackage = [IO.Compression.ZipArchive]::new($data, [IO.Compression.ZipArchiveMode]::Create, $true)
                try {
                    foreach ($file in $inputFiles) {
                        $path = [IO.Path]::GetRelativePath($directory, $file.FullName).Replace('\', '/')
                        [IO.Compression.ZipFileExtensions]::CreateEntryFromFile($subpackage, $file.FullName, $path, $compression) | Out-Null
                    }
                } finally {
                    $subpackage.Dispose()
                }

                $data.Position = 0
                $stream = $package.CreateEntry($archiveName, $compression).Open()
                try {
                    $data.CopyTo($stream)
                } finally {
                    $stream.Dispose()
                }
            } finally {
                $data.Dispose()
            }
        }
    } finally {
        $package.Dispose()
    }

    [IO.File]::Move($temporary, $destination, $true)
} finally {
    if (Test-Path -LiteralPath $temporary) {
        Remove-Item -LiteralPath $temporary
    }
}

Get-Item -LiteralPath $destination
