# Entscheidungen und ihre Gründe

Dieses Protokoll bewahrt wichtige, vom Nutzer freigegebene Abwägungen für kiwi-backend. Es erklärt, warum eine Lösung gewählt wurde und unter welchen Voraussetzungen die Begründung übertragbar ist. Es ersetzt weder den aktuellen Planner-Report noch Betriebsanweisungen oder eine Produktionsfreigabe.

Erstfassung: 21.09.2026, aus der gemeinsamen Planung von #122/#126 und der anschließenden Prozessdiskussion. „Gültig“ bedeutet hier **als Planungsentscheidung freigegeben**, nicht bereits implementiert oder produktiv geprüft. Die Quellenlinks verweisen auf die zugehörigen Reports; deren späteren Umsetzungsstand bei Bedarf aktuell prüfen.

## Verwendung und Pflege

- Bei Planung passende Einträge lesen, nicht pauschal die ganze Historie.
- Bereits abgedeckte Entscheidungen nicht erneut abfragen. Bei einem nur ähnlichen Fall die Begründung für eine Empfehlung nutzen, nicht als automatische Zustimmung.
- Aktuelle ausdrückliche Entscheidungen haben Vorrang. Widersprüche und veränderte Voraussetzungen benennen.
- Wenn eine neue Entscheidung eine frühere ersetzt, zuerst die neue Entscheidung eintragen und anschließend den früheren Eintrag löschen.
- Nur folgenreiche Abwägungen aufnehmen. Umsetzungsschritte, vollständige Tests und Deployment-Checklisten bleiben im Planner-Report. Kritische Vorgaben müssen dort selbst enthalten sein.

## D-001 — User-Flow und Sales vor perfekter abgeleiteter Statistik

**Bezug:** projektweite Priorität, präzisiert am 21.09.2026. **Status:** gültig.

**Entscheidung:** Zuverlässigkeit und Performance des mVAS-User-Flows sowie die Möglichkeit, einen Sale abzuschließen, haben Vorrang vor einer unverhältnismäßigen Perfektionierung abgeleiteter Statistik.

**Warum:** Statistik dient Auswertung und Marketing. Zusätzliche Technik soll den Kundenablauf nicht behindern oder das Projekt für geringe Zusatzgewinne dauerhaft verkomplizieren. Ziel bleiben saubere, langfristig tragfähige Lösungen; bewusst fragile Schnelllösungen sind damit nicht gewünscht.

**Akzeptierte Folge und Grenze:** Begrenzte historische Statistikabweichungen können im konkreten Fall zurückgestellt werden. Die beispielhaft genannten 0,1 % sind keine allgemeine Fehlertoleranz. Keine Erlaubnis zum Verlust von Sales, Abrechnungsdaten oder anderen geschäftlichen Originaldaten; auch neue Anforderungen dürfen nicht wissentlich falsch umgesetzt werden.

**Neu bewerten, wenn:** eine Abweichung nachweislich wichtige Geschäftsentscheidungen oder den Kundenablauf beeinträchtigt. Nutzen und Aufwand dann konkret abwägen, statt allein mit hypothetischen Risiken zu argumentieren.

**Quelle:** ausdrückliche Nutzerpriorität in der Planungsdiskussion vom 21.09.2026.

## D-002 — Assignment/Event und Summary hier nicht gemeinsam neu absichern

**Bezug:** #122/#126. **Status:** gültig.

**Entscheidung:** Die geerbte Lücke zwischen gespeichertem Assignment/Event und einer anschließend fehlgeschlagenen Summary-Aktualisierung wird in diesem Vorhaben nicht behoben.

**Warum:** Assignment und Ereignis bilden die geschäftliche Grundlage; die Summary ist eine daraus abgeleitete Statistik. Die Generationserweiterung soll nicht zu einem Umbau mit Transaktionen, Nachholmechanismen oder zusätzlichen Protokolltabellen werden. Insbesondere soll ein Statistikproblem nicht ohne eigene fachliche Entscheidung zur Rücknahme eines geschäftlichen Vorgangs führen.

**Akzeptierte Folge und Grenze:** Einzelne Summary-Zählungen können weiterhin fehlen, und ein wiederholtes Ereignis repariert das nicht zwingend. Das ist kein generelles Verbot von Transaktionen. Ebenso wenig beweist es, dass historische Produktionsabweichungen genau diese Ursache hatten. Die verlangte korrekte Zuordnung zur Generation bleibt Pflicht.

**Neu bewerten, wenn:** ein eigener Auftrag die Konsistenz zwischen Originaldaten und Statistik behandelt oder belastbare neue Auswirkungen vorliegen. Historische Ursachenanalyse und Reparatur sind Folgearbeit, kein stiller Zusatz zu #122/#126.

