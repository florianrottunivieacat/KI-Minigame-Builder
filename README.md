# Minigame-Workshop

Plattform für Schulworkshops, in denen Teams mit einem KI-Chat ein Story-Mini-Game (eine einzelne HTML-Datei) bauen.
Entwickelt von Florian Rott, Universität Wien, mit freundlicher Unterstützung von Claude Code (Anthropic).

**Freie Software:** Code unter [AGPL-3.0-or-later](LICENSE), Dokumentation unter [CC BY-SA 4.0](LICENSE-DOCS).
Jeder darf sie nutzen, verändern und weitergeben, mit Namensnennung (siehe [NOTICE](NOTICE)); Weiterentwicklungen
müssen unter derselben Lizenz öffentlich bleiben, auch wenn sie nur als Webdienst betrieben werden.

Schlankes PHP (8.1+) mit MySQL/MariaDB, ohne Framework und ohne Composer.
Benötigte PHP-Erweiterungen: pdo_mysql, curl, openssl, mbstring, zip, zlib.

## Installation ohne SSH (Webhosting)

Nötig: PHP 8.1+, eine leere MySQL/MariaDB-Datenbank, Datei-Upload (FTP/SFTP/Dateimanager), HTTPS.

1. `config.sample.php` nach `config.php` kopieren und ausfüllen (Datenbank, `base_url`, API-Zugänge,
   `app_key`). Den `app_key` zusätzlich im Passwortmanager speichern.
2. Alle Dateien hochladen (`tools/` und `bin/` sind nicht nötig). Versteckte `.htaccess`-Dateien mitnehmen.
   Am besten das Webverzeichnis auf `public/` legen. Geht das nicht, den ganzen Ordner ins Webverzeichnis
   laden; die `.htaccess` leitet dann auf `public/` um. `base_url` ist die Adresse ohne `/public`.
3. `https://…/install.php` aufrufen: legt Tabellen und Admin an.
4. **`install.php` vom Server löschen.**
5. Admin → **Systemtest**: Datei-Schutz prüfen, Modelle abrufen, Probespiel erzeugen.

Ein Dauerprozess ist nicht nötig: Solange eine Teamseite offen ist, stößt sie die Warteschlange an.
Optional kann ein Cronjob die im Systemtest angezeigte Adresse jede Minute aufrufen.

**Update:** neue Dateien hochladen (`config.php` behalten), `install.php` mit dem `app_key` ausführen, wieder löschen.
**Wiederherstellen:** neue Datenbank, dieselbe `app_key`, in `install.php` unter „Backup einspielen“.
**Backup:** nach jedem Workshop im Admin herunterladen.

## Installation mit Serverzugang (optional)


1. Datenbank anlegen und `schema.sql` importieren:
   `mysql minigame < schema.sql`
2. `config.sample.php` nach `config.php` kopieren und ausfüllen.
3. Webserver-Wurzel auf `public/` legen. Nur dieser Ordner darf erreichbar sein.
4. Admin anlegen: `php bin/create-admin.php mail@example.at`
5. Worker dauerhaft starten: `php bin/worker.php`

Ohne laufenden Worker bleiben alle Anfragen offen.

### systemd (`/etc/systemd/system/minigame-worker.service`)

