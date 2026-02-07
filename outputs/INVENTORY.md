# INVENTORY

- Generated: 2026-02-07 04:09:04 UTC
- Source: `/root/projects/drupal11/evidence` (nur Fakten aus YAML)

## Datei: fo.compose.yml
Pfad: `/root/projects/drupal11/evidence/fo.compose.yml`

- version: `NICHT GEFUNDEN`
- services: `vorhanden`
- networks (top-level): `NICHT GEFUNDEN`
- volumes (top-level): `vorhanden`

### Services
#### Service: `db`
- image: `mariadb:11.4`
- container_name: `fo-db`
- restart: `unless-stopped`
- depends_on: NICHT GEFUNDEN
- ports: NICHT GEFUNDEN
- volumes: ['fo_db:/var/lib/mysql']
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): ['MARIADB_DATABASE', 'MARIADB_PASSWORD', 'MARIADB_ROOT_PASSWORD', 'MARIADB_USER']
- healthcheck: {'test': ['CMD', 'healthcheck.sh', '--connect', '--innodb_initialized'], 'interval': '10s', 'timeout': '5s', 'retries': 20}

#### Service: `php`
- image: `drupal:11-php8.3-fpm`
- container_name: `fo-php`
- restart: `unless-stopped`
- depends_on: ['db']
- ports: NICHT GEFUNDEN
- volumes: ['/var/www/clients/client1/web4/web:/var/www/html:rw', '/var/www/clients/client1/web4:/var/www/clients/client1/web4:rw']
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): NICHT GEFUNDEN
- healthcheck: NICHT GEFUNDEN

#### Service: `web`
- image: `nginx:1.27`
- container_name: `fo-nginx`
- restart: `unless-stopped`
- depends_on: ['php']
- ports: ['127.0.0.1:8084:80']
- volumes: ['/var/www/clients/client1/web4/web:/var/www/html:ro', '/var/www/clients/client1/web4:/var/www/clients/client1/web4:ro', './nginx.conf:/etc/nginx/conf.d/default.conf:ro']
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): NICHT GEFUNDEN
- healthcheck: NICHT GEFUNDEN

---

## Datei: myshop7.compose.yml
Pfad: `/root/projects/drupal11/evidence/myshop7.compose.yml`

- version: `NICHT GEFUNDEN`
- services: `vorhanden`
- networks (top-level): `NICHT GEFUNDEN`
- volumes (top-level): `vorhanden`

### Services
#### Service: `db`
- image: `mariadb:11.4`
- container_name: `myshop7-db`
- restart: `unless-stopped`
- depends_on: NICHT GEFUNDEN
- ports: NICHT GEFUNDEN
- volumes: ['db_data:/var/lib/mysql']
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): ['MARIADB_DATABASE', 'MARIADB_PASSWORD', 'MARIADB_ROOT_PASSWORD', 'MARIADB_USER']
- healthcheck: {'test': ['CMD', 'mariadb-admin', 'ping', '-h', '127.0.0.1'], 'interval': '10s', 'timeout': '3s', 'retries': 20}

#### Service: `php`
- image: `drupal:11-php8.3-fpm`
- container_name: `myshop7-php`
- restart: `unless-stopped`
- depends_on: ['db']
- ports: NICHT GEFUNDEN
- volumes: ['/var/www/myshop7.com/web:/var/www/html', '/opt/drupal-stacks/myshop7/php-conf/zz-uploads.ini:/usr/local/etc/php/conf.d/zz-uploads.ini:ro']
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): NICHT GEFUNDEN
- healthcheck: NICHT GEFUNDEN

#### Service: `web`
- image: `nginx:latest`
- container_name: `myshop7-nginx`
- restart: `unless-stopped`
- depends_on: ['php']
- ports: ['127.0.0.1:8085:80']
- volumes: ['/var/www/myshop7.com/web:/var/www/html:ro', '/opt/drupal-stacks/myshop7/nginx-conf/default.conf:/etc/nginx/conf.d/default.conf:ro', '/opt/drupal-stacks/myshop7/nginx-conf/zz-upload.conf:/etc/nginx/conf.d/zz-upload.conf:ro']
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): NICHT GEFUNDEN
- healthcheck: NICHT GEFUNDEN

---

## Datei: myshop7.override.yml
Pfad: `/root/projects/drupal11/evidence/myshop7.override.yml`

- version: `NICHT GEFUNDEN`
- services: `vorhanden`
- networks (top-level): `NICHT GEFUNDEN`
- volumes (top-level): `NICHT GEFUNDEN`

