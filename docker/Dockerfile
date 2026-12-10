# syntax=docker/dockerfile:1
#
# leaderboard-low-side-php
#
# The Leaderboard web application — projects/leaderboard — as one container:
# Apache with mod_php, the application's own PHP files, and nothing else. It is
# published at https://leaderboard.zebrawavestudios.com/ through web-nginx, at
# the root of a vhost of its own; see
# nodes/neo-jmnl-node/nginx/conf.d/leaderboard-zebrawavestudios-com.conf.
#
# THE BUILD CONTEXT IS THE APPLICATION, NOT THIS DIRECTORY.
#
#   docker build -f projects/leaderboard/docker/Dockerfile \
#                -t leaderboard-php:latest  projects/leaderboard
#
# which is how deployments/jmnl/nodes/neo-jmnl-node/node.yml in
# jmnl-external-servers builds it for leaderboard.zebrawavestudios.com. This is
# THE web image of the Leaderboard: it used to live in that repository
# (dockers/leaderboard/) and moved here so the application packages itself. A
# change to it reaches the node with a commit here and a new submodule pin
# there. Everything this file needs beyond the application is
# written inline below, in heredocs, because a COPY can only read from the
# context and the context is the application. That is what the 'syntax' line at
# the top is for, and it needs BuildKit — the default since Docker 23, and
# already what projects/intento's four Dockerfiles are built with.
#
# >>> RUN 'git submodule update --init --recursive' BEFORE BUILDING.
#     projects/leaderboard has a submodule of its own, lib/PHPMailer, and the
#     application require_once's it at the top of conf/mail_functions.php. An
#     uninitialised checkout leaves that directory EMPTY, the build succeeds,
#     and the failure arrives later as a blank white page on the teacher's
#     message screen and nothing in the log that says why.
#
# WHY APACHE AND NOT nginx + php-fpm. This node's other web container is nginx,
# so the odd one out needs a reason. Three:
#
#   - PHP is served here by ONE process tree with one supervisor. The fpm split
#     needs two, in one container (a supervisor to babysit both) or in two (a
#     second container whose only job is to hold the same document root, since
#     nginx must read the static files itself while php-fpm reads the scripts).
#     Either buys nothing for an application of this size.
#   - The application is written for Apache — PREPARATION.md sets it up under
#     XAMPP — and api.php calls getallheaders(), which is an Apache-ism that
#     php-fpm only grew later.
#   - What faces the internet is web-nginx either way. This container publishes
#     no port and is reachable from jmnl-network only.
#
# WHAT IS DELIBERATELY NOT IN THIS IMAGE:
#
#   - the configuration. conf/config.php holds the SMTP password in the
#     application's own layout; here it is a file that reads getenv(), so the
#     settings come from compose.d/60-operation-darknet-gamers.yml and the secrets from
#     /etc/jmnl/leaderboard/leaderboard.env on the node. Nothing to bake, and
#     nothing readable in 'docker history'.
#   - the database. SQLite on a named volume at /var/www/database; an app
#     update replaces this image, and a database in the image layer would be
#     gone with it.
#   - the uploaded assignment files and game logos. Named volumes at
#     /var/www/htdocs/artifacts and /var/www/htdocs/uploads, for the same
#     reason.
#   - storage/, the worker's directory for uploaded archives, exports, reports
#     and the application's own backups. A named volume at /var/www/storage,
#     OUTSIDE the document root, shared with leaderboard-worker.
#   - agentic-service/ and worker-service/. The AI agent and the background
#     worker are the containers leaderboard-ai and leaderboard-worker, built
#     from the same checkout by the Dockerfiles next to this one.
FROM php:8.3-apache
# Every Debian package of the base brought to the build day's security fixes:
# the tag is rebuilt upstream only now and then. The deployment pulls the base
# fresh before each build, so this layer is not cached forever.
RUN apt-get update && apt-get upgrade -y && rm -rf /var/lib/apt/lists/*

# Everything the application uses is already compiled into this image:
# pdo_sqlite and sqlite3 for the database, mbstring and openssl for PHPMailer,
# json for api.php. Confirmed with 'php -m' on php:8.3-apache — hence no
# apt-get and no docker-php-ext-install in this file. Check it again if the
# base image tag ever moves.

# ---------------------------------------------------------------------------
# Apache
# ---------------------------------------------------------------------------
#
# 8080, not 80. Nothing here needs a privileged port — web-nginx owns 80 and
# 443 on this node — and a container that never needs to bind one is one less
# thing to explain.
COPY <<'EOF' /etc/apache2/ports.conf
Listen 8080
EOF

# mod_remoteip: without it every line in the access log names the docker bridge
# address of web-nginx, because that is who opens the connection. With it, and
# with the X-Forwarded-For that the vhost sets, the log names the
# visitor — which is the whole point of the log ending up in nodes.log.
RUN a2enmod remoteip

# The site. One vhost, one document root, and two denials.
COPY <<'EOF' /etc/apache2/sites-available/000-default.conf
<VirtualHost *:8080>
    DocumentRoot /var/www/htdocs
    DirectoryIndex index.php index.html

    <Directory /var/www/htdocs>
        # -Indexes: a directory without an index.php is a 403 and not a
        # listing of what is in it.
        Options -Indexes +FollowSymLinks
        # No .htaccess. Nothing in the application ships one, and the document
        # root is a volume in one place (artifacts/) — a file dropped there
        # must never be able to change how this server behaves.
        AllowOverride None
        Require all granted
    </Directory>

    # The uploaded assignment files, and the ONE place in this container that
    # is writable by the web server. They are reached through download.php and
    # team_download.php, which check a team's token and its level first; a URL
    # straight to the file would hand the same PDF to anyone who guessed the
    # name. Nothing in the application links here, so denying it costs nothing.
    <Directory /var/www/htdocs/artifacts>
        Require all denied
    </Directory>

    # The game logos, and the second writable place in this document root.
    # Unlike artifacts/ these ARE served as plain files — the leaderboard,
    # the beamer screen and team.php show them with an <img> pointing here —
    # so the directory cannot be denied. What it can be is inert:
    #
    #   - PHP is switched OFF for it. The application names every logo itself
    #     (game_<id>_logo_<time>.<ext>, the extension from getimagesize(), not
    #     from the upload), and the worker does the same for an imported one,
    #     so nothing ending in .php should ever land here. If something ever
    #     does, this is what keeps an upload from becoming code.
    #   - only the three image types the application accepts are served at
    #     all; anything else in here is a 403.
    <Directory /var/www/htdocs/uploads>
        php_admin_flag engine off
        <FilesMatch "(?i)^(?!.*\.(png|jpe?g|webp)$)">
            Require all denied
        </FilesMatch>
    </Directory>

    # Dotfiles. The application's .gitignore is removed at build time; this is
    # the rule that keeps the next one from being served.
    <FilesMatch "^\.">
        Require all denied
    </FilesMatch>

    # To the container's stdout/stderr, where the syslog logging driver in
    # compose.d/60-operation-darknet-gamers.yml picks them up and puts them in nodes.log with
    # everything else this node was doing at that second.
    #
    # %a rather than %h: with mod_remoteip loaded that is the visitor's
    # address, taken from X-Forwarded-For, instead of web-nginx's.
    LogFormat "%a %l %u %t \"%r\" %>s %O \"%{Referer}i\" \"%{User-Agent}i\"" proxied
    ErrorLog  /proc/self/fd/2
    CustomLog /proc/self/fd/1 proxied
</VirtualHost>
EOF

COPY <<'EOF' /etc/apache2/conf-enabled/zz-leaderboard.conf
# Silences the startup warning about a fully qualified domain name. The name
# the browser used arrives in the Host header; this is only
# what Apache calls itself when nothing else says.
ServerName leaderboard-php

# Do not announce the version, and do not print it under an error page.
ServerTokens Prod
ServerSignature Off
TraceEnable Off

# X-Forwarded-For comes from web-nginx on jmnl-network. Only a proxy on a
# private address is believed: a header from anywhere else is ignored rather
# than trusted, so nobody can name themselves in the log by sending one.
RemoteIPHeader X-Forwarded-For
RemoteIPInternalProxy 172.16.0.0/12
RemoteIPInternalProxy 10.0.0.0/8
RemoteIPInternalProxy 192.168.0.0/16
EOF

# ---------------------------------------------------------------------------
# PHP
# ---------------------------------------------------------------------------
#
# The production ini, which is the one that does not print an error message
# with a file path in it to a visitor. Errors go to stderr instead, i.e. to
# nodes.log.
RUN mv "${PHP_INI_DIR}/php.ini-production" "${PHP_INI_DIR}/php.ini"

COPY <<'EOF' /usr/local/etc/php/conf.d/zz-leaderboard.ini
; No X-Powered-By, no version in the response.
expose_php = Off

; TWO ceilings, and PHP can only hold one of them: an assignment artifact or a
; logo (32 MB, which is what nginx allows on every page) and a game or backup
; ARCHIVE uploaded for import or restore (MAX_ARCHIVE_MB in
; compose.d/60-operation-darknet-gamers.yml, 200 MB). PHP gets the larger
; one, and the smaller is enforced in front of it, by client_max_body_size in
; nginx/conf.d/leaderboard-zebrawavestudios-com.conf — 32m on "location /",
; and the archive size only on the two pages that take an archive, games.php
; and backups.php. So a 200 MB POST to team.php never reaches this container.
;
; >>> RAISE MAX_ARCHIVE_MB AND THREE OTHER NUMBERS MOVE WITH IT: these two
;     lines, and the client_max_body_size of those two locations. Otherwise the
;     page offers a limit that nginx or PHP refuses first, and the operator gets
;     a 413 or "Het bestand is te groot" for a file the page said was fine.
;
; post_max_size is a little larger than the file: it covers the whole form.
; Uploads stream to a temporary file, not into memory, so memory_limit does
; not have to grow with them.
upload_max_filesize = 200M
post_max_size = 201M
memory_limit = 128M

; The session cookie. Secure, because the only way in is https through
; web-nginx; HttpOnly and SameSite because a teacher session is the whole
; administration of this application.
;
; The PATH is NOT set here. This container serves from its own root, which is
; also the root of the vhost, so the default path '/' is the right one.
session.cookie_secure = 1
session.cookie_httponly = 1
session.cookie_samesite = Lax
session.use_strict_mode = 1

; The application writes timestamps into the database with date() and reads
; them back with strtotime(); a download token's expiry is one of them. Both
; sides are this container, so what matters is that it does not change.
date.timezone = Europe/Amsterdam
EOF

# ---------------------------------------------------------------------------
# The application
# ---------------------------------------------------------------------------
#
# Copied part by part rather than as a whole, because the whole includes the
# .git file, the two Python services and PHPMailer's test suite — none of
# which belong in a container the internet can reach.
#
# The LAYOUT IS LOAD-BEARING. Every page starts with require_once
# '../conf/config.php', which PHP resolves against the calling script's own
# directory: conf/ has to sit next to htdocs/, one level above the document
# root, exactly as it does in the repository. That is also what keeps the SMTP
# password out of reach of a misconfigured web server — see conf/README.md in
# the application.
COPY htdocs/ /var/www/htdocs/
COPY conf/   /var/www/conf/
COPY bin/migrate.php /var/www/bin/migrate.php

# PHPMailer, src/ only — the library, not its tests, examples or language
# files. The three requires in conf/mail_functions.php name this path.
COPY lib/PHPMailer/src/     /var/www/lib/PHPMailer/src/
COPY lib/PHPMailer/LICENSE  /var/www/lib/PHPMailer/LICENSE

# The example config never becomes the real one by accident, and the two
# dotfiles are not for a document root. (The example is also not valid PHP: its
# licence header sits ABOVE the opening <?php tag, so including it would print
# the licence at the top of every page.)
RUN rm -f /var/www/conf/config.php.example \
          /var/www/conf/.gitignore \
          /var/www/htdocs/.gitignore

# The configuration the application reads. It is a file of getenv() calls
# rather than values, so that:
#
#   - the settings live in compose.d/60-operation-darknet-gamers.yml, next to their explanation,
#   - the secrets live in /etc/jmnl/leaderboard/leaderboard.env on the node,
#     which is in no image and no git repository,
#   - and this image is the same on every node.
#
# The defaults below are the safe end of each setting, not a working
# deployment: mail is OFF unless something turns it on, and BASE_URL — which
# is what a team is mailed as a download link — is empty rather than a guess.
COPY <<'EOF' /var/www/conf/config.php
<?php
/*
 * Written by the image (projects/leaderboard/docker), not by
 * the application. The application's own conf/config.php.example is a file of
 * literal values; this one reads the environment instead. See the Dockerfile.
 */