```ini
[Unit]
Description=Minigame KI-Worker
After=network-online.target mariadb.service

[Service]
User=www-data
WorkingDirectory=/var/www/minigame
ExecStart=/usr/bin/php bin/worker.php
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

`systemctl enable --now minigame-worker`

## Mehrere API-Zugänge

Unter `ai.endpoints` in `config.php`. **Jede Session bekommt beim Beitritt fix einen Zugang und bleibt
dort.** Zugeteilt wird so, dass die Sessions je Workshop im Verhältnis zu `weight` verteilt sind.
Rate-Limit und Parallelität gelten je Zugang. Bei 401/402/403 pausiert ein Zugang 5 Minuten, bei 429
eine Minute, nach drei Fehlern in Folge 2 Minuten. Wartende Anfragen scheitern nach `max_attempts`
Versuchen. Automatisch wird keine Session verschoben. Ist ein Kontingent erschöpft, kann die Leitung
im Admin einzelne oder alle Sessions umziehen; der Verlauf bleibt vollständig erhalten. Beide Zugänge
brauchen das Workshop-Modell.

Nach Änderungen an `config.php` den Worker neu starten.

**Update von 0.2:** Worker anhalten, Backup, `mysql minigame < migrate-0.3.sql`, Dateien ersetzen,
`config.php` um `ai.endpoints` ergänzen, Worker starten.

## Export

Im Admin je Workshop oder für alles als ZIP: `index.html` als Übersicht, je Chat `chat.html`,
`chat.md`, `chat.json` und alle Spielversionen. Zugangscodes sind nicht enthalten.

## Backup und Wiederherstellung

Ein Backup enthält die ganze Datenbank, verschlüsselt mit dem `app_key`. **Den `app_key` getrennt
sichern (z. B. im Passwortmanager). Ohne ihn ist das Backup wertlos.** `config.php` ist nicht enthalten.

- Sofort: Knopf „Backup jetzt herunterladen“ im Admin.
- Nächtlich per cron, als eigener Benutzer mit Schreibrecht auf den Backup-Ordner:

```
30 2 * * * cd /var/www/minigame && php bin/backup.php >/dev/null
45 2 * * * rsync -a /var/www/minigame/backups/ backup@zweitserver:minigame/
```

Wiederherstellen in eine neue Datenbank:

```bash
mysql minigame < schema.sql
php bin/restore.php backups/minigame-JJJJMMTT-HHMMSS.mgbak      # --force überschreibt Daten
```

Dabei den Worker anhalten.

## Lokal testen ohne Uni-API

In `config.php`: `base_url` = `http://127.0.0.1:8080`, `base_url` jedes Zugangs = `http://127.0.0.1:8099`,
`client_id` und `client_secret` beliebig, aber nicht leer (je Zugang in `ai.endpoints`). Dann in drei Terminals (Linux/WSL):

```bash
PHP_CLI_SERVER_WORKERS=12 php -S 127.0.0.1:8099 tools/mock-api.php
PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8080 -t public
php bin/worker.php
```

Admin: `http://127.0.0.1:8080/admin.php`

## Sicherheit

- KI-generiertes HTML wird nur mit `Content-Security-Policy: sandbox` ausgeliefert und läuft im
  iframe ohne `allow-same-origin`. Ein Spiel kann den eigenen Rahmen aber auf eine andere Adresse
  weiterleiten. Heruntergeladene Dateien laufen ohne diese Isolation.
- Wiedereinstiegs-Links enthalten das Zugangstoken. Im Webserver-Log die Query-Strings für
  `index.php` nicht protokollieren.
- API-Zugangsdaten stehen nur in `config.php`.

## Stand

Fertig: Workshops, Zustimmungs-Checkbox, Beitritts- und Wiedereinstiegs-QR, Chat, Spielversionen,
Warteschlange mit Rate-Limit, Chat sperren, Workshop pausieren, ZIP-Export, Backup und Wiederherstellung.

Offen: Löschen, weitere Chats je Team,
Live-Aktualisierung im Admin, Schutz gegen Login-Rateversuche über die Verzögerung hinaus.

## Tailored AI (ab 0.5.0)

Pro Workshop und API-Zugang legt die Plattform automatisch eine Tailored AI an (Name `GB-<Workshop-Nr>-<Titel>`).
Ihr Systemprompt = feste Basisinstruktion (`BASE_PROMPT` in `src/ai.php`, Jugendschutz und Format) + Instruktion der Workshop-Leitung.
Zusammen höchstens 2000 Zeichen, der Workshop-Editor zeigt das Limit an.

