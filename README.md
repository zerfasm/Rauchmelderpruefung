# Rauchmelderprüfung für IP-Symcon

Autor: Zerfasm

Protokolliert die Prüfung jedes Rauchmelders mit Datum und Uhrzeit per Knopfdruck. Erinnert jährlich (einstellbar) an die nächste Prüfung und rechtzeitig vor dem Austauschdatum an den Tausch.

Voraussetzung: IP-Symcon 7.1 oder neuer (Kachel-Visualisierung).

## Installation

1. Den Ordner `Rauchmelderpruefung` aus der ZIP-Datei auf den Symcon-Server kopieren:
   - Linux / SymBox / Raspberry Pi: `/var/lib/symcon/modules/Rauchmelderpruefung`
   - Windows: `C:\ProgramData\Symcon\modules\Rauchmelderpruefung`
2. In der Konsole unter **Kern Instanzen → Modules** auf „Neu laden“ klicken oder Symcon neu starten.
3. Instanz hinzufügen: **Rauchmelderprüfung** (Hersteller „Zerfasm“).
4. In der Liste jeden Melder einmal eintragen: Nummer, Geschoss (Erdgeschoss, Kellergeschoss oder Obergeschoss), Raum und Austauschdatum (TT.MM.JJJJ). Dann **Änderungen übernehmen**.
5. Die Instanz in der Kachel-Visualisierung als Kachel hinzufügen.

## Bedienung der Kachel

Aufbau, Schrift und Farben wie im Batteriemonitor der Meldezentrale. Die Melder stehen nach Geschoss und dann nach Raum aufsteigend, auch im Protokoll „nebeneinander“ und in der Excel-Jahresübersicht. Ein Klick auf eine Spaltenüberschrift sortiert anders.

- **Prüfen** öffnet das Formular unter dem Melder: drei Häkchen (Öffnungen & 50 cm frei, Keine Schäden / entstaubt, Prüftaste / Signal OK), Ergebnis OK oder Mangel, prüfende Person Eigentümer oder Mieter. OK geht nur, wenn alle drei Punkte abgehakt sind. Die Person merkt sich die Kachel pro Gerät.
- **Prüfung speichern** trägt Datum und Uhrzeit automatisch ein. Für eine nachgetragene Prüfung vorher unter „Früherer Zeitpunkt“ das Datum wählen. **Rückgängig** (30 Sekunden sichtbar) nimmt den Eintrag zurück.
- **Prüfungen** zeigt die früheren Prüfungen des Melders, dort lässt sich ein falscher Eintrag mit **Bearbeiten** berichtigen (Häkchen, Ergebnis, Person, Zeitpunkt) oder löschen.
- **Protokoll** zeigt alle Prüfungen mit „Austauschbar bis“. Unter „Prüfungen im Protokoll anzeigen“ in der Instanz wählst du die Ansicht:
  - **nebeneinander** (Vorgabe): eine Zeile pro Melder, eine Spalte pro Jahr ab der ersten Prüfung, mindestens 10 Jahre. Fehlt die fällige Prüfung im laufenden Jahr, steht dort „offen“. Falsche Einträge bearbeitest oder löschst du in der Melderliste unter „Prüfungen“.
  - **untereinander**: eine Zeile pro Prüfung, neueste zuerst, mit Knöpfen zum Bearbeiten und Löschen.
- Eine kleine Kachel zeigt nur die Zahlen, ein Tipp darauf öffnet die Liste.
- Ab Symcon 9.1 zeigt auch die vergrößerte Ansicht die Kachel.

## Excel-Export

- **In der Kachel:** Reiter „Protokoll“, Knopf **Excel-Export**. Der Browser lädt die Datei herunter. In der Symcon-App kann der Download je nach Gerät nicht möglich sein, dann im Browser exportieren.
- **In der Instanz:** Der Knopf unten im Formular speichert die Datei auf dem Symcon-Server im Ordner `Rauchmelderpruefung` des Symcon-Verzeichnisses. Unter Linux ist sie nur für den Benutzer lesbar, unter dem Symcon läuft (und dessen Gruppe).
- Die Datei hat zwei Blätter: „Jahresübersicht“ (Prüfungen nebeneinander) und „Prüfungen“ (eine Zeile pro Prüfung mit allen Häkchen, zum Filtern).

