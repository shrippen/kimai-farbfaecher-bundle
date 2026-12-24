# Farbfächer

Kimai-2.67-Plugin (`shrippen/kimai-farbfaecher-bundle`): findet Farb-Clashes zwischen Kunden, Projekten und Tätigkeiten
und schlägt Farben vor, die sich unterscheiden und trotzdem zusammengehören. Der Name kommt vom Farbfächer, mit dem
Gestalter Farben nebeneinanderlegen.

## Funktionen

- **Übersicht** (Administration → Farbfächer):
  - Clashes nach Schwere (Hinweis, Warnung, kritisch). Gemessen wird der wahrgenommene Abstand ΔE im OKLab-Raum.
  - Wie schwer ein Clash wiegt, hängt davon ab, ob zwei Einträge in denselben Wochen gebucht werden oder in derselben Gruppe liegen.
  - Dazu eine Farbkarte (Farbton × Helligkeit), eine Übersicht nach Kunde und der Verlauf aller Änderungen.
- **Vorschlag mit Vorschau:**
  - Umfang: Clashes beheben, fehlende Farben ergänzen oder alles neu färben.
  - Strategie *zusammenhängend*: Projekte im Farbton ihres Kunden, Tätigkeiten nahe ihrem Projekt.
  - Strategie *maximal unterscheidbar*: jede Farbe möglichst weit weg von allen anderen.
  - Übernehmen per Sammelauswahl, danach 15 Minuten „Rückgängig“. Jeder Stand wird gesichert und lässt sich aus dem Verlauf wiederherstellen. „Änderungen ansehen“ zeigt dort je Eintrag, was das ändern würde. Der Verlauf zeigt 20 Stände je Seite und behält die neuesten 100; ältere löscht die nächste Farbänderung.
- **Farbschema-Datei:** alle eigenen Farben als YAML exportieren und in einem anderen Kimai importieren. Zugeordnet wird über die Namen (Kunde, Projekt, Tätigkeit); vor dem Übernehmen kommt die Vorschau mit den übersprungenen Einträgen, danach gibt es „Rückgängig“ und den Verlauf.
- **Rot-Grün-Sehschwäche** (optional): Farben müssen sich auch unter simulierter Deuteranopie und Protanopie unterscheiden.
- **Palette:** Vorschläge lehnen sich an Kimais Farbliste an (`theme.color_choices`), mit Knust also an Gruvbox. Alternativ gibt es den freien Farbraum.
- **Größe der Palette:** Optional vergibt Farbfächer nur N Farben (0 = unbegrenzt). Gewählt werden die N Farben mit dem größten gegenseitigen Abstand, bei der Kimai-Farbliste zuerst deren Farben. Weniger Farben sind deutlicher unterscheidbar, wiederholen sich aber eher.
- **Farbfeld** in Kunden-, Projekt- und Tätigkeitsformularen:
  - Freier Farbwähler statt fester Liste, Clash-Hinweise beim Tippen, Vorschläge per Klick.
  - Gilt auch für die REST-API, externe Clients können jeden Hex-Wert setzen.
- **Automatische Farbe** für neue Einträge ohne Farbe, auch über die API.
- **„Farbe sperren“** pro Eintrag: Farbfächer ändert diese Farbe nie.

Einstellungen: System → Einstellungen → Farbfächer, u. a. Clash-Schwelle (ΔE), Zeitraum für gemeinsame Nutzung, inaktive Einträge.
Berechtigung: `farbfaecher` (Admin, Super-Admin).

## Update-Hinweis

Gibt es eine neuere Version, zeigt die Übersicht einen Hinweis mit Link zur Release-Seite.

- Abgerufen wird `https://shrippen.github.io/versions.json`, ohne Parameter, höchstens einmal am Tag, auch wenn der Abruf scheitert.
- Nur im Browser von Nutzern mit dem Recht `plugins`.
- Es wird nichts geladen oder installiert.
- Abschalten: System → Einstellungen → Farbfächer → „Nach Updates suchen“.

## Voraussetzungen

Kimai 2.67 oder neuer, PHP 8.1 oder neuer.

## Installation

