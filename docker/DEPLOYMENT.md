# Leaderboard

The assignment leaderboard — the application now calls itself
**OperationRoom** — published on `neo-jmnl-node` at
<https://leaderboard.zebrawavestudios.com/> (`neo.jmnl.nl/leaderboard/` is a
301 to it). Everything belongs to a game: teams climb a ladder of assignments,
an operator (or the AI, where the operator allows it) moves them up a level,
and each team follows its game on a dashboard of its own.

The application itself is not here. It lives in its own repository and is pulled
in as a submodule at [`projects/leaderboard`](..); this
directory holds only the **Dockerfiles that turn that checkout into containers
for this deployment**.

## Containers

| Directory | Language | Role |
|-----------|----------|------|
| [`leaderboard-low-side-php`](leaderboard-low-side-php) | PHP (Apache, `mod_php`) | the application: pages, API and the SQLite database behind them |
| [`leaderboard-low-side-ai`](leaderboard-low-side-ai) | Python | the agentic AI service (`agentic-service/`): reads team messages through `api.php` and suggests, replies or levels up with `ai-ollama`; also the assignment assistant |
| [`leaderboard-low-side-worker`](leaderboard-low-side-worker) | Python on php-cli | the background worker (`worker-service/`): game export and import, PDF reports, backups and restores |

Three images, **one build context**. The agent speaks `api.php`'s contract and
the worker writes the database schema itself, and both of those live in the
application's repository, so all three images come from the same checkout. A
mixed set is a service talking to a website that has moved on.

**All the AI is one process.** The agentic service has five agents — intent,
helper, assessor, validator, designer — but they run in one loop in one
Python process, so `leaderboard-ai` is a single container with nothing to
supervise. The worker is not AI, and it is deliberately **not** in the same
container: it works on the database and the files directly (a restore replaces
all of them), while the agent has an API key, no file access and a route to
`ollama.com`. Putting them together would give the container that sends team
text out of the node write access to every password hash on the site.

The application needs neither. Stop `leaderboard-ai` and every message waits
for an operator; stop `leaderboard-worker` and exports, reports, backups and
restores wait in the queue with "Worker niet actief".

## Building

The build context is the application's checkout and the Dockerfiles are in its
`docker/`:

```sh
docker build -f projects/leaderboard/docker/Dockerfile \
             -t leaderboard-php:latest  projects/leaderboard
```

which is what the three `images` entries of the app `operation-darknet-gamers` in
[`node.yml`](../../../deployments/jmnl/nodes/neo-jmnl-node/node.yml) do, with
`Dockerfile`, `Dockerfile.agent` and `Dockerfile.worker`.

These used to live in the deployment repository, so that a node could be re-cut
without a commit here. They moved here so the application packages itself, and
the laptop setup in [`docker-compose.yml`](docker-compose.yml) now builds the very
same images: what used to be the application's own laptop images (host
networking, a config generated at start, the agent reading its key out of the
database volume) went into them, and what only a laptop needs is in the compose
file and the two `dev-…`/`agent-entrypoint.sh` scripts it mounts. A change to a
Dockerfile reaches the node with a commit here and a new submodule pin there.

The choices the images make (Apache, a config that reads the environment, a
document root that denies its own upload directory, a model that answers in the
cloud) are made for `jmnl-network` and explained in each Dockerfile's header.

> **Run `git submodule update --init --recursive` before building.**
> `projects/leaderboard` has a submodule of its own — PHPMailer, under `lib/` —
> and the application `require_once`s it. Plain `--init` does not fetch it, the
> build succeeds anyway, and the failure surfaces later as a blank page on the
> teacher's message screen.

## What the PHP container holds

| Path in the container | What it is | Where it comes from |
|-----------------------|-----------|---------------------|
| `/var/www/htdocs` | the document root: the pages and `api.php` | the image |
| `/var/www/conf` | `config.php` (reads the environment) and `database.php` | the image |
| `/var/www/lib/PHPMailer/src` | the mail library | the image |
| `/var/www/database` | the SQLite database | named volume `leaderboard-db` |
| `/var/www/htdocs/artifacts` | the uploaded assignment files, denied over http | named volume `leaderboard-artifacts` |
| `/var/www/htdocs/uploads` | the game logos, served — as images only, PHP switched off | named volume `leaderboard-uploads` |
| `/var/www/storage` | the worker's uploads, exports, reports and the application's own backups, outside the document root | named volume `leaderboard-storage` |

