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

- ALL-01: HPOS-/Block-Deklarationen vervollständigt. Ein Versionsheader allein gilt nicht als Kompatibilitätsnachweis; das Produktionsprofil prüft WordPress 7.1.5/WooCommerce 11.3.1.
- ALL-02: Syntax-/Domänentests umfassen zusätzlich PHP 8.5/8.6. Die bisherigen Mindestversionen bleiben zunächst erhalten; eine Anhebung ist eine gesondert anzukündigende inkompatible Änderung.
- CI-01: Wöchentlicher Kompatibilitätslauf auf main, zusätzlich zu Pull Requests und manuellem Start.
- CI-02: Releaseprüfungen installieren das tatsächlich erzeugte versionierte Paket; Veröffentlichung hängt von bestandenen Prüfungen ab.
- CI-03: Festes Produktionsprofil, Minimum, aktuelles/neues PHP, Latest und WordPress-Vorabprofil. CPT und HPOS werden getrennt geprüft; ausgeführte Versionen stehen im Jobprotokoll.

## Sicherheit und Grenzen

Die Verschlüsselung gespeicherter API-Schlüssel schützt einen isolierten Datenbankabzug. Wer Datenbank und WordPress-Salts bzw. den gesamten Host besitzt, kann die Schlüssel weiterhin entschlüsseln. Bei Salt-Wechsel müssen sie neu eingegeben werden; fehlerhafte Entschlüsselung verwendet keinen unlesbaren Wert als Schlüssel. Konstanten in wp-config.php bleiben eine unterstützte Bereitstellungsoption.

Google-Routes-Schlüssel zusätzlich im Google-Projekt auf die tatsächlich benötigte API und, wo möglich, Server-IP beschränken. Quoten und Budgetbenachrichtigungen im Google-Projekt konfigurieren; eine Budgetbenachrichtigung ist keine garantierte harte Kostensperre.

Historische Bestellmetadaten werden bei optionaler Datenbereinigung erhalten. Transients in einem externen Cache laufen nach ihrer bestehenden TTL aus; fremde Cache-Inhalte werden nicht pauschal gelöscht.

## Prüfnachweis

Lokale Syntax-/Fach-/DOM-/Paketprüfungen und GitHub-Integrationsprüfungen werden getrennt dokumentiert. Der vollständige Abschlussnachweis folgt nach den CI-Läufen des finalen Commits. Noch laufende oder fehlende Prüfungen gelten nicht als bestanden.
