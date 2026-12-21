# Issue tracker: GitHub

Init-Issues, Wayfinder-Maps, Specs und Tickets liegen als Issues in `mpetrovic-hub/backend`.
GitHub-Operationen laufen mit `gh` aus diesem Repo. Jedes Issue dieses
Matt-Pocock-Flows wird dem Projekt
[@mpetrovic-hub's Odin (Matt Pocock Flow)](https://github.com/users/mpetrovic-hub/projects/3)
zugeordnet: `gh project item-add 3 --owner mpetrovic-hub --url <issue-url>`.
Die Labels `wayfinder:*` und `ready-for-agent` werden nur für Issues dieses
Flows in Projekt #3 verwendet. GitHub-Labels selbst gelten im ganzen Repo.

## Chatnamen

Wenn ein Skill einen Codex-Chat für die Arbeit an Issues benennt, beginnt der
Chatname direkt mit der ersten bestätigten `#Nummer`. Trenne mehrere Nummern
mit ` / ` und die Bezeichnung mit `: `, etwa `#123 / #456: Bezeichnung`.
Bei einer einzelnen Nummer lautet der Chatname `#123: Bezeichnung`.
Für Folgechats derselben Runde übernimm das Thema des Wayfinders wortgetreu.
Im zugehörigen Wayfinder-Chat steht es zwischen der Nummernfolge mit `: ` und
dem abschließenden ` - Wayfinder`. Fehlt dieser Chatname, verwende die
Bezeichnung nach der Phasenangabe im Titel der zugehörigen Wayfinder-Map.
Bei ausdrücklich übersprungenem Wayfinder gilt die Bezeichnung der aktuellen Spec.
Für die Nach-Deployment-Übergabe verwende `#<aktuelles Init> / #<Checkliste>: <Thema> - Nach-Deployment`.
So folgt auf `#244: LP-Ordner nach Land und Service - Wayfinder` der Chat
`#244 / #250: LP-Ordner nach Land und Service - Nach-Deployment`.

## Issue-Titel und Labels

| Issue | Titel | Label beim Anlegen |
|---|---|---|
| Init mit `kiwi-issues-in-github-creator_v2` | `Issue <Init-Nummern> Init: <Bezeichnung>` | `init` |
| Wayfinder-Map und ihre Entscheidungs-Issues | `Issue <Init-Nummern> Wayfinder: <Bezeichnung>` | Das passende `wayfinder:*`-Label |
| Spec | `Issue <Init-Nummern> Spec: <Bezeichnung>` | Kein Bereitschaftslabel |

Der Init-Creator v2 verwendet standardmäßig Projekt #3. Eine ausdrückliche
Projektangabe beim Aufruf hat Vorrang.

Das Label `init` kennzeichnet ein Init-Issue dauerhaft. Den Fortschritt zeigt
das Feld `Status` im Odin-Projekt.

GitHub vergibt beim Anlegen die Nummer des aktuellen Init-Issues. Lies sie
an der zurückgegebenen URL aus. Prüfe bei einem bestehenden Init auch die
übergeordneten Issues in GitHub. Als `<Init-Nummern>` stehen im Titel die
bestätigten Init-Nummern vom übergeordneten bis zum aktuellen Init, jeweils
mit `#` und getrennt durch ` / `. Ein eigenständiges Init trägt z. B. `#74`,
sein untergeordnetes Init `#74 / #221`. Andere GitHub-Eltern wie das
Sammelissue #69 gehören nicht in die Nummernfolge.

Init, Wayfinder-Map und Spec derselben Runde übernehmen die gesamte
Nummernfolge und die Bezeichnung des aktuellen Init Zeichen für Zeichen.
Ersetze nur die Phasenangabe vor dem ersten Doppelpunkt. Entscheidungs-Issues
tragen dieselben Nummern und die jeweilige Frage als Bezeichnung.
Umsetzungstickets behalten kurze, auf ihre Aufgabe bezogene Titel. Die
Nach-Deployment-Checkliste heißt `Post-Deployment: <Bezeichnung>`.
Verlinke das aktuelle Init in Map und Spec. Vergleiche nach dem
Speichern Titel und Labels mit den erwarteten Werten. Setze unterbrochene
Arbeit am selben Issue fort.

## Verschachtelte Issues

Das Init bündelt die Arbeit für sein Ziel. Beim Anlegen eines neuen Issues
gilt für die native GitHub-Beziehung:

| Neues Issue | Direktes Eltern-Issue |
|---|---|
| Untergeordnetes Init | Das übergeordnete Init |
| Wayfinder-Map | Das aktuelle Init |
| Spec | Das aktuelle Init, auch bei einer Runde ohne Wayfinder-Map |
| Entscheidungsfrage | Die Wayfinder-Map dieser Runde |
| Umsetzungsticket oder Nach-Deployment-Checkliste | Die Spec dieser Runde |

Map und Spec derselben Runde sind Geschwister. Verlinke in ihren Texten das
aktuelle Init sowie in der Spec die zugehörige Map, sofern vorhanden. Bezüge
zu früheren Maps oder Specs können als fachliche Links im Text stehen.
Übersprungene Phasen bleiben ausgelassen. Blockaden werden unabhängig von
dieser Zuordnung gepflegt.

Prüfe für neue Issues den Parent anhand der tatsächlichen Issue-URL und
nach dem Verknüpfen die Beziehung in beiden Richtungen. Bei einem
unterbrochenen Anlegevorgang setze am bereits erzeugten Issue fort.
Bei mehreren Runden unter einem Init identifizieren die Links die konkrete
Map und Spec. Bleibt die Zuordnung unklar, frage vor dem Schreiben nach.

Bestehende Issues behalten ihre Hierarchie. Ältere Maps und Specs können
ohne Parent oder unter einer anderen Map bzw. Spec liegen. Ermittle ihre
Runde anhand der vorhandenen Init-, Map- und Spec-Verweise. Ein neuer
Arbeitsschritt ist kein Anlass, ältere Issues umzuhängen. Wähle für eine
Map nur deren eigene Entscheidungsfragen und für eine Spec nur deren eigene
Umsetzungstickets und Checkliste aus.

## PR-Titel für `implement-spec`

Für neue und bestehende Pull Requests gilt das Format
`PR #<Initissuenummer> / #<MainSpecIssuenummer>: <InitTitle>`.

- Die erste Nummer gehört zum obersten bestätigten Init der Runde.
- Die zweite Nummer ist die GitHub-Nummer der Spec, die dieser PR umsetzt.
- Der Text ist die unveränderte Bezeichnung des aktuellen Init nach `Init: `.
  Bei einem eigenständigen Init stammen Nummer und Text aus demselben Issue.

Für die Umsetzung der Spec #227 liefert das oberste Init #74
die erste Nummer und das aktuelle Init #221 die Bezeichnung.
Der [Pull Request #234](https://github.com/mpetrovic-hub/backend/pull/234) heißt
`PR #74 / #227: Tägliche SMS-Retention auf Variante 2 umstellen`.

Prüfe die Zuordnung anhand der GitHub-Links und der tatsächlichen Hierarchie.
Kläre Widersprüche vor der Veröffentlichung. Lies den gespeicherten Titel
auch beim Fortsetzen zurück und korrigiere Abweichungen am selben PR.

## Projektstatus und Schlussabnahme

- Beim Planungsstart setzt Wayfinder im Odin-Projekt den Status des aktuellen
  Init-Issues auf `In Progress` und liest ihn zur Kontrolle zurück. Das gilt
  bereits vor der ersten Planungsfrage, auch ohne Map. Bei einem verschachtelten
  Init wie #221 unter #74 bezieht sich dieser Schritt ausschließlich auf #221.
- Sobald `post-deployment-check` im Nach-Deployment-Chat die Bearbeitung beginnt,
  setzt der Skill ausschließlich das zugehörige Checklisten-Issue im Odin-Projekt
  auf `In Progress` und prüft den gespeicherten Wert.
- Init, Wayfinder-Map, Spec und ihre übergeordneten Issues bleiben offen
  und erhalten bis zur ausdrücklichen Schlussabnahme des jeweiligen
  Gesamtvorhabens kein `Done` in Odin. Eine begonnene Map bleibt nach
  Abnahme der Planung auf `In Progress`. Die Spec kann trotzdem starten.
- Eine bestätigte einzelne Entscheidung kann nach Dokumentation des Ergebnisses
  abgeschlossen werden. `implement-spec` setzt ein Umsetzungsticket nach
  verifiziertem Merge und Deployment auf `Done`, wenn jedes seiner Kriterien
  für genau diesen Stand belegt ist. Offene Betriebsprüfungen in einer
  eigenen Checkliste halten diese einzelnen Tickets nicht auf.
- Für die Schlussabnahme müssen Umsetzung, Code-Review, Merge, Bereitstellung
  und alle vereinbarten Nachprüfungen belegt sein, soweit sie zum Auftrag
  gehören. Bei einer Checkliste führt `post-deployment-check` die Nachweise
  zusammen und dokumentiert die ausdrückliche Entscheidung des Nutzers
  über das gesamte Vorhaben. Eine Freigabe für einen Einzelschritt gilt
  nur für diesen Schritt.
- Erst wenn alle Prüfungen belegt sind und der Nutzer den gesamten Umfang
  ausdrücklich als fertig abgenommen hat, setzt `post-deployment-check` die
  zugehörige Checkliste, Spec, Map und das aktuelle Init in Odin auf `Done`.
  Prüfe pro Issue, ob die Abnahme seinen gesamten Umfang abdeckt, und lies
  den gespeicherten Projektstatus zurück. Ohne Checkliste gilt diese Regel
  für die vorhandenen Issues im Umsetzungschat nach der Schlussabnahme.
- Übergeordnete Vorhaben mit weiteren Arbeiten bleiben offen. Eine Abnahme
  gilt nur für den ausdrücklich bestätigten Umfang. Kein automatischer
  Abschluss nach oben oder durch den PR. Das Schließen in GitHub bleibt
  eine eigene Entscheidung des Nutzers. Prüfe den Issue-Status separat.

## Veröffentlichung der Tickets

`to-spec_v2` legt die Spec ohne `ready-for-agent` an. Erst `to-tickets`
setzt das Label beim Veröffentlichen auf die Umsetzungstickets und die
Nach-Deployment-Checkliste. Sobald alle freigegebenen Tickets veröffentlicht
und verknüpft sind, setzt und prüft der Skill das Label an der GitHub-URL
der aktuellen Spec. Das Label erteilt keine Freigabe für Produktionseingriffe.

## Nativer GitHub-Issue-Typ

Ab der Wayfinder-Map erhält jedes neu angelegte Issue dieses Flows das native
Feld **Type** in der Issue-Seitenleiste. Das gilt auch für später ergänzte
Entscheidungs-Issues, Specs, einzelne Umsetzungstickets und die Checkliste
nach dem Deployment. Bestimmend ist das Ergebnis des jeweiligen Issues.

| Ergebnis des Issues | Type |
|---|---|
| Eine Frage beantworten oder eine Entscheidung treffen, etwa durch eine Wayfinder-Map, Untersuchung oder einen Prototyp | `Research` |
| Einen konkreten Fehler beheben oder die Behebung in einer Spec beschreiben | `Bug` |
| Eine neue Funktion beschreiben oder liefern | `Feature` |
| Einen abgegrenzten Arbeitsschritt erledigen, etwa Refactoring, Wartung oder Abnahme nach dem Deployment | `Task` |

Den passenden Typ beim Anlegen im GitHub-API-Feld `type` mitsenden. Bei
`gh issue create` ohne Typ-Option das soeben erstellte Issue anhand seiner
zurückgegebenen Nummer aktualisieren. Beispiel für eine Wayfinder-Untersuchung:

```sh
gh api --silent --method PATCH "repos/mpetrovic-hub/backend/issues/<Nummer>" -f type=Research
gh api "repos/mpetrovic-hub/backend/issues/<Nummer>" --jq '.type.name'
```

In allen Fällen den gespeicherten Wert am Issue auslesen und mit dem gewählten
Typ vergleichen. Bei einem Fehler am selben Issue fortsetzen und einen noch
fehlenden Typ melden. Labels und das Projektfeld namens `Type` werden unabhängig
davon behandelt.

## Grundoperationen

- Erstellen: `gh issue create --title "..." --body-file <datei>`
- Lesen: `gh issue view <nummer> --comments`
- Suchen: `gh issue list --state open` mit passenden Filtern
- Kommentieren: `gh issue comment <nummer> --body-file <datei>`
- Labels: `gh issue edit <nummer> --add-label "..."` bzw. `--remove-label`
- Schließen: `gh issue close <nummer>`; dabei gilt die Abnahmeregel in `AGENTS.md`.

**PRs as a request surface: no.**

"Publish to the issue tracker" heißt: GitHub Issue anlegen und Projekt #3
zuordnen. "Fetch the relevant ticket" heißt: das betreffende GitHub Issue lesen.

## Wayfinder

- Die Map ist ein Issue mit `wayfinder:map`; Entscheidungen sind Sub-Issues
  mit `wayfinder:research`, `wayfinder:prototype`, `wayfinder:grilling` oder
  `wayfinder:task`.
- Sub-Issues werden über die GitHub-API verknüpft; falls das nicht verfügbar
  ist, über eine Aufgabenliste in der Map und `Part of #<map>` im Kind-Issue.
- Blockaden verwenden native GitHub-Issue-Abhängigkeiten; falls das nicht
  verfügbar ist, `Blocked by: #<nummer>` im Issue.
- Als Nächstes wird das erste offene, nicht zugewiesene Entscheidungs-Issue
  dieser Map ohne offene Blockade bearbeitet. Der Bearbeiter weist es sich zu.
  Untergeordnete Maps gehören zu ihrer eigenen Planungsrunde.
- Das Ergebnis kommt als Kommentar ins Kind-Issue und als Verweis in die Map.
  Schließen erfolgt nach der Abnahmeregel in `AGENTS.md`.

Das Backend-Label `0 - codex-ready` gehört zum separaten Overnight-Workflow.
