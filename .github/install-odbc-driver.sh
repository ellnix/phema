#!/usr/bin/env bash
# Installs Microsoft's ODBC driver on an Ubuntu runner: setup-php installs the
# pdo_sqlsrv extension, but not the driver it connects with.
set -euo pipefail
# Microsoft's server now and then answers "429 Too Many Requests", which apt does not
# retry, whatever Acquire::Retries says. The downloads share the pauses, 4.5 minutes in all.
pauses=(10 20 40 80 120)
retry() {
  until "$@"; do
    ((${#pauses[@]})) || return 1
    echo "Trying again in ${pauses[0]} s."
    sleep "${pauses[0]}"
    pauses=("${pauses[@]:1}")
  done
}
. /etc/os-release
repository="packages.microsoft.com/ubuntu/$VERSION_ID/prod"
# A second entry for it, signed by another keyring, makes apt refuse both.
if ! grep -rqsE "^(deb |URIs:).*$repository" /etc/apt/sources.list /etc/apt/sources.list.d; then
  keys="$(mktemp -d)"
  # Microsoft signs the repository for 24.04 with the first key, for 26.04 with the second.
  for key in microsoft microsoft-2025; do
    retry curl -fsSL -o "$keys/$key.asc" "https://packages.microsoft.com/keys/$key.asc"
    gpg --dearmor < "$keys/$key.asc" > "$keys/$key.gpg"
  done
  cat "$keys"/*.gpg | sudo tee /usr/share/keyrings/phema-microsoft.gpg > /dev/null
  echo "deb [arch=$(dpkg --print-architecture) signed-by=/usr/share/keyrings/phema-microsoft.gpg] https://$repository $VERSION_CODENAME main" \
    | sudo tee /etc/apt/sources.list.d/phema-microsoft.list > /dev/null
fi
# Without this a failed download is only a warning.
retry sudo apt-get update -o APT::Update::Error-Mode=any
# Fetched on its own, so that only the download is tried again, not the installation.
retry sudo apt-get install -y --no-install-recommends --download-only msodbcsql18
sudo ACCEPT_EULA=Y apt-get install -y --no-install-recommends msodbcsql18
odbcinst -q -d -n 'ODBC Driver 18 for SQL Server'
