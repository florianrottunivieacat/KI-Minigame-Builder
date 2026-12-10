# Sicherheit

## Schwachstellen melden
Bitte meldet Sicherheitslücken **nicht öffentlich** als Issue, sondern vertraulich an die Betreuer des Projekts
(Kontaktadresse bitte hier eintragen: `security@example.org`). Wir antworten in der Regel innerhalb weniger Tage.
Bitte nennt Version, Schritte zum Nachstellen und mögliche Auswirkungen.

## Hinweise für Betreiber
- Nur den Ordner `public/` über den Webserver ausliefern (oder die mitgelieferte `.htaccess` verwenden).
- `install.php` nach der Einrichtung **löschen**, `config.php` nie veröffentlichen, `app_key` geheim halten.
- Backups (`.mgbak`) enthalten alle Daten, sind aber mit dem `app_key` verschlüsselt: Schlüssel und Backups getrennt aufbewahren.
- Das von Teams erzeugte HTML läuft isoliert (`sandbox`, eigene Content-Security-Policy). Diese Header nicht entfernen.
- Datenschutz, Einwilligung und die Wahl der KI-Anbieter (Uni-API, OpenAI, Azure OpenAI) liegen in der Verantwortung der Betreiber.
  Die Basisinstruktion zum Jugendschutz ist ein Hilfsmittel, keine Garantie.