**Quellen:** [Plan #122](https://github.com/mpetrovic-hub/backend/issues/122#issuecomment-5541816114), [Plan #126](https://github.com/mpetrovic-hub/backend/issues/126#issuecomment-5603119910).

## D-003 — Französische Verteilung an der NTH-Integration konfigurieren

**Bezug:** #126. **Status:** gültig.

**Entscheidung:** Die acht französischen Varianten, ihre Kategorien und Gewichte sowie `fr_sms_v2` stehen in `includes/providers/nth/config/fr-one-off-sms-body-variants.php`. Der allgemeine Varianten-Service verarbeitet die übergebene Verteilung.

**Warum:** Diese konkrete Auswahl gehört zu NTH–Frankreich–One-off. Gemeinsame Funktionen bleiben wiederverwendbar, ohne französische Fachregeln anderen Ländern oder Abläufen aufzuzwingen. Eine separate Datei neben dem Adapter trennt Konfiguration von dessen eigentlicher Verarbeitung.

**Akzeptierte Folge und Grenze:** Nicht jeder SMS-Ablauf benötigt Varianten. Der besprochene griechische Ablauf mit fester `OK`-Antwort erhält deshalb keine künstliche Verteilung. Die geringe praktische Wahrscheinlichkeit eines zweiten Aggregators für denselben Service im selben Land rechtfertigt hier keine zusätzliche Abstraktion.

**Neu bewerten, wenn:** tatsächlich weitere Integrationen dieselbe fachliche Verteilung gemeinsam benötigen; nicht allein wegen einer theoretischen Erweiterungsmöglichkeit.

**Quelle:** [Plan #126](https://github.com/mpetrovic-hub/backend/issues/126#issuecomment-5603119910).

## D-004 — Einmalige Migration und dauerhafte Zielprüfung trennen

**Bezug:** #122. **Status:** gültig.

**Entscheidung:** Die einmalige SMS-Umstellung erhält einen eigenen Migrationsbaustein. Die Prüfung des fertigen Datenbankaufbaus bleibt im allgemeinen Deployment-Prozess.

**Warum:** Das Wissen, wie alte Datenbankstrukturen in neue überführt werden, wird nur für diesen Übergang benötigt. Die Kontrolle, ob der aktive Code einen passenden Aufbau vorfindet, wird dagegen dauerhaft gebraucht. Das Herauslösen der Migration darf diese Sicherheitsprüfung nicht entfernen.

**Konkret vereinbart:** `tools/database/migrations/sms-body-variant-allocation-version.php` und `tools/database/migrations/class-sms-body-variant-allocation-version-migration-service.php`. Der bestehende Deployment-Prozess und die bestehende Migrationsdokumentation werden genutzt. Keine einmaligen Tabellenänderungen aus dem Produktions-User-Flow heraus.

**Akzeptierte Folge und Grenze:** Zwei Verantwortlichkeiten müssen sauber zusammenspielen; daraus folgt kein Auftrag zum allgemeinen Umbau des Deployment-Systems.

**Neu bewerten, wenn:** ein späterer Übergang andere Anforderungen hat. Die Trennung von Übergang und dauerhaftem Zielzustand bleibt dabei der Ausgangspunkt.

**Quelle:** [Plan #122](https://github.com/mpetrovic-hub/backend/issues/122#issuecomment-5541816114).

## D-005 — Detailprüfungen gezielt aktivieren

**Bezug:** #122, Ergänzung vom 21.09.2026. **Status:** gültig.

**Entscheidung:** Den allgemeinen Datenbankprüfer wiederverwendbar erweitern, aber im Schema-Vertrag ausdrücklich festlegen, welche Detailprüfungen beim allgemeinen Deployment aktiv sind.

**Warum:** Bereits vorhandene Detailvorgaben für eine spezielle Engagement-Migration dürfen durch die SMS-Änderung nicht unbeabsichtigt zu neuen allgemeinen Deployment-Hürden werden. Gleichzeitig reicht bei SMS das bloße Vorhandensein eines Spalten- oder Indexnamens nicht aus, um korrekte Generationstrennung sicherzustellen.

**Grenze für #122:** Zusätzlich dauerhaft prüfen: `allocation_version` als `VARCHAR(50) NOT NULL DEFAULT 'legacy'` in Assignment und Summary sowie den vollständigen eindeutigen Summary-Schlüssel `(landing_key, service_key, variant_key, seed, allocation_version)` in dieser Reihenfolge. Bestehende allgemeine und migrationsspezifische Engagement-Prüfungen unverändert lassen; keine zusätzlichen Detailprüfungen anderer Tabellen aktivieren. Tatsächlichen WordPress-Präfix verwenden.

**Akzeptierte Folge:** Nicht alle vorhandenen Detailvorgaben werden sofort allgemein geprüft. Weitere Aktivierungen sind spätere bewusste Entscheidungen über denselben Mechanismus.

**Neu bewerten, wenn:** ein eigener Auftrag die Prüfungen anderer Tabellen erweitern soll.

**Quelle:** [ergänzter Plan #122](https://github.com/mpetrovic-hub/backend/issues/122#issuecomment-5541816114).

## D-006 — Vorbereitung und neue Verteilung in zwei Stufen

**Bezug:** #122/#126. **Status:** gültig.

**Entscheidung:** Die vorhandenen Issues werden neu gefasst: #122 bereitet generationenfähige Speicherung und Zählung vor und behält die bisherige Verteilung unter `legacy`; #126 aktiviert anschließend `fr_sms_v2`. #126 setzt den geprüften und vom Nutzer abgenommenen Produktionsrollout von #122 voraus.

**Warum:** Datenbankumstellung und Änderung der Ausspielung können getrennt beurteilt werden. Der vorbereitete Stand aus #122 bietet außerdem einen sinnvollen Rückkehrpunkt, der bereits beide Generationen korrekt behandeln kann.

**Akzeptierte Folge und Grenze:** Zwei PRs und eine Produktionsabnahme bedeuten hier zusätzlichen, begründeten Aufwand. Das wird nicht zum Standard für jede kleine Änderung. Eine Rückkehr von #126 zu #122 betrifft den Anwendungscode; gespeicherte Generationen und bestehende Assignments bleiben erhalten. Der alte, noch nicht generationenfähige Stand ist dafür kein gleichwertiger Ersatz.

**Neu bewerten, wenn:** eine künftige Änderung ohne solchen vorbereiteten Zwischenstand sicher unabhängig ausgeliefert werden kann.

**Quellen:** [Plan #122](https://github.com/mpetrovic-hub/backend/issues/122#issuecomment-5541816114), [Plan #126](https://github.com/mpetrovic-hub/backend/issues/126#issuecomment-5603119910).

## D-007 — Online vorbereiten, bei belegter Sperre abbrechen

**Bezug:** #122. **Status:** gültig nach gezieltem lokalem Versuch.

**Entscheidung:** Während der Datenbankvorbereitung arbeitet der bisherige Code weiter und schreibt `legacy`. Die Migration verwendet die geprüften Online-Verfahren. Bekommt sie die nötige Sperre nicht sofort, bricht sie ab; kein automatisches Wiederholen und kein stärker blockierender Ersatzweg.

**Warum:** Der Versuch zeigte, dass wartende Tabellenänderungen Schreibvorgänge beeinträchtigen können. Sofortiger Abbruch begrenzt dieses Risiko. Erfolgreiche additive Vorbereitungsschritte zurückzunehmen wäre für diesen erwarteten Fall unnötig und würde den Ablauf verkomplizieren.

**Akzeptierte Folge und Grenze:** Ein Versuch kann unvollständig enden. Erfolgreiche Schritte bleiben bestehen; nach Zustandsprüfung und erneuter menschlicher Freigabe werden nur fehlende Schritte nachgeholt. Fremde Datenbankvorgänge nicht automatisch beenden. Versionsfähigen Code erst nach vollständiger Zielprüfung aktivieren. Vor `fr_sms_v2` dürfen keine versionsblinden Schreiber mehr laufen.

**Neu bewerten, wenn:** Zielsystem oder konkreter Migrationsschritt die geprüften Verfahren nicht unterstützt. Lokale Laufzeiten sind keine Zusage für Produktion; nicht still auf blockierende Verfahren wechseln.

**Quelle:** [Plan #122 einschließlich Prototypnachweisen](https://github.com/mpetrovic-hub/backend/issues/122#issuecomment-5541816114).

## D-008 — Backup bereithalten, nicht routinemäßig zurückspielen

**Bezug:** #122/#126. **Status:** gültig.

**Entscheidung:** Vor dem Rollout eine aktuelle Sicherung und deren geprüfte Wiederherstellbarkeit bereitstellen. Erwartete Sperrabbrüche nach D-007 behandeln. Unerwartete Datenprobleme benötigen einen gezielten Wiederherstellungsvorschlag und gesonderte Freigabe.

**Warum:** Seit einer Sicherung können neue Assignments und Ereignisse eingegangen sein. Ein pauschales Zurückspielen könnte gerade die geschäftlichen Fakten überschreiben, die erhalten werden sollen.

**Akzeptierte Folge und Grenze:** Nicht jeder denkbare Schaden bekommt vorab ein fertiges Reparaturverfahren. Im Fehlerfall zuerst Zustand und betroffene Daten feststellen. Eine erfolgreiche Durchführung erfordert weder Daten-Restore noch Code-Rückkehr; solche Maßnahmen sind bedingt, keine immer abzuhakenden Erfolgskriterien.

**Neu bewerten, wenn:** ein konkreter Fehler vorliegt; dessen Auswirkungen und seit dem Backup entstandene Daten bestimmen die geeignete Maßnahme.

**Quelle:** [Plan #122](https://github.com/mpetrovic-hub/backend/issues/122#issuecomment-5541816114).

## D-009 — Tatsächlich verfügbare Tests nutzen, keine Testplattform nebenbei bauen

**Bezug:** #122/#126. **Status:** gültig; Umgebungsbefund aus September 2026.

**Entscheidung:** Vorhandene automatisierte Projekttests mit künstlichen Daten und simulierten externen Antworten sowie eine temporäre lokale MariaDB für die Datenbankprüfung verwenden. Keine vollständige isolierte WordPress-Testinstallation als Zusatzauftrag einführen.

**Warum:** Eine solche WordPress-Umgebung existierte bei der Planung nicht. Sie vorauszusetzen verdeckt eine Prüflücke; sie für diese Änderung aufzubauen würde den Umfang erheblich erweitern. Gezielte Tests liefern einen passenden Nachweis, sofern ihre Grenzen ausdrücklich benannt werden.

**Akzeptierte Folge und Grenze:** Kein behaupteter vollständiger WordPress-/NTH-End-to-End-Nachweis. Ein geprüfter Migrationsbaustein ist nicht automatisch ein geprüfter vollständiger WP-CLI-Aufruf. Tests erfolgen während der Implementierung vor abschließendem Review; nach Änderungen werden betroffene Tests wiederholt. Vor Deployment wird geprüft, ob die Nachweise den freigegebenen Stand abdecken.

**Neu bewerten, wenn:** künftig eine geeignete Umgebung existiert oder ein Auftrag weitergehende Abdeckung tatsächlich benötigt. Den damaligen Umgebungsbefund nicht ungeprüft für immer fortschreiben.

**Quellen:** [Plan #122](https://github.com/mpetrovic-hub/backend/issues/122#issuecomment-5541816114), [Plan #126](https://github.com/mpetrovic-hub/backend/issues/126#issuecomment-5603119910).

## D-010 — Reale Vorgänge beobachten, keine Sales in Live-Prod simulieren

**Bezug:** #122/#126; zugleich grundsätzliche Nutzerpräferenz. **Status:** gültig.

**Entscheidung:** Für diese Issues nach dem Deployment echte eingehende Vorgänge ausschließlich lesend beobachten. Keine künstlichen Verkäufe, Callback-Replays oder dadurch ausgelösten Affiliate-Postbacks.

**Warum:** Ein Produktions-Testverkauf kann reale geschäftliche Folgen auslösen. Für diese Änderung rechtfertigt der zusätzliche Nachweis solche Eingriffe nicht; synthetische Fälle werden außerhalb des realen Verkaufsablaufs geprüft.

**Akzeptierte Folge und Grenze:** In einem kurzen Beobachtungsfenster werden möglicherweise nicht alle Ereignisse sichtbar. Diese bleiben „noch nicht beobachtet“ und gelten nicht als bestanden. Der Nutzer entscheidet über weitere Beobachtung. Der vereinbarte Nachkontrollbedarf ist kein automatisch eingerichtetes Monitoring.

**Neu bewerten, wenn:** ein späterer Auftrag eine Produktionssimulation zwingend erfordert. Dann zuerst begründen, warum andere Prüfungen nicht ausreichen, Auswirkungen erklären und ausdrücklich freigeben lassen. Keine pauschale Ausnahmefreigabe.

**Quellen:** [Plan #122](https://github.com/mpetrovic-hub/backend/issues/122#issuecomment-5541816114), [Plan #126](https://github.com/mpetrovic-hub/backend/issues/126#issuecomment-5603119910).

## D-011 — Marketingauswertung vom Implementierungsauftrag trennen

**Bezug:** #126. **Status:** gültig.

**Entscheidung:** Die neue Ausspielung betrifft alle passenden französischen NTH-One-off-Landingpages. Die geschäftliche Auswertung „FR Download now“ für lp5-fr und lp6-fr wird nicht als zusätzliche Codefunktion oder technische Gruppierung umgesetzt.

**Warum:** Der Kontext erklärt, wofür die Daten gebraucht werden. Er begründet aber keine zusätzliche Funktion, die der Implementer aufgrund eines im Issue erwähnten Namens erfinden soll.

**Akzeptierte Folge und Grenze:** Generationen getrennt und korrekt verfügbar zu machen gehört zum Auftrag; die spätere Marketinganalyse und Bewertung der Kennzahlen gehören nicht zur technischen Umsetzung dieses Issues.

**Neu bewerten, wenn:** eine eigene Anforderung eine konkrete Auswertungsfunktion definiert.

**Quelle:** [Plan #126](https://github.com/mpetrovic-hub/backend/issues/126#issuecomment-5603119910).

## D-012 — Wichtige Entscheidungen recherchieren und begründen, nicht Fragen maximieren

**Bezug:** Planungsprozess, Zustimmung und Skill-Erstellung am 21.09.2026. **Status:** gültig als vereinbarte Planungsrichtung; keine Änderung von AGENTS.md durch diesen Eintrag.

**Entscheidung:** Vor Rückfragen vorhandene Antworten und konkrete Codeauswirkungen recherchieren. Wesentliche offene Entscheidungen gebündelt vorlegen, zusätzliche Absicherungen am Auftrag messen und den konsolidierten Plan einmal gezielt aus Implementersicht prüfen.

**Warum:** Die lange SMS-Planung litt sowohl unter übersehenen Auswirkungen als auch unter unbelegten Annahmen, wiederholten Fragen und zusätzlichem Umfang. Mehr Fragen allein beheben das nicht. Der Nutzer braucht verständliche Entscheidungen mit Beispielen aus kiwi-backend, keine abstrakte technische Diskussion.

**Akzeptierte Folge und Grenze:** Kein Versprechen, jeden späteren Befund vorherzusehen. Neue Befunde werden auf ihre Bedeutung für den Auftrag geprüft; nicht automatisch alle Planungsfragen erneut öffnen. Der Wunsch nach vorheriger Abstimmung neuer Pfade und Namen bleibt bestehen. Daraus folgt keine pauschale Ermächtigung, offene Geschäfts- oder Architekturentscheidungen selbst zu treffen.

**Neu bewerten, wenn:** reale nächste Planungsrunden zeigen, dass wesentliche Fragen weiter übersehen oder bereits geklärte Punkte erneut abgefragt werden. Gezielt nachbessern, nicht für jeden Einzelfall eine neue allgemeine Pflicht hinzufügen.

**Quelle:** Nutzerfreigabe zur Überführung der Auswertung in `kiwi-github-planner-round_v2` im Gespräch vom 21.09.2026. Die ausführbare Skill-Anleitung liegt in der jeweiligen Codex-Skill-Installation; dieses Protokoll benötigt sie zum Verständnis der Begründung nicht.

## D-013 — Regelmäßigen Archivcheck auf einer VPS-Kopie ausführen

**Bezug:** #145/#157. **Status:** gültig. **Dokumentiert:** 21.11.2026.

**Entscheidung:** Der regelmäßige vollständige Archivcheck läuft auf einer konsistenten Kopie auf dem bestehenden VPS. Das Originalarchiv und die Retention-Worker bleiben auf Hostinger. Production verwaltet den Prüfversuch und hält die betroffenen Archivierungs- und Löschschritte durch Pending gesperrt, bis das Ergebnis sicher verarbeitet wurde.

**Warum:** Der vollständige Scan auf Hostinger verursachte hohe Festplattenlast und lieferte im bisherigen Cron-Ablauf keinen zuverlässigen Abschluss. Der VPS übernimmt die aufwendige Prüfung und ermöglicht einen Betrieb unabhängig vom Nutzerrechner.

**Alternativen:** Den regelmäßigen Vollscan auf Hostinger fortsetzen oder den Nutzerrechner dauerhaft für Kopie und Prüfung benötigen.

**Akzeptierte Folge und Grenze:** Kopieraufwand und zeitweilig wartende Retentions werden akzeptiert. Ein unbekannter Abschluss gibt keine Archivierungs- oder Löschschritte frei. Ein gesundes VPS-Ergebnis ersetzt keine Archivierungsnachweise und hebt bestehende Korruptionssperren nicht auf. Manuelle Diagnose und bestätigte Reparaturfreigabe auf Production bleiben erhalten.

**Neu bewerten, wenn:** sich Hostingmodell oder Anforderungen an den Archivbetrieb wesentlich ändern.

**Quelle:** [Abgenommene Spezifikation #157 einschließlich ihrer Ergänzungen](https://github.com/mpetrovic-hub/backend/issues/157).

## D-014 — Archivprüfstatus in bestehenden WordPress-Optionen speichern

**Bezug:** #157. **Status:** gültig. **Dokumentiert:** 21.11.2026.

**Entscheidung:** Der dauerhafte Betriebsstatus der Archivprüfung wird in kleinen JSON-Einträgen der bestehenden WordPress-Optionstabelle (`wp_options`) gespeichert. Dazu gehören Prüfversuche, Pending, letzter bestätigter Befund und letzte abgeschlossene Tagesprüfung. Die Einträge werden nur bei Bedarf geladen. Für Betriebsfehlermeldungen und deren Behebung werden die vorhandenen Operational Events weiterverwendet.

**Warum:** Für diese kleinen Betriebsangaben wird die vorhandene Speicherung genutzt. Der Nutzer wollte neue Tabellen für Einzelfälle möglichst vermeiden. Die Fehlerhistorie enthält keine vollständige Aufzeichnung aller Prüfversuche und eignet sich deshalb nicht als alleinige Grundlage für den aktuellen Prüfstatus.

**Alternativen:** Eine zusätzliche Statustabelle anlegen oder den Prüfstatus vollständig aus Operational Events ableiten.

**Akzeptierte Folge und Grenze:** Gleichzeitige Änderungen müssen gegen gegenseitiges Überschreiben geschützt werden. Als Speicherbestätigung zählt der tatsächlich gespeicherte und direkt zurückgelesene Datenbankstand; der Rückgabewert eines WordPress-Speicheraufrufs allein genügt nicht.

**Neu bewerten, wenn:** Datenumfang oder Abfragebedarf wesentlich über diese kleinen Betriebsangaben hinauswachsen.

**Quelle:** [Abgenommene Speicherentscheidung in #157](https://github.com/mpetrovic-hub/backend/issues/157#issuecomment-6739401880).

## D-015 — Ungeklärte Archivprüfversuche manuell klären

**Bezug:** #157. **Status:** gültig. **Dokumentiert:** 21.11.2026.

**Entscheidung:** Der normale Ablauf übernimmt den sicheren Abschluss erkannter Kopier- und Prüffehler sowie das reguläre Aufräumen. Bei einem Absturz der Steuerung oder einem nicht sicher bestätigbaren Abschluss erfolgt die Klärung manuell. Dafür wird keine eigene automatische Wiederherstellung gebaut.

**Warum:** Der Nutzer akzeptiert für diese Ausnahmefälle einen manuellen Eingriff. Er möchte die Lösung bewusst schlank halten und nicht mit zahlreichen zusätzlichen Absicherungen gegen sehr unwahrscheinliche Ereignisse überfrachten. Ein zusätzlicher Ablauf zum automatischen Fortsetzen und Aufräumen nach Abstürzen würde Entwicklung und Wartung der unterstützenden Archivprüfung unnötig ausweiten.

**Alternative:** Ungeklärte Versuche beim nächsten Lauf automatisch fortsetzen oder bereinigen.

**Akzeptierte Folge und Grenze:** Ein unklarer Zustand berechtigt weder zum Aufheben bestehender Schutzsperren noch zum Löschen ungeklärter Prüfkopien. Betroffene Retentions können bis zur sicheren Klärung länger warten. Zeitablauf allein erlaubt keine Freigabe.

**Neu bewerten, wenn:** solche Ausnahmefälle häufig auftreten oder die manuelle Klärung den Betrieb unverhältnismäßig lange aufhält.

**Quelle:** [Abgenommene Fehlerbehandlung in #157](https://github.com/mpetrovic-hub/backend/issues/157#issuecomment-6773358981).

## D-016 — Maßgebliche Fassung einer SMS-Zuweisung

**Bezug** #74 und #177 · **Status** gültig · **Beschlossen am** 23.11.2026

**Entscheidung**

Für die SMS-Zuordnung und die Variantenstatistik identifiziert die ursprüngliche `id` dieselbe Zuweisung über alle Speicherorte. Solange ihre Zeile in `wp_kiwi_sms_body_variant_assignments` vorhanden ist, gilt der aktuelle MySQL-Stand. Nach der Löschung gilt die neueste verifizierte SQLite-Fassung derselben `id`. Im Zähler `assignments` zählt jede `id` einmal. Ausgangspunkt für die belegbare Historie ist der MySQL-Bestand vor dem ersten produktiven Retention-Lauf, soweit er belegbar ist.

**Warum**

Beim Wechsel ins Archiv können mehrere Fassungen derselben Zuweisung vorliegen. Neue Ereignisse können den MySQL-Stand nach der ersten Kopie verändern. Die Regel legt fest, welche Variantengruppe und welche Ereignismarker für diese `id` zählen. Beim Engagement-Cleanup verwenden wir bereits dieselbe Auswahlregel pro Original-ID. [Bestehende Versionsauswahl im Retention-Runbook](docs/operations/retention-runbook.md#engagement-retention-and-external-read-index-preparation)

**Alternative**

Abweichungen zwischen MySQL und Archiv jeweils manuell klären.

**Akzeptierte Folge und Grenze**

Eine abweichende Kopie in der Archiv-Zieldatei wird mit dem aktuellen MySQL-Stand und einem dazu passenden Beleg ersetzt. Ältere Fassungen dokumentieren ihren damaligen Stand. Fehlt für eine erwartete `id` eine belegbare Fassung und bleibt damit der Sollwert unklar, bleibt die betroffene Löschung gesperrt.

**Neu bewerten, wenn** die ursprüngliche `id` oder die maßgebliche Fassung über MySQL und Archiv grundsätzlich nicht mehr verlässlich bestimmt werden kann.

Der Beschluss steht in #177. #183 konkretisiert die Auswahl der Fassung und den Nachweis des Ausgangsbestands. [Beschluss #177](https://github.com/mpetrovic-hub/backend/issues/177#issuecomment-7106213131) · [Fassungen in #183](https://github.com/mpetrovic-hub/backend/issues/183#id-03-original-id-und-fassungen) · [Ausgangsbestand in #183](https://github.com/mpetrovic-hub/backend/issues/183#id-04-ausgangsbestand-und-nachweis-der-historie)

## D-017 — Nachzählung, Toleranz und manuelle Reparatur der SMS-Variantenstatistik

**Bezug** #74, #178, #180 (Q27) und #181 · **Status** gültig · **Stand** 26.11.2026

**Entscheidung**

Der Cleanup vergleicht die sieben Zähler in `wp_kiwi_sms_body_variant_summary` je betroffener Variantengruppe mit der belegten Historie nach D-016. Als konfigurierbare Standardgrenzen gelten **2 % des Sollwerts oder 2 Zählungen**. Je Zähler gilt der größere Wert einschließlich der Grenze, in beide Richtungen und ohne Aufrunden. Das gilt auch bei einem belegten Sollwert von null. [Statistikbeschluss #178](https://github.com/mpetrovic-hub/backend/issues/178#issuecomment-7106869107)

Im Echtlauf darf der Cleanup einen zu niedrigen Zähler auf den eindeutig belegten Sollwert setzen. Beim Schreiben müssen der vollständige Gruppenschlüssel und der unmittelbar zuvor gelesene Istwert noch übereinstimmen. Anschließend liest der Cleanup Soll und Ist erneut, auch nach einem ausgelassenen oder gescheiterten Versuch. [Bestätigte Korrekturregel Q27](https://github.com/mpetrovic-hub/backend/issues/180#issuecomment-7161208182)

**Warum**

Die Bedingung beim Schreiben schützt bereits gespeicherte Zählererhöhungen. Die Nachzählung bleibt im laufenden Betrieb möglich. Kleine, belegbare Restabweichungen kann der Cleanup im regulären Ablauf behandeln. Das konkretisiert für die SMS-Retention den Vorrang des User-Flows aus D-001. [D-001](#d-001--user-flow-und-sales-vor-perfekter-abgeleiteter-statistik)

**Alternative**

Automatische Korrekturen bei möglichen Parallelbuchungen auslassen und fortbestehende Sperren manuell klären.

**Akzeptierte Folge und Grenze**

Ein verspätetes `+1` für ein bereits im Soll enthaltenes Ereignis kann den korrigierten Zähler über den Sollwert heben. Wird beispielsweise von 97 auf 100 korrigiert, kann ein solcher Beitrag danach zu 101 führen. Dieses Restrisiko ist akzeptiert. Maßgeblich ist der erneut gelesene Befund. Jede Löschung erfordert zusätzlich den exakten Archivnachweis für ihre Original-ID und die übrigen Schutzprüfungen. [Restrisiko aus Q27](https://github.com/mpetrovic-hub/backend/issues/180#issuecomment-7161208182)

Fehlen erforderliche Belege oder liegt die Abweichung außerhalb der Toleranz, bleibt die betroffene Gruppe gesperrt. Ist bei einem eindeutig zugeordneten bestätigten Sale allein der Zeitpunkt im Verhältnis zur vollständigen Archivierung unklar, prüft der Cleanup `conv` gegen **jeden belegbar möglichen Sollwert** und setzt die automatische Korrektur dieses Zählers aus. [Sonderregel Q19](https://github.com/mpetrovic-hub/backend/issues/179#issuecomment-7157967004)

Bei einer fortbestehenden Sperre kann der Betreiber die Gruppe bei Bedarf manuell nach dem in #182 erprobten Verfahren korrigieren lassen. Dafür braucht es eine belegbare Vorschau, die ausdrückliche Freigabe und einen anschließenden Abgleich mit den Originaldaten. [Manueller Ausnahmefall #181](https://github.com/mpetrovic-hub/backend/issues/181#issuecomment-7163589340) · [Erprobtes Verfahren #182](https://github.com/mpetrovic-hub/backend/issues/182#issuecomment-7104473179)

**Neu bewerten, wenn** verspätete Zählererhöhungen wiederholt die Toleranz überschreiten oder manuelle Reparaturen regelmäßig nötig werden.

## D-018 — Späte SMS und bestätigte Sales nach der Archivierung

**Bezug** #74, #179 und ID-13a in #183 · **Status** gültig · **Stand** 27.11.2026

**Entscheidung**

Für eine gültige Eingangs-SMS sucht der NTH-One-off-Ablauf den vollständigen `visible_token` zuerst in `wp_kiwi_sms_body_variant_assignments`. Ein eindeutiger MySQL-Treffer beendet die Suche. Erst nach einer erfolgreichen Suche ohne Treffer folgt das verifizierte SQLite-Archiv, ohne zusätzliche Altersgrenze. Bei fehlendem oder mehrdeutigem Treffer sowie bei einem Lesefehler greift der bestehende NTH-Ausweichweg. [Beschluss #179](https://github.com/mpetrovic-hub/backend/issues/179#issuecomment-7158513066)

Für `wp_kiwi_sms_body_variant_summary.conv` zählt die belegte Kette vom bestätigten Sale über den NTH-Vorgang und die eingegangene SMS zur Original-ID. Solange die Originalzeile in MySQL liegt, zählt der erste belegte Sale je Zuweisung über `conv_recorded_at`. Sobald ihre SQLite-Fassung verifiziert und die MySQL-Zeile gelöscht ist, zählt jeder eindeutig zugeordnete bestätigte Sale beim erfolgreichen Erstinsert in `wp_kiwi_sales`. Die `sale_reference` identifiziert Wiederholungen desselben Sales. [Zählregel für aktive und archivierte Zuweisungen](https://github.com/mpetrovic-hub/backend/issues/179#issuecomment-7128671933) · [Beschluss zum Erstinsert](https://github.com/mpetrovic-hub/backend/issues/179#issuecomment-7134065626)

**Warum**

Eine belegte Eingangs-SMS führte rund 102 Tage nach Anlage ihrer Zuweisung noch zu einem bestätigten Sale. Die Archivsuche erhält diesen gültigen Verkaufsweg. Der Erstinsert liefert die vorhandene technische Grenze, an der der Cleanup und die laufende Verbuchung wiederholte Meldungen demselben Sale zuordnen können. [Produktionsbefund zu Q7](https://github.com/mpetrovic-hub/backend/issues/179#issuecomment-7107884725)

**Alternativen**

Bei einem MySQL-Treffer zusätzlich das Archiv nach derselben Kennung durchsuchen oder späte Variantenbeiträge in einer eigenen Tabelle erfassen. [Entscheidung zur Code-Wiederverwendung](https://github.com/mpetrovic-hub/backend/issues/183#id-13a-akzeptierte-code-wiederverwendung) · [Entscheidung zum direkten Zählweg](https://github.com/mpetrovic-hub/backend/issues/179#issuecomment-7130748047)

**Akzeptierte Folge und Grenze**

Erhält nach vollständiger Archivierung eine neue MySQL-Zuweisung dieselbe `transaction_id` oder denselben `visible_token`, gilt der eindeutige MySQL-Treffer. Eine dadurch mögliche Fehlzuordnung oder Unterzählung in der Variantenstatistik ist akzeptiert. Scheitert der Statistikschritt nach dem Speichern eines Sales, bleibt der bestätigte Sale gültig und die mögliche Unterzählung ist akzeptiert. [Akzeptierte Code-Wiederverwendung](https://github.com/mpetrovic-hub/backend/issues/183#id-13a-akzeptierte-code-wiederverwendung) · [Beschluss zum Statistikfehler](https://github.com/mpetrovic-hub/backend/issues/179#issuecomment-7134065626)

CTA1 und Handoff zählen in der Variantenstatistik bis zur Löschung der Originalzeile aus MySQL. Die allgemeine Erfassung folgt ihren bestehenden Wegen. Für die spätere Sollprüfung von `conv` zählt der nachgewiesene Übergang zur vollständigen Archivierung der konkreten Original-ID. Bei allein unklarer zeitlicher Einordnung gilt die Sonderregel aus D-017. [CTA1 und Handoff nach der Archivierung](https://github.com/mpetrovic-hub/backend/issues/179#issuecomment-7134315923) · [Zeitnachweis für den Sollwert](https://github.com/mpetrovic-hub/backend/issues/183#id-18-sollwert-für-conv-und-zeitnachweis)

**Neu bewerten, wenn** die Aufbewahrungsfrist verkürzt wird oder dieselben Kennungen wesentlich häufiger wiederverwendet werden.

## D-019 — Löschfreigabe und Reichweite der Sperre beim SMS-Cleanup

**Bezug** #74, #180 und ID-09 in #183 · **Status** gültig · **Stand** 27.11.2026

**Entscheidung**

Vor der Freischaltung der Echtläufe erfolgt der Dry-run. Im Echtlauf speichert der Cleanup je Variantengruppe den Vorher-Befund, das Ergebnis des Korrekturversuchs und den erneuten Prüfbefund in `wp_kiwi_retention_cleanup_runs.gate_results_json`. Das erste SQLite-Archivpaket einer Gruppe darf er erst schreiben, wenn dort ihr bestandener abschließender Befund steht. Für jede Löschung aus `wp_kiwi_sms_body_variant_assignments` braucht er zusätzlich die verifizierte Archivkopie des aktuellen Zeilenstands, den exakten Beleg der Original-ID und die Freigabe durch den Archivschutz. [Einführung und Stoppregeln #180](https://github.com/mpetrovic-hub/backend/issues/180#issuecomment-7163005332) · [Gespeicherter Befund Q29](https://github.com/mpetrovic-hub/backend/issues/180#issuecomment-7161723450)

**Warum**

Der gespeicherte Befund macht nachvollziehbar, warum die Gruppe archiviert werden durfte. Der Einzelzeilenbeleg schützt die konkrete Originalzeile, auch wenn sie sich seit der ersten Kopie verändert hat. Bei einem Fehler in einer einzelnen Gruppe können Gruppen mit gültiger Freigabe weiterlaufen.

**Alternative**

Den gesamten SMS-Cleanup bei jedem Statistikfehler anhalten.

**Akzeptierte Folge und Grenze**

- **Variantengruppe.** Ein auf die Gruppe begrenzter Statistikfehler sperrt ihre Zuweisungen. Andere Gruppen können mit bestandener eigener Prüfung und gültigem Archivschutz weiterlaufen. [Gruppensperre Q24](https://github.com/mpetrovic-hub/backend/issues/180#issuecomment-7160393764)
- **Archivdatei.** Eine Sperre gilt für alle Schritte, die auf die betroffene SQLite-Datei angewiesen sind. [Archivschutz je Datei](https://github.com/mpetrovic-hub/backend/issues/180#issuecomment-7160393764)
- **Gesamter laufender SMS-Cleanup.** Lässt sich ein erforderlicher Befund in `gate_results_json` weder verlässlich speichern noch durch erneutes Lesen bestätigen, stoppt der laufende SMS-Cleanup Archivierungen und MySQL-Löschungen für alle Gruppen. [Stoppregel Q31](https://github.com/mpetrovic-hub/backend/issues/180#issuecomment-7161949789)

Beim Fortsetzen desselben Laufs kann der Cleanup einen gespeicherten bestandenen Befund bei gleichem Löschumfang und gültiger Prüfgrundlage wiederverwenden. Geänderte Originalzeilen brauchen einen Beleg für ihren aktuellen Stand. Eine externe Wiederherstellung oder Veröffentlichung von Archivdateien mit SMS-Historie verwendet dieselbe Quellsperre `sms_body_variant_assignments` wie der Cleanup. Bei geänderter Archivgrundlage prüft der Cleanup die betroffenen Gruppenbefunde erneut. [Fortsetzung Q23](https://github.com/mpetrovic-hub/backend/issues/180#issuecomment-7158796162) · [Freigabe zur Quellsperre bei Archivveröffentlichungen](https://github.com/mpetrovic-hub/backend/issues/187#issuecomment-7219523701)

Scheitert allein die Meldung in `wp_kiwi_operational_events`, bleibt die gespeicherte Gruppensperre wirksam. Der nächste reguläre Lauf prüft die Gruppe mit Löschkandidaten erneut und versucht die Meldung bei fortbestehender Sperre wieder. Ein gespeicherter bestandener Befund derselben Gruppe löst ihre Meldung auf. [Erneute Prüfung Q26](https://github.com/mpetrovic-hub/backend/issues/180#issuecomment-7160820566) · [Schreibfehler der Betriebsmeldung Q32](https://github.com/mpetrovic-hub/backend/issues/180#issuecomment-7162012793)

**Neu bewerten, wenn** weitere Prozesse Archivdateien mit SMS-Historie ändern oder sich die Prüfgrundlage eines gespeicherten Befunds im laufenden Betrieb nicht mehr zuverlässig bestätigen lässt.