`leaderboard-worker` mounts the same four volumes at the same paths and runs as
the same user (`www-data`, uid 33): an import writes files Apache serves, and a
restore replaces the database Apache writes.

`conf/` sits **next to** the document root rather than inside it, which is the
application's own arrangement and the reason a misconfigured web server still
cannot hand out the SMTP password. Every page opens with
`require_once '../conf/config.php'`, so that layout is load-bearing — see
`conf/README.md` in the application.

## Why Apache with `mod_php`, and not php-fpm behind the nginx we already run

The node already has an nginx. Reusing it for PHP looks like the obvious saving,
and it is worth writing down why it is not — because the answer is not "Apache
is nicer", it is that **the saving does not exist**.

nginx cannot run PHP. It has no module for it; the only way it serves a PHP site
is FastCGI to a php-fpm process somewhere else. And FastCGI is not a proxy: nginx
does not forward the request and let the other side work out what to do with it.
It sends php-fpm a `SCRIPT_FILENAME` — **a path on php-fpm's filesystem** — and
php-fpm executes that file. So the two ends have to agree about a document root,
and nginx still has to serve everything that is *not* PHP itself: the two SVGs,
and any css or js a future version adds.

That is the cost, and it lands in three places:

1. **`web-nginx` would need the application's files.** Today its three mounts
   are read-only config and certificates, and it holds nothing site-specific —
   see the header of
   [`compose.d/50-web.yml`](../../../deployments/jmnl/nodes/neo-jmnl-node/compose.d/50-web.yml).
   To serve the Leaderboard's static files it would need the document root
   mounted in, out of a shared volume that php-fpm also mounts. The container
   the internet can reach would then carry a copy of an application it is
   otherwise only a door to.
2. **The path would move into `web-nginx`'s configuration.** `try_files`,
   `fastcgi_split_path_info`, `SCRIPT_FILENAME`, `PATH_INFO`, the
   `location ~ \.php$` — plus the rule that stops `/leaderboard/artifacts/x.pdf`
   from being served as a file. That is a page of PHP-specific configuration in
   the one file every other site on this node also loads, and
   `fastcgi_split_path_info` written slightly wrong is how a PHP site executes
   an uploaded file.
3. **It is still two processes.** php-fpm is a master and its workers, exactly
   like Apache; the split does not remove a supervisor, it moves the web half
   into a container that was deliberately kept stateless.

What the deployment gets instead is a container that is complete on its own:
Apache serves its own static files, `mod_php` runs the scripts in the same
process tree, and `web-nginx` does to it precisely what it does to Zabbix,
Intento and the log dashboard — `proxy_pass` to a service name, prefix stripped,
one location block, no knowledge of what is behind it. The
[nginx README](../../../deployments/jmnl/nodes/neo-jmnl-node/apps/web/files/etc/jmnl/nginx/conf.d/README.md)
stays a list of proxies rather than a list of proxies and one PHP runtime.

Two smaller things point the same way. `api.php` calls `getallheaders()`, which
is an Apache function that php-fpm only grew later. And the application is
written for, documented for and tested on Apache — `PREPARATION.md` sets it up
under XAMPP — so Apache is the configuration where a bug is the application's
bug and not ours.

**When would the other shape win?** When the static side gets heavy enough to be
worth serving by something faster than Apache, or when the PHP has to scale
across machines. Neither is this: it is a classroom leaderboard on one VPS, with
two SVGs.

## Where the settings are

Nothing is baked in. The `config.php` this image writes is a file of `getenv()`
calls, so:

| | Lives in |
|-|----------|
| the public URL, whether mail is on, the From: name | `environment:` in [`compose.d/60-operation-darknet-gamers.yml`](../../../deployments/jmnl/nodes/neo-jmnl-node/compose.d/60-operation-darknet-gamers.yml) |
| the SMTP mailbox and its password | `/etc/jmnl/leaderboard/leaderboard.env` on the node, shipped in the firmware bundle and never in git |
| the path it is published under | `location /` in [`leaderboard-zebrawavestudios-com.conf`](../../../deployments/jmnl/nodes/neo-jmnl-node/apps/web/files/etc/jmnl/nginx/conf.d/leaderboard-zebrawavestudios-com.conf), the app’s own vhost — and `BASE_URL`, which has to agree with it |

## The AI agent

`agentic-service/` reads every team message and, depending on the team's AI
mode — `off`, `suggest` (the default), `reply` or `auto`, set by the operator —
suggests a reply to the operator, answers the team, or levels the team up. The
last two only for assignments with an approved rubric, and the server checks
every decision again in `submitEvaluation()`, which can only lower it. It also
helps an operator turn an assignment into a rubric. The design is
`agentic-service/README.md` in the application.

```
leaderboard-ai ──api.php──► leaderboard-php        claim, evaluate, design, heartbeat
      │
      └──/api/chat───────► ai-ollama ──► ollama.com     gpt-oss:20b-cloud, gpt-oss:120b-cloud
```

It reuses the `ai-ollama` in
[`compose.d/70-ai.yml`](../../../deployments/jmnl/nodes/neo-jmnl-node/compose.d/70-ai.yml),
like `darkwebchat-ai` and `intento-ai-worker`: one model server for everything
on this node that wants one. The models are set per agent in the compose part —
`gpt-oss:20b-cloud` for intent, helper and assessor, `gpt-oss:120b-cloud` for
validator and designer — and every one has to be in that server's
`REQUIRED_MODELS` as well: that list is a hand-kept copy, and without the pull
the request comes back `404 model not found` rather than an answer. The agent
refuses a local model at start (`AI_CLOUD_ONLY`).

**Where the prompt goes.** A `…-cloud` model runs on Ollama's machines, so the
prompt — the assignment, its rubric and the team's chat for that level, without
team names, e-mail addresses or tokens — leaves this node. That is an accepted trade for an exercise with invented cases; it would be
the wrong one if teams wrote something real in that chat. A local model would
keep it here and this VPS cannot run one worth reading: CPU only, `ai-ollama`
capped at 4 GB.

**The API key.** The agent authenticates with a key generated in the
dashboard under *API Keys*, which means the application has to exist before the
key can. It is `LEADERBOARD_API_KEY` in `/etc/jmnl/leaderboard/leaderboard.env`
on the node — the same name and the same key as for the previous agent — and
without it the container exits at every start and says where to make one. A
second agent elsewhere gets a key of its own, shows up as a second agent on the
dashboard, and the two claim teams from each other without colliding.

**Stopping it.** It handles `SIGTERM` itself: it finishes the message it is on,
unregisters and exits, so the dashboard stops showing an agent that is not
there. The old `STOPSIGNAL SIGINT` is gone with the old script.

## The worker

`worker-service/` runs what the website queues in `worker_jobs` — export and
import of a game, a PDF report per game, a backup, a restore — and plans a
nightly backup of its own at 02:30, half an hour before the node's backup in
`97-backup.yml`. Those two are different things: the worker's backups land in
`leaderboard-storage`, where an admin can restore one from the Backups page;
the node's backup takes the database, the attachments and the logos off to its
own archive, and `leaderboard-storage` with them (read-only), so that every node
archive also carries the worker's newest backup. That is why the worker keeps
only one nightly backup (`WORKER_BACKUP_KEEP: "1"` in
`compose.d/60-operation-darknet-gamers.yml`): the history is the node's seven
archives, and fourteen copies inside each of them would only fill the disk.

It has no HTTP side at all. It needs PHP only for `bin/migrate.php`, which it
runs after a restore so an older backup gets the newer columns. On `docker
stop` it finishes the job it is running (a backup is aborted instead), which is
why its `stop_grace_period` is two minutes.

> **`worker-service/worker/config.py` was missing from the application's
> repository** — `worker-service/.gitignore` said `config.py`, which matched the
> module as well as the local settings file beside `main.py`. The worker image
> refuses to build without it.