// The SQLite database, on a named volume. The directory has to be writable by
// www-data as well as the file: SQLite writes -wal and -journal next to it.
define('DB_FILE', getenv('DB_FILE') ?: '/var/www/database/leaderboard.db');

// Mail. OFF unless ENABLE_EMAIL says otherwise, because the alternative
// default is a node that mails real students the moment it comes up.
define('ENABLE_EMAIL', filter_var(getenv('ENABLE_EMAIL') ?: 'false', FILTER_VALIDATE_BOOLEAN));
define('SMTP_HOST', getenv('SMTP_HOST') ?: 'localhost');
define('SMTP_PORT', (int) (getenv('SMTP_PORT') ?: 587));
define('SMTP_USER', getenv('SMTP_USER') ?: '');
define('SMTP_PASS', getenv('SMTP_PASS') ?: '');
define('FROM_EMAIL', getenv('FROM_EMAIL') ?: (getenv('SMTP_USER') ?: ''));
define('FROM_NAME', getenv('FROM_NAME') ?: 'Leaderboard');

// How the mail is sent. Both have a default in the application when they are
// left undefined ('tls', and logging in), and these defaults are the same.
// SMTP_SECURE may be set to an EMPTY string on purpose — no encryption, for a
// relay like Mailpit — so "unset" and "empty" are told apart here.
define('SMTP_SECURE', ($smtpSecure = getenv('SMTP_SECURE')) === false ? 'tls' : $smtpSecure);
define('SMTP_AUTH', filter_var(getenv('SMTP_AUTH') ?: 'true', FILTER_VALIDATE_BOOLEAN));

