# Prompt Registry

Source file for extraction: `/root/t24_active_MyShopPipelineCommands.php`

## Dateien

- `prompts/fo_generate.txt`
  - Zweck: Primärer FO-Generate-Prompt (fairsonline.org), JSON-Vertrag + Dateline + Struktur/Wordcount-Regeln.
  - Verwendet von: `myshop:generate-ready-now` in `generateReadyNow()` für Bundle `ready_article_fo`.

- `prompts/no_generate.txt`
  - Zweck: Primärer NO-Generate-Prompt (newsonline24.com), JSON-Vertrag + Dateline + Struktur/Wordcount-Regeln.
  - Verwendet von: `myshop:generate-ready-now` in `generateReadyNow()` für Bundle `ready_article_no`.

- `prompts/tone_remediation.txt`
  - Zweck: Retry-Prompt für Quality/Tone-Remediation (Repetition/Filler/Style), inklusive finalem JSON-Only-Kontrakt.
  - Verwendet von: `myshop:generate-ready-now` in `generateReadyNow()` bei `retryReason=quality`.

- `prompts/finish_rules.txt`
  - Zweck: Retry-Prompt für Validator-/Finish-Repair (Dateline-first, JSON-only, Struktur/CTA-Bereinigung).
  - Verwendet von: `myshop:generate-ready-now` in `generateReadyNow()` bei `retryReason=validator`.

Hinweis: Die Registry ist bewusst als Klartext gehalten und enthält keine Secrets.
