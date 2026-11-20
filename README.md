# OperationRoom

Omgeving voor teamspellen, hackathons en opdrachten voor studenten, met een live leaderboard. Teams zien hun
opdracht op hun eigen dashboard en sturen hun antwoord via de chat; een operator beoordeelt het en zet het team
een level omhoog. Alles hoort bij een **spel**: teams, opdrachten, het archief en mededelingen.

Het begon als het detectivespel Zebrawave. Exports en backups van vóór de naamswijziging
(`zebrawave-game`, `zebrawave-backup-…`) zijn nog gewoon te importeren en terug te zetten.

Onderdelen:

- **Webapplicatie** (`htdocs/`, `conf/`): PHP + SQLite, zonder framework. Publiek leaderboard en beamer,
  teamdashboard, omgeving voor operators en beheerders.
- **AI-agent** (optioneel, [agentic-service/](agentic-service/README.md)): leest elk teambericht mee en doet,
  afhankelijk van de AI-modus van het team, een suggestie aan de operator, antwoordt het team of zet het zelf
  een level omhoog. Werkt met Ollama-cloudmodellen.
- **Worker** ([worker-service/](worker-service/README.md)): taken in de achtergrond: spel exporteren en
  importeren, backups en restores, en een rapport (PDF) per spel.

## Starten

Met Docker (aanbevolen): zie [docker/README.md](docker/README.md).

```sh
docker/start.sh        # daarna http://localhost:8088/setup.php → eerste beheerdersaccount
```

Zonder Docker (PHP 8 met SQLite, Python 3.10+):

```sh
git submodule update --init                    # PHPMailer
cp conf/config.php.example conf/config.php     # SMTP en BASE_URL invullen
(cd bin && ./setup.sh)                         # maakt database/, htdocs/artifacts/ en storage/
php -S localhost:8000 -t htdocs                # open /setup.php → eerste beheerdersaccount
php bin/migrate.php
```

Daarna de worker en eventueel de AI-agent starten, zie hun README. De agent heeft een eigen API-key nodig:
maak die per agent aan onder **API-sleutels** en zet hem in `agentic-service/config.py`. Linksonder in het
dashboard staat of de agent actief is.

**Webserver**: `htdocs/artifacts/` (bijlagen van opdrachten) mag niet rechtstreeks bereikbaar zijn, anders
kan een team een bijlage van een volgend level ophalen (de namen zijn te raden). Teams downloaden via
`team_download.php`, operators via `assignments.php?download=<id>`. Onder Apache doet `htdocs/.htaccess`
dat (nodig: `AllowOverride FileInfo` of `All`); Docker zet het in de Apache-config. Met alleen nginx:
`location ^~ /artifacts/ { deny all; }`. Een 403 op `/artifacts/…` is dus de bedoeling.

**Grootte van bijlagen**: max. 500 MB per bestand en 2 GB voor alle bijlagen van één spel samen
(`MAX_ATTACHMENT_MB`, `MAX_GAME_ATTACHMENTS_MB` in `config.php` en in de worker; ook bij opdrachten kopiëren
en bij een import). `assignments.php` uploadt een bijlage in stukken van max. 8 MB met een voortgangsbalk
(`?ajax=upload_start`/`upload_chunk`, tijdelijk in `storage/incoming/`), dus `upload_max_filesize` hoeft daar
niet voor omhoog; een stuk moet wel in `post_max_size` passen (de stukken worden zo nodig kleiner) en door een
proxy ervoor (nginx: `client_max_body_size` is standaard 1 MB, zet die op minstens 10 MB). Zonder JavaScript
gaat de bijlage als gewoon formulierveld mee en geldt `upload_max_filesize`. Archieven voor import/restore
gaan wél in één keer: wil je een export van een vol spel (2 GB) via de website importeren, zet dan
`upload_max_filesize`/`post_max_size` op 3G, `max_input_time` ruim (bijv. 900) en Apache `LimitRequestBody`
(standaard 1 GB) hoger; Docker doet dat al.

## Een spel voorbereiden

1. Maak onder **Spellen** een spel aan (of importeer een export, of kopieer een bestaand spel: opdrachten,
   instellingen en operators gaan mee, teams niet) en zet de opdrachten klaar onder **Opdrachten**. Wil je dat de AI teams antwoordt, laat dan per opdracht een rubric maken en keur die goed; met veel opdrachten gebruik je **Laat de AI alle rubrics opstellen** bovenaan de lijst, die op de achtergrond overal een conceptrubric voorstelt om daarna na te lopen. Heb je geen rubrics maar wel een antwoord in de *criteria* per opdracht, zet dan in **Spelinstellingen** de schakelaar *Ook zonder rubric beoordelen op de criteria* aan: de AI beoordeelt dan op dat antwoord (losser dan een rubric, geen controle per aspect).
   Een nieuwe opdracht komt achteraan; de volgorde wijzig je door te slepen (of met de pijltjes) en de
   nummering past zich aan. Opdrachten waar teams al mee bezig zijn (geweest) liggen vast: verplaatsen of
   verwijderen zou een team aan een andere opdracht koppelen.
   Veel opdrachten tegelijk? Importeer ze uit een JSON-bestand (zie hieronder).
2. Opdrachten die afhangen van externe omgevingen (zoals de Darknet-chat voor "Darknet Gamers!"): herstart
   die omgeving voor een schone lei, maak er een nieuwe token aan (bijv. `ZEBR-A234`) en zet die in de tekst
   van de opdracht. De link naar de Darknet-chat in de zijbalk komt uit `DARKNET_CHAT_URL` in `config.php`.
3. Laat teams zich aanmelden via de aanmeldlink van het spel, of maak ze zelf aan, en start het spel.

