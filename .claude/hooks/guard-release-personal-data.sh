#!/usr/bin/env bash
# PreToolUse(Bash): impedisce di imbarcare dati personali in un build pubblico.
# native:package crea sempre un build da distribuire, anche senza --build-type
# (default: release), ed embedda database/seed.sqlite nell'APK; il flusso
# documentato (docs/release-commands.txt) sposta via il seed prima del build.
# Se il seed e' ancora presente, blocca e ricorda.
# I build di sviluppo (native:run) lo usano di proposito e non sono bloccati.
set -euo pipefail

cmd=$(jq -r '.tool_input.command // empty')
# Un comando spezzato con \ a fine riga per bash e' uno solo: grep legge riga per riga.
cmd=${cmd//$'\\\n'/ }
seed="${CLAUDE_PROJECT_DIR:-.}/database/seed.sqlite"

if printf '%s' "$cmd" | grep -Eq 'artisan([[:space:]][^;&|]*)?[[:space:]]native:(package|build.*--release)' && [[ -f "$seed" ]]; then
  echo "BLOCCATO: build da distribuire con database/seed.sqlite ancora presente." >&2
  echo "Verrebbe pubblicata la libreria personale dentro l'APK." >&2
  echo "Sposta via il seed prima del build, con un comando separato, poi ripristinalo:" >&2
  echo "  mv database/seed.sqlite /tmp/seed-personale.sqlite" >&2
  echo "  <build release>" >&2
  echo "  mv /tmp/seed-personale.sqlite database/seed.sqlite" >&2
  exit 2
fi

exit 0