### Services
#### Service: `php`
- image: `NICHT GEFUNDEN`
- container_name: `NICHT GEFUNDEN`
- restart: `NICHT GEFUNDEN`
- depends_on: NICHT GEFUNDEN
- ports: NICHT GEFUNDEN
- volumes: NICHT GEFUNDEN
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): NICHT GEFUNDEN
- healthcheck: NICHT GEFUNDEN

---

## Datei: no.compose.yml
Pfad: `/root/projects/drupal11/evidence/no.compose.yml`

- version: `NICHT GEFUNDEN`
- services: `vorhanden`
- networks (top-level): `NICHT GEFUNDEN`
- volumes (top-level): `vorhanden`

### Services
#### Service: `db`
- image: `mariadb:11.4`
- container_name: `no-db`
- restart: `unless-stopped`
- depends_on: NICHT GEFUNDEN
- ports: ['127.0.0.1:3307:3306']
- volumes: ['no_db:/var/lib/mysql']
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): ['MARIADB_DATABASE', 'MARIADB_PASSWORD', 'MARIADB_ROOT_PASSWORD', 'MARIADB_USER']
- healthcheck: {'test': ['CMD', 'healthcheck.sh', '--connect', '--innodb_initialized'], 'interval': '10s', 'timeout': '5s', 'retries': 20}

#### Service: `php`
- image: `drupal:11-php8.3-fpm`
- container_name: `no-php`
- restart: `unless-stopped`
- depends_on: ['db']
- ports: NICHT GEFUNDEN
- volumes: ['/var/www/clients/client1/web1/web:/var/www/html:rw']
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): NICHT GEFUNDEN
- healthcheck: NICHT GEFUNDEN

#### Service: `web`
- image: `nginx:1.27`
- container_name: `no-nginx`
- restart: `unless-stopped`
- depends_on: ['php']
- ports: ['127.0.0.1:8083:80']
- volumes: ['/var/www/clients/client1/web1/web:/var/www/html:ro', './nginx.conf:/etc/nginx/conf.d/default.conf:ro']
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): NICHT GEFUNDEN
- healthcheck: NICHT GEFUNDEN

---

## Datei: no.override.yml
Pfad: `/root/projects/drupal11/evidence/no.override.yml`

- version: `NICHT GEFUNDEN`
- services: `vorhanden`
- networks (top-level): `NICHT GEFUNDEN`
- volumes (top-level): `NICHT GEFUNDEN`

### Services
#### Service: `php`
- image: `NICHT GEFUNDEN`
- container_name: `NICHT GEFUNDEN`
- restart: `NICHT GEFUNDEN`
- depends_on: NICHT GEFUNDEN
- ports: NICHT GEFUNDEN
- volumes: ['/root/no-php-conf/zz-uploads.ini:/usr/local/etc/php/conf.d/zz-uploads.ini:ro']
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): NICHT GEFUNDEN
- healthcheck: NICHT GEFUNDEN

#### Service: `web`
- image: `NICHT GEFUNDEN`
- container_name: `NICHT GEFUNDEN`
- restart: `NICHT GEFUNDEN`
- depends_on: NICHT GEFUNDEN
- ports: NICHT GEFUNDEN
- volumes: ['/opt/drupal-stacks/no/nginx-conf/zz-upload.conf:/etc/nginx/conf.d/zz-upload.conf:ro', '/opt/drupal-stacks/no/nginx-conf/10-realip.conf:/etc/nginx/conf.d/10-realip.conf:ro']
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): NICHT GEFUNDEN
- healthcheck: NICHT GEFUNDEN

---

## Datei: traefik.compose.yml
Pfad: `/root/projects/drupal11/evidence/traefik.compose.yml`

- version: `NICHT GEFUNDEN`
- services: `vorhanden`
- networks (top-level): `NICHT GEFUNDEN`
- volumes (top-level): `NICHT GEFUNDEN`

### Services
#### Service: `traefik`
- image: `traefik:v3.0`
- container_name: `traefik_v6pilot`
- restart: `unless-stopped`
- depends_on: NICHT GEFUNDEN
- ports: NICHT GEFUNDEN
- volumes: ['./dynamic:/etc/traefik/dynamic:ro', './acme.json:/etc/traefik/acme.json']
- networks: NICHT GEFUNDEN
- labels: NICHT GEFUNDEN
- environment (keys only): NICHT GEFUNDEN
- healthcheck: NICHT GEFUNDEN

---
