<#
.SYNOPSIS
    Backup file upload alfinance (volume Docker `alfinance_storage_app`).

.DESCRIPTION
    Volume berisi seluruh storage/app Laravel:
      - private/  lampiran transaksi (disk `local`)
      - public/   file publik
      - backups/  hasil fitur backup di dalam aplikasi
      - exports/  hasil ekspor (bisa dibuat ulang, tapi kecil, ikut saja)

    Volume di-mount read-only ke container sementara dari image
    `alfinance-app` (sudah ada di server, tidak perlu menarik image lain),
    lalu di-tar.gz ke folder tujuan. Arsip diuji setelah dibuat, arsip
    lama dihapus sesuai -KeepDays, dan semua langkah dicatat ke backup.log.

    Exit code 0 = sukses, 1 = gagal (dipakai Task Scheduler).

    Database TIDAK ikut: database ada di TiDB Cloud dan punya backup sendiri.

.EXAMPLE
    .\scripts\backup-uploads.ps1

.EXAMPLE
    # Simpan juga salinan ke share jaringan / disk lain (disarankan).
    .\scripts\backup-uploads.ps1 -CopyTo "\\nas01\backup\alfinance"
#>
[CmdletBinding()]
param(
    # Folder tujuan arsip di server ini.
    [string]$Destination = 'D:\Backups\alfinance\uploads',

    # Arsip yang lebih tua dari ini (hari) dihapus. 0 = jangan hapus.
    [int]$KeepDays = 30,

    # Opsional: folder kedua (share jaringan / disk lain) untuk salinan.
    [string]$CopyTo = '',

    [string]$Volume = 'alfinance_storage_app',

    [string]$Image = 'alfinance-app'
)

$ErrorActionPreference = 'Stop'

New-Item -ItemType Directory -Force -Path $Destination | Out-Null
$logFile = Join-Path $Destination 'backup.log'

function Write-BackupLog([string]$Message) {
    $line = '{0}  {1}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Message
    Write-Output $line
    Add-Content -Path $logFile -Value $line -Encoding utf8
}

try {
    $stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
    $name = "storage-app-$stamp.tar.gz"
    $archive = Join-Path $Destination $name

    Write-BackupLog "Mulai backup volume $Volume -> $archive"

    docker volume inspect $Volume *> $null
    if ($LASTEXITCODE -ne 0) {
        throw "Volume $Volume tidak ditemukan. Apakah Docker sudah berjalan?"
    }

    # Volume read-only: backup tidak mungkin mengubah file upload.
    docker run --rm `
        --entrypoint tar `
        -v "${Volume}:/data:ro" `
        -v "${Destination}:/backup" `
        $Image -czf "/backup/$name" -C /data .
    if ($LASTEXITCODE -ne 0) {
        throw "tar gagal (exit $LASTEXITCODE)."
    }

    # Pastikan arsipnya bisa dibaca utuh sebelum dianggap sukses.
    $count = docker run --rm --entrypoint sh `
        -v "${Destination}:/backup:ro" `
        $Image -c "tar -tzf '/backup/$name' | grep -vc '/`$'"
    if ($LASTEXITCODE -ne 0) {
        throw "Arsip $name rusak: gagal dibaca ulang."
    }

    $sizeKb = [math]::Round((Get-Item $archive).Length / 1KB, 1)
    Write-BackupLog "OK: $name ($sizeKb KB, $($count.Trim()) file)"

    if ($CopyTo) {
        New-Item -ItemType Directory -Force -Path $CopyTo | Out-Null
        Copy-Item -Path $archive -Destination $CopyTo -Force
        Write-BackupLog "Disalin ke $CopyTo"
    }

    if ($KeepDays -gt 0) {
        $limit = (Get-Date).AddDays(-$KeepDays)
        foreach ($dir in @($Destination, $CopyTo) | Where-Object { $_ }) {
            Get-ChildItem -Path $dir -Filter 'storage-app-*.tar.gz' -File |
                Where-Object { $_.LastWriteTime -lt $limit } |
                ForEach-Object {
                    Remove-Item $_.FullName -Force
                    Write-BackupLog "Hapus arsip lama: $($_.FullName)"
                }
        }
    }

    exit 0
}
catch {
    Write-BackupLog "GAGAL: $($_.Exception.Message)"
    exit 1
}