// The address a TEAM is mailed, so it is the public URL and not what the
// containers call each other. Every link in conf/mail_functions.php is built
// from it; a trailing slash would double up there, so it is trimmed here.
define('BASE_URL', rtrim(getenv('BASE_URL') ?: '', '/'));

// Administrators must set up TOTP before they can do anything else.
define('REQUIRE_2FA_ADMIN', filter_var(getenv('REQUIRE_2FA_ADMIN') ?: 'false', FILTER_VALIDATE_BOOLEAN));

// The "Darknet chat" link under Tools in the admin sidebar; empty hides it.
define('DARKNET_CHAT_URL', getenv('DARKNET_CHAT_URL') ?: '');

// The worker's directory, on a named volume shared with leaderboard-worker,
// OUTSIDE the document root: uploaded archives wait in incoming/, exports and
// reports in jobs/, and the application's own backups — which hold password
// hashes, TOTP secrets and API keys — in backups/. It must be the SAME path as
// STORAGE_DIR in leaderboard-worker's config.py, or the page enqueues a job
// for a file the worker cannot find.
define('STORAGE_DIR', '/var/www/storage');

// The largest archive an admin may upload for import or restore, in MB, and
// how many days exports and reports stay downloadable. Both exist on the
// worker's side too (WORKER_MAX_ARCHIVE_MB, WORKER_RESULT_TTL_DAYS) and the
// compose part sets each pair from one value. See the ini above for what else
// moves with MAX_ARCHIVE_MB.
define('MAX_ARCHIVE_MB', (int) (getenv('MAX_ARCHIVE_MB') ?: 200));
define('RESULT_TTL_DAYS', (int) (getenv('RESULT_TTL_DAYS') ?: 7));

