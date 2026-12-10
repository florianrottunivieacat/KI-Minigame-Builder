# Mitwirken

Beiträge sind willkommen: Fehlerberichte, Verbesserungen, Übersetzungen, Dokumentation.

- **Lizenz:** Mit einem Beitrag stimmst du zu, dass er unter **AGPL-3.0-or-later** (Code) bzw. **CC BY-SA 4.0** (Dokumentation) steht.
  Bitte füge nur Code ein, den du selbst geschrieben hast oder der eine kompatible Lizenz hat (dann in `THIRD-PARTY-NOTICES` aufnehmen).
- **Herkunft:** Bestätige per `Signed-off-by` im Commit (Developer Certificate of Origin, `git commit -s`), dass du das Recht zur Einreichung hast.
- **Stil:** Schlankes PHP ohne Framework und ohne Composer, kein Inline-JavaScript und kein Inline-CSS (Content-Security-Policy), PDO mit Platzhaltern, Ausgaben mit `e()`.
- **Tests:** Mit `tools/mock-api.php` lässt sich alles ohne echte API prüfen (siehe README). Bitte Änderungen an Warteschlange, Zugängen und Backup mit einem Durchlauf absichern.
- **Sicherheitslücken** bitte nicht öffentlich melden, siehe `SECURITY.md`.
- **Weiterentwicklungen müssen öffentlich bleiben** (AGPL-3.0): Wer einen Fork betreibt, stellt dessen Quellcode allen Nutzerinnen und Nutzern bereit.