- Beim Speichern eines Workshops wird angelegt oder per PUT aktualisiert. Vor jeder Anfrage prüft die Warteschlange den Hash und gleicht bei Bedarf ab.
- Chats senden `tailoredAiId`. Schlägt Anlegen/Abgleich fehl (z. B. Berechtigung `USE_API_TAILORED_AI` fehlt), gilt 60 s lang der Rückfall: Regeln stehen in der ersten Nachricht.
- Ist die TAI bei der API verschwunden (404), wird sie automatisch neu angelegt und die Anfrage wiederholt.
- Admin > Workshop: Tabelle je Zugang, „Jetzt abgleichen“, „Tailored AIs löschen“. Systemtest: Tailored-AI-Test und „Verwaiste Tailored AIs löschen“.
- Ausschalten: `'use_tailored_ai' => false` in `config.php`. Das Backup enthält die Tabelle `workshop_ai` nicht, die TAIs entstehen nach einer Wiederherstellung neu.
- Update bestehender Installationen: `install.php` ausführen (legt `workshop_ai` an), neue Dateien hochladen.

## Admin-Navigation und Verbrauchsanzeige (ab 0.6.0)

- Feste Leiste oben: Workshops, Statistik, Systemtest, Sichern, Abmelden. Im Workshop Reiter: Übersicht, Einstellungen, KI und Zugänge, Statistik.
- Budget ist das Anfragenlimit je Team („Anfragen je Team“ in den Workshop-Einstellungen). Tokens werden nur angezeigt, es gibt kein Token- oder Kostenbudget.
- Team-Chat: Balken „Anfragen x von y“ mit Verbrauch in Tokens; wird gelb bei 20 % Rest, rot und gesperrt bei 0.
- Admin: derselbe Balken je Team (Übersicht) und im Chat-Verlauf, dazu Tokens je Antwort.

## HTML-Editor (ab 0.7.0)

Pro Workshop einstellbar („Arbeitsweise der Teams“): Chat und HTML-Editor (Standard), nur Chat oder nur Editor ohne KI.

- Im Team-Fenster schaltet „Chat | Code“ um. „Speichern und starten“ (oder Strg+S) legt eine neue Spielversion an (im Versionswähler „von Hand“), die Vorschau startet neu.
- Die KI bekommt bei der nächsten Nachricht automatisch den aktuellen, auch von Hand geänderten Code.
- Konflikte: Wurde zwischenzeitlich eine neuere Version gespeichert (KI oder anderes Gerät), wird nicht überschrieben, das Team lädt neu. Während die KI arbeitet, ist Speichern gesperrt.
- Handversionen zählen nicht gegen das Anfragenlimit, höchstens 400 KB je Version und 300 Versionen je Chat.
- Update bestehender Installationen: `install.php` ausführen (neue Spalten `workshops.edit_mode`, `artifacts.source`, `artifacts.message_id` darf leer sein).

## Einstellungen: Name, Organisation, Farben (ab 0.8.0)

Admin > Einstellungen: Name der Anwendung (Vorgabe „Minigame-Workshop“), Organisation (Vorgabe leer), Adresse des Quellcodes und vier Farben (Haupt-, Leisten-, Hintergrund- und Schriftfarbe). Der Name steht im Seitentitel und in der Admin-Leiste, Name und Organisation in der Fußzeile und im Kopf des Team-Chats. Die Schriftfarbe auf Knöpfen wählt die Plattform automatisch (weiß oder dunkel). Zu geringer Kontrast wird beim Speichern abgelehnt. Die Farben kommen als Stylesheet (`index.php?r=theme`), die Einstellungen sind Teil des Backups. Update: `install.php` ausführen (neue Tabelle `settings`).

## OpenAI und Azure OpenAI als Zugänge (ab 0.9.0)

Neben der Uni-API (`type` `uai`, Vorgabe) gibt es die Typen `openai` (OpenAI direkt und kompatible Server) und `azure`
(Azure OpenAI). Beispiele stehen auskommentiert in `config.sample.php`. Schlüssel und Preise stehen in `config.php`.

- **Zuteilung:** Gewicht, feste Session-Bindung, Umziehen, Pausen und Warteschlange gelten für alle Typen. Die Leitung
  hakt im Workshop (Bearbeiten) die erlaubten Zugänge an. **Ohne Auswahl nutzt ein Workshop nur die Uni-Zugänge.**
  Wird die Auswahl später eingeschränkt, ziehen Sessions an nicht mehr erlaubten Zugängen automatisch um.
