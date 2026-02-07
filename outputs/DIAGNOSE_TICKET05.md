# DIAGNOSE — Ticket 05 (Domain-Mix & Missing Images)

- Generated: 2026-02-07 04:23:30 UTC
- Quelle: `evidence/` (nur Fakten)

## Evidence Dateien (gefunden)

### Compose
- `evidence/fo.compose.yml`
- `evidence/myshop7.compose.yml`
- `evidence/no.compose.yml`
- `evidence/traefik.compose.yml`

### Nginx
- `evidence/fo.nginx.conf`
- `evidence/myshop7.nginx.conf`
- `evidence/no.nginx.conf`

## 1) Domain-Mix — Fakten/Indikatoren
- NICHT GEFUNDEN (keine Traefik rule/host Labels gefunden; kein default_server Hinweis)

## 2) Missing Images / Image Styles — Fakten/Indikatoren
- `fo.nginx.conf`: server_name=['_'], listen=['80'], files_ref=JA, styles_ref=JA, php_location=JA
- `myshop7.nginx.conf`: server_name=['_'], listen=['80'], files_ref=JA, styles_ref=JA, php_location=JA
- `no.nginx.conf`: server_name=['_'], listen=['80'], files_ref=JA, styles_ref=JA, php_location=JA

### Volume/Mount Hinweise (read-only)
- `fo.compose.yml` service `web` read-only mounts: ['/var/www/clients/client1/web4/web:/var/www/html:ro', '/var/www/clients/client1/web4:/var/www/clients/client1/web4:ro', './nginx.conf:/etc/nginx/conf.d/default.conf:ro']
- `myshop7.compose.yml` service `php` read-only mounts: ['/opt/drupal-stacks/myshop7/php-conf/zz-uploads.ini:/usr/local/etc/php/conf.d/zz-uploads.ini:ro']
- `myshop7.compose.yml` service `web` read-only mounts: ['/var/www/myshop7.com/web:/var/www/html:ro', '/opt/drupal-stacks/myshop7/nginx-conf/default.conf:/etc/nginx/conf.d/default.conf:ro', '/opt/drupal-stacks/myshop7/nginx-conf/zz-upload.conf:/etc/nginx/conf.d/zz-upload.conf:ro']
- `no.compose.yml` service `web` read-only mounts: ['/var/www/clients/client1/web1/web:/var/www/html:ro', './nginx.conf:/etc/nginx/conf.d/default.conf:ro']
- `traefik.compose.yml` service `traefik` read-only mounts: ['./dynamic:/etc/traefik/dynamic:ro']

## 3) Next Evidence Needed (falls noch unklar)
- Traefik dynamic config (falls Router nicht über Labels kommt): z.B. `dynamic/*.yml` oder mounted config files.
- Falls Domain-Mix weiter passiert: `docker inspect` der Traefik Container Labels (später, wenn wir dürfen).
- Für Images: Drupal `sites/default/files` Pfad + Permissions (später).
