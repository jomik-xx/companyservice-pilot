# Prompt Registry

Active prompt source (runtime verified): `/var/www/html/modules/custom/myshop_pipeline/src/Commands/MyShopPipelineCommands.php` in container `t24-hub-php`
Host mirror path used for quick local inspection: `/opt/drupal/web/modules/custom/myshop_pipeline/src/Commands/MyShopPipelineCommands.php` (may differ from live container file)
Verification anchor (active prompt assembly in code):
- `generateReadyNow()` at line `1954`
- system prompt assignment `$system` at line `2037`
- user prompt base `$userBase` at line `2041`
- remediation block (`$try > 1`) near line `2098`
- circuit-breaker warning path near line `1982`

## Dateien

- `prompts/fo_generate.txt`
  - Zweck: Primärer FO-Generate-Prompt (fairsonline.org), publishbarer Artikel-Output mit Dateline + H1/H5 + Struktur/Wordcount-Regeln.
  - Verwendet von: `myshop:generate-ready-now` in `generateReadyNow()` für Bundle `ready_article_fo`.

- `prompts/no_generate.txt`
  - Zweck: Primärer NO-Generate-Prompt (newsonline24.com), publishbarer Artikel-Output mit Dateline + H1/H5 + Struktur/Wordcount-Regeln.
  - Verwendet von: `myshop:generate-ready-now` in `generateReadyNow()` für Bundle `ready_article_no`.

- `prompts/tone_remediation.txt`
  - Zweck: Retry-Prompt für Quality/Tone-Remediation (Repetition/Filler/Style), inklusive finalem JSON-Only-Kontrakt.
  - Verwendet von: `myshop:generate-ready-now` in `generateReadyNow()` bei `retryReason=quality`.

- `prompts/finish_rules.txt`
  - Zweck: Retry-Prompt für Validator-/Finish-Repair (Dateline-first, Artikel-Style, Struktur/CTA-Bereinigung; optionaler Transport-Envelope).
  - Verwendet von: `myshop:generate-ready-now` in `generateReadyNow()` bei `retryReason=validator`.

Hinweis: Die Registry ist bewusst als Klartext gehalten und enthält keine Secrets.
Hinweis: PR1b richtet die Texte auf publishbaren Artikel-Output aus; strukturierte Felder gelten nur als Transport-Envelope.
