#!/bin/sh
# dev-web-entrypoint.sh — ALLEEN LOKAAL (docker-compose.yml), niet op de node.
#
# Het productie-image maakt geen API key aan: op de node doet een beheerder dat
# in de UI. Lokaal wil je dat de agent-container meteen werkt, dus dit script
# maakt de key 'docker-agent' aan zodra de tabel api_keys bestaat, en start
# daarna gewoon het entrypoint van het image. De agent leest de key uit de
# database (agent-entrypoint.sh).
#
# De lus draait op de achtergrond, want de tabellen ontstaan pas als
# /entrypoint.sh migrate.php en setup.php heeft gedraaid. Hij probeert het twee
# minuten en meldt het als het niet lukt; de webapp draait in elk geval door.
set -e

if [ "${AI_AGENT_ENABLED:-1}" = "1" ]; then
    cat > /tmp/dev-agent-key.php <<'PHP'
<?php
// Faalt (exitcode 255) zolang de tabel er nog niet is; de lus probeert opnieuw.
$db = new PDO('sqlite:/var/www/database/leaderboard.db');
$db->exec("INSERT INTO api_keys (key_name, api_key)
           SELECT 'docker-agent', lower(hex(randomblob(32)))
           WHERE NOT EXISTS (SELECT 1 FROM api_keys WHERE key_name = 'docker-agent')");
PHP
    (
        tries=0
        while [ "${tries}" -lt 60 ]; do
            if su -s /bin/sh -c "php /tmp/dev-agent-key.php" www-data 2>/dev/null; then
                echo "dev: API key 'docker-agent' staat klaar voor de agent"
                exit 0
            fi
            tries=$((tries + 1))
            sleep 2
        done
        echo "dev: kon de API key 'docker-agent' niet aanmaken (bestaat de tabel api_keys?)" >&2
    ) &
fi

exec /entrypoint.sh "$@"
