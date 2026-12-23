# Bildsuche und „Fotos mit …“

Fotos können Stichwörter zu Bildinhalten („Meer“, „Schnee“) und Namen von Personen tragen. Damit findet die Suche in der Reiseliste auch Reisen nach Inhalten und Personen, und die Seite „Fotos mit …“ (`#fotos`) zeigt die schönsten Fotos mit den gewählten Personen über alle Reisen, die das angemeldete Konto lesen darf.

Der Server erkennt selbst nichts. Stichwörter und Namen erzeugt ein eigenes Programm auf dem PC des Betreibers; es ist nicht Teil dieses Repositorys. Gesichtsmerkmale gehören nicht auf den Server: Er speichert je Foto nur Namen, Stichwörter und Zahlenwerte. Die hier beschriebenen Befehle senden keine Fotos an Dienste zur Bilderkennung.

## Einrichten

`api/migration-media-labels.sql` importieren oder mit einem Datenbankkonto mit CREATE-Recht im Ordner `api` ausführen:

```
php media-labels-cli.php migrate
```

Ohne diese Tabellen läuft der Server unverändert weiter; „Fotos mit …“ bleibt dann leer.

## Ablauf

Alle Befehle laufen nur auf der Kommandozeile, nie über das Web.

| Befehl | Zweck |
|---|---|
| `status` | Anzahl der Fotos, Stichwörter und Namen |
| `fetch [Anzahl] [Sekunden]` | fehlende 800-px-Vorschaubilder aus OneDrive in den Cache holen |
| `export` | Fotoliste als JSON: ID, Reise-ID, Vorschaubild vorhanden, Breite, Länge, Datum |
| `aufraeumen` | nur die von `fetch` geholten Vorschaubilder wieder löschen |
| `import-content <Datei>` | Stichwörter zu Bildinhalten übernehmen |
| `import-persons <Datei>` | Namen übernehmen |
| `import-values <Datei>` | Werte für die Rangfolge von „Fotos mit …“ übernehmen |
| `participants <Datei> [--write]` | fehlende Reiseteilnehmer zeigen, erst mit `--write` eintragen |
| `rename-participant <alt> <neu> [--write]` | einen Namen in allen Teilnehmerlisten ändern |

Die Vorschaubilder liegen in `api/cache/thumbs/<Foto-ID>-large.jpg`.

## Dateiformate

Stichwörter und Namen, je Eintrag mit einem Wert von 0 bis 1000:

```json
{"<Foto-ID>": [["Meer", 820], ["Strand", 640]]}
```

Werte: `q` ist die Bildqualität, `s` eine gemeinsame Kennung für fast gleiche Serienbilder, `p` der Wert je Person (jeweils 0 bis 1000). Zuerst die Namen übernehmen, dann die Werte.

```json
{"<Foto-ID>": {"q": 700, "s": "serie-1", "p": {"Anna": 900}}}
```

Reiseteilnehmer:

```json
{"<Reise-ID>": ["Anna", "Ben"]}
```

Ein erneuter Import ersetzt die bisherigen Einträge derselben Art für die enthaltenen Fotos.

## Verantwortung

Namen zu Fotos sind personenbezogene Daten, Gesichtserkennung verarbeitet biometrische Merkmale. Betreiber klären vorher, ob die abgebildeten Personen einverstanden sind. Wird ein Foto, eine Reise oder ein Konto gelöscht, löscht die Datenbank die zugehörigen Einträge mit.
