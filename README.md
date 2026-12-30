# StudSphere

Lokale Datenbank für Klemmbausteine und Sets mit PHP und MariaDB 10.

## Einrichtung

1. Kopieren Sie die Projektdateien in Ihren Webserver-Ordner und verwenden Sie den Root-Ordner als Webroot.
2. Öffnen Sie im Browser `index.php`. Ohne gültige DB-Konfiguration leitet die Anwendung automatisch zu `setup.php` weiter.
3. Der Setup-Assistent führt Sie durch 7 Schritte: DB-Zugangsdaten prüfen, Datenbankstruktur anlegen, Admin-Konto erstellen, optional einen normalen Benutzer anlegen, Rebrickable-Daten herunterladen und importieren (Rebrickable-API-Key optional hier eintragen), Bilder für Sets/Minifigs/Teile herunterladen (überspringbar), Setup-Datei entfernen.
4. Danach ist die Anwendung unter `index.php` einsatzbereit.

## Funktionen

- Benutzerregistrierung und Login
- Geführter Setup-Assistent (DB, Admin, Benutzer, Datenimport, Bilder) bei erster Verwendung
- Vollständiges Rebrickable-Datenmodell (Themes, Farben, Teile, Sets, Elemente, Minifigs, Inventare, …)
- Automatischer Download und Import der aktuellen Rebrickable-CSV-Dumps (GZIP/ZIP) mit Fortschrittsanzeige, in kleine Anfragen zerlegt (siehe „Shared Hosting" unten)
- Automatischer Bilder-Download für Sets, Minifigs und Teile nach `public/images/`, mit Deduplizierung über den Dateinamen und Option zum erzwungenen Neu-Download bereits vorhandener Bilder — sowohl im Setup-Assistenten als auch später über die Einstellungen
- Manueller CSV-Import einzelner Dateien über das Dashboard
- Einstellungsseite mit Zeitstempeln der letzten Datenaktualisierung und Rebrickable-Verbindungseinstellungen
- Mehrsprachigkeit (Deutsch/Englisch) über `src/i18n.php` und `lang/*.php`

## Shared Hosting

StudSphere ist so gebaut, dass es auch auf Hostern ohne Zugriff auf die PHP-Konfiguration (z. B. 1&1/IONOS, Strato) läuft:

- Der Rebrickable-Import und der Bilder-Download laufen über eine im Browser laufende Tick-Schleife: jeder einzelne HTTP-Request erledigt nur ein kleines, zeitlich begrenztes Stück Arbeit (ein Downloadblock, eine Batch-Import-Runde, ein paar Bilder), sodass kein einzelner Request an ein serverseitiges Zeitlimit stößt. Der Fortschritt wird serverseitig in der PHP-Session gehalten, sodass ein Neuladen der Seite den Vorgang fortsetzt statt neu zu starten.
- Heruntergeladene CSV-Dateien und das Import-Logfile landen in `storage/rebrickable/` (durch `.htaccess` vor direktem Web-Zugriff geschützt), nicht im System-Temp-Verzeichnis, da dieses auf manchen Hostern zwischen Anfragen nicht persistent ist.
- Bilder landen in `public/images/{tabelle}/{shard}/dateiname.jpg` (bewusst innerhalb des Webroots, damit sie im Browser angezeigt werden können). Der zweistellige `shard`-Ordner (erste 2 Hex-Zeichen aus dem MD5-Hash des Dateinamens, 256 mögliche Ordner) verhindert, dass ein einzelnes Verzeichnis bei Tabellen wie `inventory_parts` auf zehntausende Dateien anwächst — viele Shared-Hosting-Dateisysteme werden bei so großen Einzelverzeichnissen spürbar langsam oder haben harte Limits.
- Wurden vor Einführung des Shardings bereits Bilder flach heruntergeladen, sortiert `php src/migrate_image_shards.php` (einmalig, per CLI) sie verschiebend in die Shard-Struktur um und aktualisiert die Datenbankpfade, ohne alles erneut von Rebrickable laden zu müssen. Idempotent — mehrfaches Ausführen ist unbedenklich.

## Cronjob (optional)

Der BrickLink-Teilepreis-Sync (`src/bricklink_prices.php`, `stepBricklinkPartPriceSync()`) läuft
standardmäßig als Web-Cron: bei jedem Seitenaufruf wird geprüft, ob eine gedrosselte Abfrage
fällig ist (siehe „Shared Hosting" oben — genau dasselbe Prinzip). Auf einer VPS mit
Root-/Crontab-Zugriff kann zusätzlich ein echter Cronjob eingerichtet werden, der denselben
Tick öfter anstößt, damit er nicht auf zufällige Seitenaufrufe angewiesen ist:

```
* * * * * /usr/bin/php /pfad/zu/studsphere/bin/bricklink_part_price_sync.php >/dev/null 2>&1
```

Das ist optional — Web-Cron und Cronjob teilen sich denselben Drossel-Zustand (Zeitstempel in
`app_settings`, plus ein Datenbank-Lock gegen Überlappung), verdoppeln sich also nicht
gegenseitig, wenn beide aktiv sind. Ein- und ausschaltbar über die Einstellungen-Seite,
unabhängig davon, ob der Cronjob eingerichtet ist oder nicht.

## Sortiermaschinen-API

Eine Sortiermaschine (Sorter-v2) bucht einsortierte Teile live in StudSphere ein. Unter **Einstellungen → Sortiermaschinen** (nur für Admins) wird je Maschine ein API-Schlüssel erzeugt. Er wird nur einmal angezeigt, gespeichert wird nur sein SHA-256-Hash. Auf derselben Seite steht die Adresse, die in der Maschine eingetragen wird.

Mit dem Schlüssel legt die Maschine ein Lager mit ihrem Namen an, darunter `BIN-Storage` mit einem Unterlager je Behälter (`L1-S1-B1`, …) und `ZIP-Storage`. Wird ein Behälter mit Inventar-Bon geleert, entsteht unter `ZIP-Storage` ein Lager mit der Bonnummer (`ZIP0004`), und der Inhalt des Behälters wird dorthin umgebucht. Ohne Bon wird der Bestand des Behälters auf null gesetzt. Alle Buchungen laufen über die normalen Lagerfunktionen (`src/storage.php`) und erscheinen in den Lagerbewegungen unter dem Benutzer, der den Schlüssel erzeugt hat, mit „Sorter <Name>“ als Vermerk.

Schnittstelle: `api/sorter.php` mit `Authorization: Bearer <Schlüssel>`, als Ausweichweg `X-Api-Key`, falls der Hoster den Authorization-Header nicht an PHP weiterreicht.

- `GET ?action=hello`: welcher Schlüssel, ob er schon eingerichtet ist.
- `POST ?action=setup`: `{machine_id, sorter_name, stream_id, bins}`. Bindet den Schlüssel an die Maschine und legt die Lager an.
- `POST ?action=ops`: `{stream_id, condition, ops: [{seq, type, ...}]}` mit `type` `add`, `set`, `clear` oder `to_zip`.

Die Maschine nummeriert ihre Vorgänge fortlaufend. StudSphere merkt sich je Schlüssel die letzte angewendete Nummer, deshalb zählt ein erneut gesendeter Stapel nur einmal. Farben werden über `colors.bricklink_color_id` zugeordnet. Teile werden der Reihe nach gesucht über `parts.bricklink_part_id`, `part_num`, `ldraw_id` und eine Rückfrage bei Rebrickable (API-Key nötig, höchstens 5 Abfragen je Anfrage; die Antworten werden in `app_settings` gemerkt, Fehlanzeigen einen Tag lang). Findet das nichts, werden die optionalen `alt`-Nummern der Maschine probiert; so zugeordnete Teile stehen mit Hinweis in der Lagerbewegung und in der Antwort unter `hinted`. Unbekannte Paare werden übersprungen und unter `unmapped` (mit `missing`: `part`, `color` oder `both`) zurückgemeldet.

## Weiteres

- Der Rebrickable-API-Key wird über den Setup-Assistenten oder die Einstellungen gesetzt und in der Tabelle `app_settings` gespeichert (nicht in `src/config.php`)
- **Sammlungsanalyse** (Menü *Meine Bauteile*, `?page=collection_stats`): Kennzahlen der losen Teile (Teile, Lots = Teil + Farbe, Teileformen, Farben, Lagerorte, Sets, Minifiguren), Wert laut BrickLink-Preis-Cache, Lots nach Preisklasse und Stückzahl, häufigste Farben und eine Einordnung als BrickLink-Shop (Lots ab 0,20 € je Teil, Größenklasse nach Forum-Faustregel). Code: `src/collection_stats.php`.
- ZIP-Beutel der Sortiermaschine (Lagerort `ZIP-Storage/ZIPnnnn`) haben auf der Lagerseite den Button **Einlagern**. Er zeigt eine Tabelle mit einem Teil pro Zeile (Bild, Teilenummer, Lagerort, Menge, BrickLink-Preis). Als Lagerort sind die Orte vorausgewählt, an denen das Teil schon liegt. Fehlt es noch im Lager, wählt man einen Ort aus allen regulären Lagerorten. Jede Zeile hat eine Checkbox: nur angehakte Zeilen mit Lagerort werden eingelagert, alle anderen bleiben unverändert im Beutel. Die Menge ist die tatsächlich gezählte. Weicht sie vom Beutel ab, wird der Bestand im Beutel korrigiert (Protokoll: Zählkorrektur), und die Zeile verlässt den Beutel komplett, ein Fehl- oder Mehrbestand bleibt nicht zurück. Menge 0 entfernt die Zeile ohne Einlagern. Ein leerer Beutel wird automatisch gelöscht (`removeEmptyZipBags()`), egal wodurch er leer wurde (eingelagert, Teile gelöscht ...); geprüft beim Laden des Lagerexplorers und beim Öffnen des Beutels. Code: `src/zip_bags.php`.
- Anfragen an die Rebrickable-API sind auf 60 pro Stunde begrenzt (gleitendes Fenster über alle Aufrufer: Import, Teile-Nachschlagen, Sortiermaschine). Die Zeitpunkte stehen in `app_settings` unter `rebrickable_api_calls`. Ist das Limit erreicht, bricht der Aufruf mit einer Meldung samt Wartezeit ab. CSV-Downloads und Bilder vom CDN zählen nicht mit. Die Konstante `REBRICKABLE_API_HOURLY_LIMIT` steht in `src/rebrickable.php`.
- `src/config.php` enthält ausschließlich die MariaDB-Verbindungsdaten. Die Datei ist bewusst **nicht** in Git enthalten (siehe `.gitignore`) und wird vom Setup-Assistenten beim ersten Durchlauf erzeugt — `src/config.example.php` ist die getrackte Vorlage. Dadurch überschreibt ein `git pull`/Überkopieren neuer Projektdateien nie die echten Zugangsdaten.

## Datenbankschema

Die Tabellen werden zur Laufzeit von `installDatabase()` in `src/setup.php` angelegt (Single Source of Truth).
`db/schema.sql` dokumentiert denselben Stand zum Nachlesen/Referenzieren außerhalb von PHP — bei Schemaänderungen bitte beide Stellen synchron halten.

## Lizenz

Alle Rechte vorbehalten, siehe [LICENSE](LICENSE). Das Repository ist öffentlich einsehbar und darf für den privaten, nicht-kommerziellen Gebrauch heruntergeladen und betrieben werden — Kopieren, Forken, Weiterverbreiten und kommerzielle Nutzung sind ohne Zustimmung des Rechteinhabers nicht gestattet.