// The largest attachment, and all attachments of one game together, in MB.
// The defaults are the application's own (conf/game.php), so leaving them out
// of the environment changes nothing; the worker has the same pair
// (WORKER_MAX_ATTACHMENT_MB, WORKER_MAX_GAME_ATTACHMENTS_MB).
define('MAX_ATTACHMENT_MB', (int) (getenv('MAX_ATTACHMENT_MB') ?: 500));
define('MAX_GAME_ATTACHMENTS_MB', (int) (getenv('MAX_GAME_ATTACHMENTS_MB') ?: 2048));
EOF

# A health endpoint that is deliberately dumber than the application: it says
# this container is up and serving PHP, and it does NOT touch the database.
# That is the point. A fresh node has an empty database and no tables until
# somebody has been through setup.php, and a health check that queried it would
# report the container as broken for as long as that took.
COPY <<'EOF' /var/www/htdocs/healthz.php
<?php
header('Content-Type: text/plain');
echo 'ok';
EOF

COPY <<'EOF' /entrypoint.sh
#!/bin/sh
# Runs as root, hands the writable directories to www-data, brings the
# database schema up to date and then becomes Apache — which drops to www-data
# for every child that ever touches a request.
set -e

DB_FILE="${DB_FILE:-/var/www/database/leaderboard.db}"
DB_DIR="$(dirname "${DB_FILE}")"
STORAGE=/var/www/storage