- **Systemprompt:** OpenAI/Azure erhalten Basisinstruktion und Instruktion als echte Systemnachricht (keine Tailored AI).
  Die Grenze von 2000 Zeichen gilt nur, wenn ein Uni-Zugang erlaubt ist, sonst sind 8000 Zeichen möglich.
- **Modellnamen:** Das Workshop-Modell wird je Zugang über `model_map` übersetzt, sonst gilt `default_model`, sonst der
  Name selbst. Bei Azure ist der Wert der Bereitstellungsname (deployment). Das tatsächlich benutzte Modell steht an
  jeder Antwort und bestimmt den Preis in der Statistik.
- **Azure:** Mit `api_version` die klassische Adresse `/openai/deployments/<name>/chat/completions?api-version=…`,
  ohne `api_version` die neue Schnittstelle `/openai/v1/`. Authentifizierung per Header `api-key`.
- **Token-Parameter:** Automatisch `max_completion_tokens` plus `reasoning_effort` für `gpt-5*` und `o*`, sonst
  `max_tokens`. Pro Zugang überschreibbar mit `token_param` (`auto`, `max_tokens`, `max_completion_tokens`, `none`) und
  `reasoning` (`true`/`false`, wichtig, wenn Azure-Bereitstellungen beliebige Namen haben).
- **Fehler:** 429 mit `insufficient_quota` (Guthaben leer) pausiert den Zugang 15 Minuten und lässt die Anfrage warten,
  bis die Leitung umzieht. Normale Rate-Limits pausieren eine Minute. Der Inhaltsfilter von Azure liefert eine freundliche
  Antwort statt eines Fehlers.
- **Preise und Guthaben:** Die Anbieter nennen keine Preise per API. `prices` je Modell in USD je 1 Mio. Tokens
  (`['in' => 2.5, 'out' => 10.0]`); ohne Eintrag zeigt die Statistik „kein Preis“ und rechnet nicht. `credit` und die
  Monatsrechnung funktionieren wie bei der Uni-API (Schätzung).
- **Systemtest:** Modelle abrufen, Probespiel und Regelbruch-Versuch auch für OpenAI/Azure.
- **Datenschutz:** OpenAI und Azure sind andere Anbieter als die Uni. Vor dem Einsatz mit Schülerinnen und Schülern
  klären und den Zustimmungstext des Workshops entsprechend anpassen.

**Update von 0.8:** Dateien ersetzen, `install.php` einmal ausführen (neue Spalten `workshops.endpoints`, `messages.model`),
Worker neu starten.

## Lizenz, Namensnennung und Verantwortung

- **Lizenz:** AGPL-3.0-or-later (Datei `LICENSE`). Wer eine veränderte Version betreibt, muss deren Quellcode allen Nutzerinnen und Nutzern
  zugänglich machen (Admin > Einstellungen > Adresse des Quellcodes) und die Namensnennung beibehalten (`NOTICE`).
  Die Seite `index.php?r=about` und der Fußzeilen-Link „Lizenz und Quellcode“ gehören zur Namensnennung und dürfen nicht entfernt werden.
- **Namen und Logos** der Universität Wien und anderer Organisationen sind nicht mitlizenziert. Die Standardwerte sind neutral.
- **Drittkomponenten:** siehe `THIRD-PARTY-NOTICES` (qrcode-generator, MIT).
- **Verantwortung der Betreiber:** Datenschutz, Einwilligung der Teilnehmenden (bei Minderjährigen auch der Erziehungsberechtigten), Jugendschutz und
  die Wahl der KI-Anbieter müssen vor dem Einsatz selbst geklärt werden. Die Basisinstruktion ist ein Hilfsmittel ohne Garantie. Es gibt keine Gewährleistung.
- Sicherheit: `SECURITY.md`. Mitwirken: `CONTRIBUTING.md`. Änderungen: `CHANGELOG.md`.
