# Guarda o endereco do monitor da copia no computador (terceira verificacao do Healthchecks.io).
# Rode voce mesmo, em uma janela do PowerShell. O endereco nao aparece na tela nem fica no historico.
[CmdletBinding()]
param([string]$Base = 'D:\Backups\ViaObras')
$ErrorActionPreference = 'Stop'

$config = Join-Path $Base 'config'
New-Item -ItemType Directory -Force -Path $config | Out-Null
$segura = Read-Host -AsSecureString 'Endereco do monitor "copia no computador"'
$url = (New-Object Net.NetworkCredential('', $segura)).Password.Trim()
if ($url -notmatch '^https://') { throw 'O endereco precisa comecar com https://' }
Set-Content -LiteralPath (Join-Path $config 'monitor.txt') -Value $url -Encoding ascii
Write-Host 'Monitor guardado. A proxima copia diaria avisa que terminou bem.'