Das ZIP eines [Releases](https://github.com/shrippen/kimai-farbfaecher-bundle/releases) nach `var/plugins/` entpacken
oder aus dem Quellbaum kopieren. Danach als Webserver-Benutzer (Docker: `docker exec -u www-data …`):

```bash
cp -r . /opt/kimai/var/plugins/FarbfaecherBundle
bin/console kimai:reload
```

Keine Migration: Die Sperre ist ein Kimai-Meta-Feld, Einstellungen liegen in Kimais Konfiguration, Sicherungen in
`var/data/farbfaecher/`.

## Entwicklung

```bash
dev/reset.sh            # frisches Kimai 2.67 mit Beispieldaten: http://localhost:8093
dev/reset.sh --knust    # dazu das Knust-Theme aus ../Kante/kimai/knust
docker compose -f dev/compose.yaml exec --user www-data kimai \
    bin/console kimai:farbfaecher:analyze --plan clashes      # Vorschau auf der Konsole, schreibt nichts
```

Oberfläche nach [kimai-plugin-ui](https://github.com/shrippen/Kante/blob/main/kimai/kit/GUIDELINES.md) (Kit in `Resources/views/_kit/`, nur per
`kimai/kit/bin/sync.sh` aus dem Kante-Repo aktualisieren) und den Regeln von [Knust](https://github.com/shrippen/Kante/blob/main/kimai/knust/PLUGINS.md): Farbpunkte `kpu-mark`,
Schwere `kpu-tier`, Zahlen `kpu-num`, keine festen Farben außer Entitätsfarben.

## CI und Release

Beides liegt in `.github/workflows` und läuft nur auf dem GitHub-Spiegel; die CI meldet ihr Ergebnis an Gitea
(git.arianw.de) als Commit-Status `github / test`.

- **CI** (jeder Push): Strukturgrenzen (`tools/structure-check.py`), PHP-Lint 8.1–8.4, JS-Syntax, Übersetzungen reproduzierbar aus
  `dev/translations.php`, dann das Plugin-ZIP in ein frisches Kimai 2.67 mit MariaDB installieren und testen (`dev/ci.sh`:
  PHPUnit aus `dev/tests/`, Seiten, Übernehmen, Rückgängig, Wiederherstellen).
- **Release** (Tag `vX.Y.Z`): Version = `composer.json`, CHANGELOG-Abschnitt `## [X.Y.Z] — <Datum>`
  (nicht „unveröffentlicht“). Baut `FarbfaecherBundle-X.Y.Z.zip`, testet genau dieses ZIP in Kimai, legt das GitHub-Release
  mit den CHANGELOG-Notizen an und hängt das ZIP an. Das Release auf Gitea bekommt kein ZIP.

```bash
git tag v0.1.0 && git push origin v0.1.0     # Gitea spiegelt den Tag nach GitHub, dort entsteht das Release
```

`dev/ci.sh <kimai-dir> <zip>` läuft auch lokal gegen ein Kimai, das mit Dev-Paketen installiert ist (`dev/ci-kimai.sh`; `DATABASE_URL` setzen).

## Aufbau

Regeln und Schichten: [ARCHITECTURE.md](ARCHITECTURE.md).

```
GraphBuilder      Kunden, Projekte, Tätigkeiten + gemeinsame Nutzung (Zeiteinträge je Benutzer und Woche)
    │
ColorEngine       Clashes (ΔE < Schwelle, gewichtet), Kandidaten je Strategie aus ColorStyle
    │               ColorStyle: frei oder aus der Kimai-Farbliste abgeleitet (Farbtöne, Helligkeit, Sättigung)
ColorPlanner      Greedy-Zuteilung + ein Verbesserungsdurchlauf; RankingContext hält die Grundabstände
    │             inkrementell, damit auch Hunderte Einträge in Sekunden gehen
ColorWriter       schreibt Farben, sichert jeden Stand als JSON, stellt nur Unverändertes wieder her
```

## Grenzen

- In kleinen Farbpunkten sind etwa 20–30 Farben sicher unterscheidbar. Bei mehr Einträgen trennt Farbfächer die
  Paare, die zusammen genutzt werden oder nebeneinanderstehen. Der Rest bleibt als „Hinweis“.
- *Zusammenhängend* und *maximal unterscheidbar* widersprechen sich: Geschwister im selben Farbton liegen enger beieinander.
- Die Palette „Kimai-Farbliste“ ist kleiner als der freie Farbraum, dadurch bleiben eher Clashes übrig. Eine begrenzte Palettengröße verstärkt das: Bei mehr Einträgen als Farben wiederholen sich Farben, die Analyse zeigt das als Clashes.
- Farben werden direkt gespeichert, Kimais Update-Events laufen dabei nicht.
- Eine Farbschema-Datei darf höchstens 512 KB groß sein, das sind rund 5000 Farben. Ein größerer Export lässt sich nicht wieder importieren.

## Lizenz

GPL-3.0-or-later, siehe [LICENSE](LICENSE).
