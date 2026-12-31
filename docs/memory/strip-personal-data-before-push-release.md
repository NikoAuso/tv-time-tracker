---
name: strip-personal-data-before-push-release
description: "Prima di ogni push su GitHub o release/build distribuibile dell'app, togliere e oscurare i dati personali, poi ripristinarli in locale"
metadata: 
  node_type: memory
  type: feedback
  originSessionId: 3058a70b-1b85-4d9d-aeaa-56f870269519
  modified: 2026-10-11T15:57:18.876Z
---

Ogni push su GitHub o release/build distribuibile dell'app NON deve contenere i dati personali dell'utente: la libreria TV Time reale, il token TMDB, l'email.

**Why:** il repo è pubblico e gli APK sono distribuiti a terzi. `database/database.sqlite` e `database/seed.sqlite` contengono la libreria personale; il token TMDB è una credenziale. Ciò che viene pubblicato resta nella cronologia git o dentro l'APK, da cui si estrae facilmente.

**How to apply:**
- **Push GitHub:** verificare che `database/*.sqlite` restino gitignored (mai `git add` forzato) e che nessun asset committato mostri token/email in chiaro: negli screenshot, compresi quelli della guida in `public/img/tmdb/`, oscurare le zone prima del commit.
- **Release/build APK pubblico:** spostare via `database/seed.sqlite` prima di `native:package android` (la migration `seed_library_from_bundle` fa `is_file($seed)` → assente = no-op → app vuota), poi **ripristinare il file** in locale per i build personali. `TMDB_TOKEN` è già escluso dai build via `cleanup_env_keys`.

- **Il bundle Android copia tutta la root del progetto e ignora `.gitignore`.** Per questo `docs` (che in locale contiene anche `docs/Dati TV Time/`), `.claude` e `.mcp.json` sono in `cleanup_exclude_files` di `config/nativephp.php` (test: `NativeBundleTest`): ogni nuovo file personale o locale va aggiunto lì. `database/seed.sqlite` non è in quell'elenco, perché serve ai build personali: va spostato a mano come sopra. Prima di pubblicare un APK, lanciare sempre `./docs/check-apk.sh <apk>`: se non risponde OK, non pubblicare.

Il flusso "build pubblico → poi riporta i dati in locale" è la norma. Vedi [[seed-sqlite-workflow]] e [[native-run-tty-workaround]].
