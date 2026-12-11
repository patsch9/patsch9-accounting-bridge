# Umsetzung des Reviews vom 01.12.2026

Releaseziel: 2026.12.1. Kein Release-Tag und keine produktive Veröffentlichung wurden durch diese Implementierung ausgelöst.

## Vorgehensweise

Ausgangsstand des main-Branches dokumentiert, vorhandene Prüfungen ausgeführt und den Originalbericht jeder Korrektur zugrunde gelegt. Änderungen erfolgen in einem eigenen Branch. Fachliche Schutzmechanismen werden serverseitig durchgesetzt.

## Finding-Zuordnung

| Finding | Umsetzung | Validierung |
| --- | --- | --- |
| AB-01 | Zahlungstrigger mit den Modi Zahlung vor Ort / alle erlaubten Zahlungsarten / nur Bestellstatus. Standard ist Zahlung vor Ort; Zahlungsartenfilter und Queue-Deduplizierung bleiben wirksam. | tests/test-review-20261201.php; tests/test-plugin-family.php |
| AB-02 | AES-256-GCM mit frischem Nonce, authentifizierter Bindung an Option und WordPress-Salts; Migration bestehender Datenbankwerte. Konstante behält Vorrang. | tests/test-review-20261201.php |
| AB-03 | HTTP 429 kehrt sofort mit retry_after zurück. next_attempt_at berücksichtigt Retry-After und exponentiellen Backoff; unklare POST-Fehler bleiben gesperrt. | tests/test-review-20261201.php |
| AB-04 | Data Store und Metadaten nach Remote-POST ausdrücklich neu lesen. Stornierungen werden durch eine ausgleichende Gutschrift-Queue behandelt. | tests/test-review-20261201.php |

## Gemeinsame Findings

- ALL-01: HPOS-/Block-Deklarationen vervollständigt; WC tested up to nach erfolgreicher Prüfung auf 11.3.1 aktualisiert. Das Produktionsprofil prüft WordPress 7.1.5/WooCommerce 11.3.1.
- ALL-02: Syntax-/Domänentests umfassen zusätzlich PHP 8.5/8.6. Die bisherigen Mindestversionen bleiben zunächst erhalten; eine Anhebung ist eine gesondert anzukündigende inkompatible Änderung.
- CI-01: Wöchentlicher Kompatibilitätslauf auf main, zusätzlich zu Pull Requests und manuellem Start.
- CI-02: Releaseprüfungen installieren das tatsächlich erzeugte versionierte Paket; Veröffentlichung hängt von bestandenen Prüfungen ab.
- CI-03: Festes Produktionsprofil, Minimum, aktuelles/neues PHP, Latest und WordPress-Vorabprofil. CPT und HPOS werden getrennt geprüft; ausgeführte Versionen stehen im Jobprotokoll.

## Sicherheit und Grenzen

Die AES-GCM-Verschlüsselung schützt einen isolierten Datenbankabzug. Mit Datenbank und WordPress-Salts bzw. Zugriff auf den gesamten Host lassen sich die Schlüssel weiterhin entschlüsseln. Bei Salt-Wechsel müssen sie neu eingegeben werden; ein Entschlüsselungsfehler verwendet keinen beschädigten Wert als API-Schlüssel. Die Konstante in wp-config.php behält Vorrang. Unklare POST-Transportfehler werden weiterhin manuell geprüft, damit keine doppelten Rechnungen entstehen.

## Prüfnachweis

- Native PHP-Syntax-/Fachprüfungen PHP 8.2–8.6, frischer gettext-Abgleich und strikter Plugin Check bestanden.
- Echte WordPress-/MariaDB-Tests prüfen Zahlungstrigger, Zahlungsartenfilter, Queue-Deduplizierung, verschlüsselte Speicherung, HTTP 429 ohne Worker-Wartezeit und Stornierung während eines API-Schreibzugriffs.
- Gemeinsamer Test aller vier Plugins in CPT und HPOS: Pflichtbestätigung, Abholtermin, Zahlung vor Ort, genau ein Rechnungsvorgang, Mietkaution, Teilrückzahlung, Bestellschluss und Stornierung. Externe Rechnungs-/Mailzugriffe sind kontrolliert abgefangen.

Die [vollständige Kompatibilitätsmatrix](https://github.com/patsch9/patsch9-accounting-bridge/actions/runs/46616152495) umfasst zwölf erfolgreiche native Integrationsjobs: sechs Profile jeweils in CPT und HPOS. Profile: deklariertes Minimum, Produktion (WP 7.1.5/WC 11.3.1/PHP 8.4), PHP 8.5, PHP 8.6, Latest sowie WP 7.2-RC3. Versionsstände stehen im jeweiligen Jobprotokoll. Pull Requests verwenden anschließend das kleinere verpflichtende Produktionsprofil; die vollständige Matrix läuft wöchentlich und manuell.

Die finalen PR-Prüfungen sind im Checks-Bereich des Pull Requests nachvollziehbar. Kein Release-Tag, WordPress.org-Upload oder produktiver Shoptest wurde ausgeführt. Releaseworkflows sind so verknüpft, dass das tatsächlich versionierte Paket vor Veröffentlichung installiert, in CPT/HPOS geprüft und dem strikten Plugin Check unterzogen wird.

CI-Werkzeuge: Jeder native WP-CLI-Prüfpfad kontrolliert die tatsächlich installierte Version. Falls setup-php den Tooldownload nicht erfolgreich abgeschlossen hat, wird ausschließlich WP-CLI 2.12.0 aus dem offiziellen Release mit festgelegter SHA-256-Prüfsumme geladen. Fehler beim Download, Hash oder Versionsabgleich bleiben verpflichtend fehlschlagend.