## Update

Den Ordner durch die neue Version ersetzen und Symcon neu starten. Melder und Protokoll bleiben erhalten.

## Erinnerungen

- **Prüfung:** Abstand (Vorgabe 12 Monate) und Vorlauf (Vorgabe 0 Tage) sind in der Instanz einstellbar. Melder ohne eingetragene Prüfung sind sofort fällig. Spätestens 30 Tage vorher steht der Melder unter „bald fällig“.
- **Mangel:** Ein Melder mit Mangel bleibt rot und in der Erinnerung, bis er wieder mit OK geprüft wurde.
- **Austausch:** so viele Monate vor dem Austauschdatum, wie in der Instanz eingestellt (Vorgabe 3). Nach dem Tausch das neue Datum eintragen, dann ist die Erinnerung erledigt.
- Kontrolliert wird täglich um 9 Uhr und bei jeder Eingabe.
- **Meldezentrale:** Ist das Meldeprotokoll IP-Symcon installiert, erscheint jede Erinnerung dort als offene Meldung mit dem Thema „Wartung“ und wird automatisch beendet. Schweregrad ist „Warnung“ (einstellbar). Für einen Push muss dieser Schweregrad im Meldeprotokoll unter „Push-Benachrichtigungen“ angehakt sein.

## Gut zu wissen

- Die Prüfungen hängen an der Nummer. Wird eine Nummer geändert, beginnt der Melder ohne Prüfung neu, die alten Einträge bleiben im Protokoll.
- Die Prüfungen sind in den Symcon-Einstellungen gespeichert, also auch in deren Sicherung. Wird die Instanz gelöscht, ist das Protokoll weg.

## Sicherheit und Datenschutz

- **Gespeichert wird** je Prüfung: Nummer, Raum, Geschoss, Datum und Uhrzeit, drei Häkchen, Ergebnis und die Rolle (Eigentümer oder Mieter), keine Namen. Alles bleibt auf dem Symcon-Server, das Modul baut keine Verbindung ins Internet auf und legt keine WebHooks an.
- **Zugriff:** Wer die Visualisierung öffnen darf, darf auch Prüfungen eintragen, ändern, löschen und exportieren. Deshalb dort ein Passwort setzen, besonders bei Zugriff von außen.
- **Weitergabe:** Erinnerungen mit Nummer, Raum und Geschoss gehen an die Meldezentrale, wenn das eingeschaltet ist. Sind dort Push oder E-Mail eingeschaltet, verlassen diese Texte den Server.
- **Löschen:** Es gibt keine automatische Löschfrist. Einzelne Einträge in der Kachel löschen, alle mit „Alle Prüfungen löschen“ in der Instanz. Wird die Instanz gelöscht, sind auch die Prüfungen weg. Exportierte Excel-Dateien und Symcon-Sicherungen bleiben bestehen und müssen selbst gelöscht werden.

## Funktionen für Skripte

| Funktion | Zweck |
|---|---|
| `RMP_Check($id, 'RM-01')` | Prüfung jetzt eintragen (ohne Häkchen, zählt als OK) |
| `RMP_AddCheck($id, 'RM-01', $zeitstempel)` | Prüfung nachtragen |
| `RMP_DeleteCheck($id, $eintragID)` | Eintrag löschen |
| `RMP_ClearLog($id)` | Alle Prüfungen löschen |
| `RMP_GetLog($id)` | Protokoll als JSON |
| `RMP_ExportExcel($id)` | Excel-Datei auf dem Server speichern |
| `RMP_Update($id)` | Fälligkeiten neu berechnen |