## Opdrachten importeren uit JSON

Onder **Opdrachten** → **Importeren uit JSON** voeg je meerdere opdrachten in één keer toe aan het actieve spel.
De pagina toont eerst een voorbeeld (met de nummers die ze krijgen); pas na **Importeren** komen ze erin, achteraan
en in de volgorde van het bestand, alles of niets. Bijlagen en rubrics zitten er niet in: die voeg je daarna per
opdracht toe. **Voorbeeldbestand** en **Opdrachten exporteren als JSON** staan op dezelfde kaart.

```json
{
  "format": "operationroom-assignments",
  "version": 1,
  "assignments": [
    {
      "title": "De verdwenen USB-stick",
      "time_limit": 20,
      "description": "Het dossier dat het team ziet (Markdown).",
      "instruction": "De echte opdracht.",
      "criteria": "Het antwoord; alleen voor operators en de AI.",
      "ai_auto_allowed": true
    }
  ]
}
```

- Alleen `title` is verplicht. `time_limit` is in hele minuten (0–600, 0 = niet tonen), `ai_auto_allowed: false`
  is "Altijd door een mens". Een losse lijst opdrachten (zonder het object eromheen) mag ook.
- Onbekende velden zijn een fout, zodat een typfout niet stil een lege opdracht oplevert. Max. 100 opdrachten en
  1 MB per bestand.
- Een `manifest.json` uit een game-export werkt ook: nummers, bijlagen en rubrics daaruit worden overgeslagen.
- Teams die al alle opdrachten af hebben, staan na de import op de eerste nieuwe opdracht; het voorbeeld waarschuwt
  daarvoor.

## Veel teams tegelijk (AI-agent)

Eén AI-agent beoordeelt één teambericht tegelijk, met drie modelaanroepen achter elkaar (intentie, beoordelaar
of hulp-agent, validator): reken op zo'n 20 à 60 seconden per bericht. Berichten die tegelijk binnenkomen
staan in een wachtrij, oudste eerst, met per team hoogstens één plek (het laatste bericht). Bij 15 teams die
tegelijk iets sturen wacht het laatste team dus al snel 5 à 15 minuten.

- **Hoe druk is het?** Op het dashboard toont de tegel **Wacht op AI** hoeveel teams op de AI wachten, hoe lang
  het oudste bericht al wacht (oranje vanaf 5 minuten) en de gemiddelde reactietijd van het afgelopen uur
  (van teambericht tot beoordeling), met daarin de tijd dat de agent er zelf mee bezig was. Is de reactietijd
  veel langer dan de verwerking, dan staan berichten vooral te wachten: zet er een agent bij. De echte duur
  per bericht staat ook per beoordeling in het **AI-logboek**.
- **Meer agents**: agents werken samen zonder dubbel werk (een agent claimt een team; de andere slaan het
  over). Met Docker:

  ```sh
  docker compose -f docker/docker-compose.yml up -d --scale agent=3
  ```

  Zonder Docker start je `main.py` meerdere keren (zelfde of eigen API-key). Twee à drie agents is voor een
  groot spel (20+ teams) een goed begin.
- **Limieten van Ollama**: alle agents gebruiken hetzelfde Ollama-account voor de cloudmodellen. Kijk vóór
  een groot spel of je abonnement genoeg aanroepen toestaat: bij een limiet (HTTP 429) probeert de agent het
  één keer opnieuw en gaat het bericht daarna naar de operator ("Operator nodig"). Meer agents betekent meer
  aanroepen per minuut.
- De limieten per team (antwoorden en vragen per 10 minuten, in **Spelinstellingen**) voorkomen dat één team
  de wachtrij vult.
- Bij twijfel vraagt de AI normaal een operator ("Operator nodig") en doet ze voor dat team niets tot die
  heeft gekeken. Wil je er niet bij hoeven zijn, zet dan in **Spelinstellingen** *AI beslist zelf (geen
  operator nodig)* aan: in *Antwoorden* en *Automatisch* beslist de AI dan altijd op haar oordeel (voldoende
  of goed = level-up in *Automatisch*, onvoldoende = feedback), krijgt een team dat de beoordeling probeert te
  sturen een afwijzing, en gaat verklappende feedback nooit naar het team. Alles waar ze normaal een operator
  bij had gehaald staat achteraf als **Nakijken** in het **AI-logboek** (filter *Alleen nakijken*) en als
  tegel op het dashboard; markeren met *AI had gelijk/ongelijk* is het nakijken.
- **De AI laten leren van jullie oordelen**: zet bij *AI had ongelijk* in het **AI-logboek** kort wat er mis was
  (te streng, te soepel, …). Een **AI-leerronde** (in **Spelinstellingen**, of de knop in het AI-logboek) stelt
  daarna per opdracht een aanpassing van de rubric voor, meet die op de bekende berichten en levert een rapport
  bij **Taken**. Het voorstel staat bij de opdracht in **Opdrachten**: overnemen of verwerpen. Heeft de AI een
  vraag over wat je bedoelde, dan staat die ook daar. Zie *Zo werkt de AI* en `agentic-service/README.md`.

## Testen

PHP-tests in `tests/` (exitcode ≠ 0 bij een fout), in Docker als PHP niet geïnstalleerd is:

```sh
docker run --rm -v "$PWD":/app -w /app php:8.3-cli php tests/game_test.php
docker run --rm -v "$PWD":/app -w /app php:8.3-cli php tests/schema_test.php   # setup.php + migrate.php op een lege database
```

Zie de README's van de agent en de worker voor hun tests, en `CLAUDE.md` voor de architectuur en de
afspraken in de code.
