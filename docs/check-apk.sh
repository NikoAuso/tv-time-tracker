#!/usr/bin/env bash
#
# Controlla che un APK da pubblicare non contenga dati personali o segreti e che
# giri in modalita' production, senza debug.
# Il bundle NativePHP copia tutta la root del progetto e ignora .gitignore.
#
# Uso:
#   ./docs/check-apk.sh ~/tvtimetracker-vX.Y.Z.apk
#
# Esce con 0 se l'APK e' pulito, 1 se trova qualcosa di vietato, 2 se non riesce
# a controllarlo: in entrambi i casi di errore l'APK non va pubblicato.
set -euo pipefail

fail() {
  echo "ERRORE: $1" >&2
  exit 2
}

[[ $# -eq 1 ]] || fail "uso: $0 <file.apk>"
[[ -f "$1" ]] || fail "file non trovato: $1"
command -v unzip >/dev/null || fail "serve il comando unzip"

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

unzip -p "$1" assets/laravel_bundle.zip >"$tmp/bundle.zip" 2>/dev/null \
  || fail "assets/laravel_bundle.zip non trovato: non sembra un APK di NativePHP"
unzip -Z1 "$tmp/bundle.zip" >"$tmp/files" || fail "bundle illeggibile"
grep -qx 'artisan' "$tmp/files" || fail "bundle incompleto: manca artisan"

# Percorsi vietati, a partire dalla root del progetto.
forbidden='^(docs|\.claude|\.git|credentials|nativephp|node_modules)/'
forbidden+='|^(\.mcp|auth)\.json$'
forbidden+='|\.(sqlite3?|db)(-wal|-shm|-journal)?$'
forbidden+='|\.(jks|keystore|p12|pfx)$'
forbidden+='|^\.env\.'
forbidden+='|^storage/(app|logs)/'

found=$(grep -Ei "$forbidden" "$tmp/files" | grep -Ev '^\.env\.example$|/$|/\.gitignore$' || true)

# Chiavi del .env che non devono avere un valore.
if grep -qx '\.env' "$tmp/files"; then
  unzip -p "$tmp/bundle.zip" .env >"$tmp/env" || fail ".env illeggibile"
  # Stampa solo i nomi: i valori non devono finire nel terminale o nei log.
  keys=$(grep -E '^(APP_KEY|APP_PREVIOUS_KEYS|TMDB_TOKEN|ANDROID_KEY[A-Z_]*|[A-Z0-9_]*(PASSWORD|SECRET))=' "$tmp/env" \
    | grep -Ev "^[A-Z0-9_]+=(null|\"\"|'')?[[:space:]]*$" | cut -d= -f1 || true)
  if [[ -n "$keys" ]]; then
    found+="${found:+$'\n'}$(printf '%s\n' "$keys" | sed 's/^/.env: /')"
  fi
  # Chiavi obbligatorie: se manca, ha un altro valore o e' ripetuta con valori
  # diversi, l'APK non si pubblica.
  for setting in APP_DEBUG=false APP_ENV=production; do
    values=$(grep -E "^[[:space:]]*(export[[:space:]]+)?${setting%%=*}[[:space:]]*=" "$tmp/env" || true)
    if [[ -z "$values" ]] || grep -Evq "^${setting%%=*}=[\"']?${setting#*=}[\"']?[[:space:]]*$" <<<"$values"; then
      found+="${found:+$'\n'}.env: serve $setting"
    fi
  done
else
  found+="${found:+$'\n'}.env: manca"
fi

if [[ -n "$found" ]]; then
  echo "NON PUBBLICARE: l'APK contiene file o valori vietati:" >&2
  printf '%s\n' "$found" | sed 's/^/  - /' >&2
  exit 1
fi

echo "OK: $(wc -l <"$tmp/files") file controllati, nessun dato personale o segreto, modalita' production."