# All four are named volumes and start out owned by root, which is docker's
# doing and not something the image can decide. SQLite needs the DIRECTORY
# writable, not only the file: -wal and -journal are created next to it.
#
# www-data is uid 33 here AND in leaderboard-worker, which writes the same
# volumes — an import puts files in artifacts/ and uploads/, a restore
# replaces all of them and the database. That shared uid is what lets each
# side read what the other wrote; it is why the worker image runs as www-data
# rather than as a user of its own.
#
# uploads/ is 755 rather than 750 only in the sense that Apache must read it;
# nobody else is in this container either way.
mkdir -p "${DB_DIR}" /var/www/htdocs/artifacts /var/www/htdocs/uploads \
         "${STORAGE}/incoming" "${STORAGE}/jobs" "${STORAGE}/backups" "${STORAGE}/tmp"
chown www-data:www-data "${DB_DIR}" /var/www/htdocs/artifacts /var/www/htdocs/uploads \
         "${STORAGE}" "${STORAGE}/incoming" "${STORAGE}/jobs" "${STORAGE}/backups" "${STORAGE}/tmp"
chmod 750 "${DB_DIR}" /var/www/htdocs/artifacts "${STORAGE}"
chmod 755 /var/www/htdocs/uploads

# The schema, at every start, as www-data so that whatever it creates belongs
# to the user that serves the requests.
#
# bin/migrate.php is written to be run against anything: every ALTER sits in a
# try/catch of its own, so a column that is already there is a no-op and a
# table that does not exist yet is skipped. It is NOT optional here: an
# existing database gets everything later versions added through it — games,
# the AI tables, the worker's queue, user management — and the application
# puts the data from before games into a default game "Operation Gameplay".
echo "leaderboard: migrating ${DB_FILE}"
su -s /bin/sh -c "php /var/www/bin/migrate.php" www-data || \
    echo "leaderboard: migration reported a problem, continuing"

# ---------------------------------------------------------------------------
# First boot: create the tables the migration cannot.
# ---------------------------------------------------------------------------
#
# The CREATE TABLE statements of this application live in ONE place, and it is
# not a migration or a schema file: it is the top of htdocs/setup.php, which
# runs them on every GET. On a database that has never been through that page,
# migrate.php above has nothing to alter, and the node then serves a 500 on
# https://leaderboard.zebrawavestudios.com/ — the PUBLIC leaderboard, which
# queries 'teams' — until somebody thinks to visit /setup.php.
#
# So this asks for that page itself, once, as soon as Apache answers. It is
# safe to repeat and it is not a shortcut past the account setup:
#
#   - every statement it runs is CREATE TABLE IF NOT EXISTS;
#   - it creates NO account. That needs a POST from the form, which is still
#     the operator's job — see the header of compose.d/60-operation-darknet-gamers.yml;
#   - once an account exists it redirects to login.php and does nothing at all.
#
# The migration then runs a second time, because the tables it wanted now
# exist. On any later start both steps find their work already done.
(
    tries=0
    while [ "${tries}" -lt 30 ]; do
        php -r 'exit(@file_get_contents("http://127.0.0.1:8080/healthz.php") === "ok" ? 0 : 1);' && break
        tries=$((tries + 1))
        sleep 1
    done
    if [ "${tries}" -lt 30 ]; then
        php -r '@file_get_contents("http://127.0.0.1:8080/setup.php");' >/dev/null 2>&1
        su -s /bin/sh -c "php /var/www/bin/migrate.php" www-data >/dev/null 2>&1
        echo "leaderboard: schema checked"
    else
        echo "leaderboard: apache did not answer in 30s, schema NOT checked"
    fi
) &

exec docker-php-entrypoint "$@"
EOF
RUN chmod +x /entrypoint.sh

# Not published anywhere. web-nginx reaches it over jmnl-network and nothing
# else can; see compose.d/60-operation-darknet-gamers.yml, which gives this container no 'ports:'.
EXPOSE 8080/tcp

# Up and serving PHP. Deliberately not a database check — see healthz.php.
# php -r rather than curl or wget: neither is in this image, and the one
# runtime that certainly is can make the request itself.
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/healthz.php") === "ok" ? 0 : 1);'

ENTRYPOINT ["/entrypoint.sh"]
CMD ["apache2-foreground"]
