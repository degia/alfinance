<#
.SYNOPSIS
    Kembalikan file upload alfinance dari arsip backup-uploads.ps1.

.DESCRIPTION
    Isi volume `alfinance_storage_app` DIGANTI dengan isi arsip: file yang
    tidak ada di arsip ikut terhapus. Karena itu:
      1. Sebelum restore, isi volume saat ini disimpan dulu sebagai arsip
         `pre-restore-*.tar.gz` di folder yang sama dengan arsip sumber.
      2. Container app, queue dan scheduler dihentikan selama restore
         (situs down sebentar), lalu dinyalakan lagi.

    Wajib dijalankan dari folder repo (tempat docker-compose.yml).

.EXAMPLE
    .\scripts\restore-uploads.ps1 -Archive D:\Backups\alfinance\uploads\storage-app-20261215-020000.tar.gz
#>
[CmdletBinding(SupportsShouldProcess, ConfirmImpact = 'High')]
param(
    [Parameter(Mandatory)]
    [string]$Archive,

    [string]$Volume = 'alfinance_storage_app',

    [string]$Image = 'alfinance-app'
)

$ErrorActionPreference = 'Stop'

$Archive = (Resolve-Path $Archive).Path
$dir = Split-Path $Archive -Parent
$name = Split-Path $Archive -Leaf

if (-not $PSCmdlet.ShouldProcess($Volume, "Ganti seluruh isi dengan $name")) {
    exit 0
}

# Arsip harus terbaca utuh sebelum volume disentuh.
docker run --rm --entrypoint tar -v "${dir}:/backup:ro" $Image -tzf "/backup/$name" > $null
if ($LASTEXITCODE -ne 0) { throw "Arsip $name rusak, restore dibatalkan." }

$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$safety = "pre-restore-$stamp.tar.gz"

docker compose stop app queue scheduler
try {
    docker run --rm --entrypoint tar `
        -v "${Volume}:/data:ro" -v "${dir}:/backup" `
        $Image -czf "/backup/$safety" -C /data .
    if ($LASTEXITCODE -ne 0) { throw 'Gagal menyimpan isi volume saat ini, restore dibatalkan.' }
    Write-Output "Isi lama disimpan: $(Join-Path $dir $safety)"

    docker run --rm --entrypoint sh `
        -v "${Volume}:/data" -v "${dir}:/backup:ro" `
        $Image -c "find /data -mindepth 1 -delete && tar -xzf '/backup/$name' -C /data && chown -R www-data:www-data /data"
    if ($LASTEXITCODE -ne 0) { throw "Ekstrak gagal. Isi lama ada di $safety." }

    Write-Output "Restore selesai dari $name"
}
finally {
    docker compose start app queue scheduler
}
