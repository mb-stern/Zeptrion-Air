# Zeptrion Air

IP-Symcon-Modul für **Feller zeptrionAIR**.

Das Modul bindet zeptrionAIR-Geräte lokal über die HTTP-Schnittstelle in IP-Symcon ein. Die Kommunikation mit den zApps erfolgt direkt im lokalen Netzwerk.

## Funktionsumfang

- automatische Suche nach zeptrionAIR-Geräten im lokalen Netzwerk
- automatische Anlage der gefundenen Geräte in IP-Symcon
- Unterstützung von Licht, Dimmer, Rollo und Markise
- Schalten von Licht und Erfassen des Schaltzustands
- Dimmen und Verwaltung des bekannten Dimmwerts
- Steuerung von Rollo und Markise
- virtuelle Positionsberechnung für Rollo und Markise anhand der konfigurierten bzw. ermittelten Laufzeiten
- Lamellensteuerung bei Rollos
- ereignisbasierte Statusaktualisierung über `/zrap/chnotify`
- kein permanentes 5-Sekunden-Polling für den Kanalstatus
- automatische Wiederherstellung der Statusüberwachung nach Kommunikationsunterbrechungen
- Anzeige von Geräteinformationen und RSSI
- Unterstützung der zeptrionAIR-Speicher S1 bis S4
- Speichern und Löschen von S1 bis S4 direkt aus der Geräteinstanz
- Referenzwerte für gespeicherte Szenen:
  - Dimmer: Dimmwert in %
  - Rollo: Position und Lamellenposition
  - Markise: Position
- konfigurierbare Namen für Kanäle und Szenen

## Smart-Taster

Smart-Taster können direkt aus dem Modul konfiguriert werden.

Ein Smart-Taster kann sowohl zeptrionAIR-Ziele als auch IP-Symcon-Ziele enthalten.

### zeptrionAIR-Ziele

zeptrionAIR-Ziele werden direkt auf dem Smart-Taster gespeichert. Beim Tastendruck führt der Smart-Taster die hinterlegten HTTP-Aufrufe direkt im zeptrionAIR-Netzwerk aus.

Dadurch funktionieren die zeptrionAIR-Ziele auch dann, wenn IP-Symcon nicht erreichbar ist.

Für die auf dem Smart-Taster gespeicherten zeptrionAIR-Aufrufe werden die Zielgeräte mit ihrer IPv4-Adresse hinterlegt.

### IP-Symcon-Callback

Zusätzlich wird ein Callback zu IP-Symcon auf dem Smart-Taster hinterlegt.

Dieser Callback dient dazu,

- IP-Symcon über den Tastendruck zu informieren,
- gespeicherte Referenzwerte nach einem Szenenaufruf zu synchronisieren und
- reine IP-Symcon-Ziele auszuführen.

Direkte zeptrionAIR-Ziele werden durch den Callback nicht nochmals ausgeführt.

Mehrere HTTP-Aufrufe können entsprechend der zeptrionAIR-Smartbutton-API auf einem Smart-Taster gespeichert werden.

## Szenen S1–S4

Für jeden verwendeten Kanal können die zeptrionAIR-Speicher **S1 bis S4** verwaltet werden.

Beim Speichern wird neben der Szene automatisch ein Referenzwert in IP-Symcon hinterlegt. Dadurch kann IP-Symcon nach einem späteren Szenenaufruf den bekannten Zustand wieder korrekt synchronisieren.

Je nach Kanaltyp werden folgende Werte gespeichert:

- **Dimmer:** Dimmwert
- **Rollo:** Position und Lamellenposition
- **Markise:** Position

Die Referenzwerte werden auch bei der Konfiguration von Smart-Tastern verwendet.

## Statusaktualisierung

Die Kanalzustände werden über den zeptrionAIR-Long-Poll-Endpunkt `/zrap/chnotify` überwacht.

Nach einer Statusmeldung wird die Überwachung unmittelbar erneut gestartet. Ein zyklisches 5-Sekunden-`chscan`-Polling ist deshalb im normalen Betrieb nicht erforderlich.

Bei Kommunikationsproblemen wird die Verbindung automatisch überwacht und die Benachrichtigung wieder gestartet.

Beim Anlegen oder erneuten Anwenden der Konfiguration wartet eine Geräteinstanz
zunächst mit Status 104 „Verbindung wird hergestellt“ auf den Client Socket und
die erste gültige Antwort. Allein ein noch nicht bereiter Socket löst dabei keinen
Kommunikationsfehler aus. Bei der ersten Kontrolle nach Ablauf von 60 Sekunden meldet die Instanz 202, wenn
der Socket fehlt oder trotz aktiviertem Open inaktiv bleibt. Ein bewusst geschlossener
Socket bleibt auf 104. Sobald er aktiv ist, startet ausserhalb einer laufenden
Fehlerwartezeit sofort `chscan`; nach dessen
Antwort folgt `chnotify` und die Instanz wird aktiv. Eine separate erfolgreiche
RSSI-Abfrage ersetzt diese Bestätigung des Listeners nicht.

Fehlgeschlagene Übertragungen, HTTP-Fehler, abgelaufene Antwortfristen oder der
Abbruch einer bereits laufenden Verbindung bleiben Kommunikationsfehler.
Ebenso bleibt ein fehlgeschlagener Motorstopp auch während der Startphase sichtbar.

Der Watchdog prüft alle fünf Sekunden, ob die Antwortfrist einer gesendeten
Anfrage abgelaufen ist. Bei einem inaktiven Socket wird dieser Timer abgeschaltet:
Die Wiederverbindung übernimmt der native Client Socket. Das Modul wartet auf
dessen Statusmeldung „Aktiv“ (102) und startet dann sofort `chscan`.
Nach erfolgreicher Antwort folgt wieder `chnotify`. Solange eine Long-Poll-Antwort
noch aussteht (das Gerät antwortet spätestens nach 30 Sekunden), wird keine
zusätzliche Anfrage über denselben Socket gesendet.

Während eine vollständig empfangene Antwort auf die Kanalvariablen angewendet
wird, bleibt die Anfrage für weitere Sendungen gesperrt. Erst danach wird direkt
die nächste `chnotify`-Anfrage vorbereitet. So kann der Recovery-Timer während
der Antwortverarbeitung kein zusätzliches `chscan` auslösen. Ein gleichzeitiger
Verbindungsabbruch oder eine bereits gestartete Wiederverbindung bleibt erhalten.

Bleibt der Socket aktiv, aber eine Anfrage schlägt fehl (etwa mit HTTP 500), wird
`chscan` standardmäßig nach zehn Sekunden erneut versucht. Antwortfristen und die
Wiederherstellung eines hängenden TCP-Streams bleiben überwacht.

Beim Anwenden der Konfiguration wird der Socket-Listener vor den HTTP-Abfragen
für Geräteinformationen und RSSI gestartet. Socket-Statusänderungen erscheinen
mit Instanz-ID und Statusnummer im Debug.

Zusätzlich liest das Modul beim Start und beim vorhandenen minütlichen
Info-Termin den Zustand der Schnittstelle aus. Unter `Socketstatus` zeigt der
Geräte-Debug Instanz-ID, Statusnummer, Host, Port, `Open`, den aktiven Parent-Zustand
und die ausstehende Anfrage. Ist der Socket bereits aktiv und geöffnet, aber weder
eine Anfrage noch ein Recovery-Timer ausstehend, startet `chscan` auch dann, wenn
die Statusmeldung verpasst wurde. Ein inaktiver Socket wird dabei nicht geöffnet
oder erneut verbunden.

Erfolgreiche Socket-Antworten setzen Kommunikationsfehler und den Online-Status
zurück. Ein Fehler der separaten RSSI-Abfrage, etwa bei der Namensauflösung, zählt
bei weiterhin antwortendem Socket nicht als Geräteausfall. Ein fehlgeschlagener
Motorstopp bleibt unabhängig davon als Fehler sichtbar.

### Hinweis zu Dimmern

Bei den getesteten zeptrionAIR-Dimmern liefert `chnotify` beim Dimmen nur den Ein-/Aus-Zustand und keinen zuverlässigen tatsächlichen Dimmwert. Deshalb wird ein vorhandener bekannter Dimmwert nicht durch diese Meldung überschrieben.

Bei über IP-Symcon ausgeführten Dimmvorgängen ist der Zielwert bekannt und kann entsprechend geführt werden.

## Rollo und Markise

Rollo und Markise verwenden eine laufzeitbasierte Positionsberechnung.

- **Rollo:** Position und Lamellenposition
- **Markise:** Position ohne Lamellensteuerung

Für Zwischenpositionen werden zeitgesteuerte Fahrbefehle verwendet.

## Modulaufbau

Die Geräteinstanz kommuniziert direkt über einen IP-Symcon Client Socket mit dem jeweiligen zeptrionAIR-Gerät.

```text
Discovery
   ↓
ZeptrionAir Device
   ↓
Client Socket
   ↓
zeptrionAIR zApp
```

Es wird kein zusätzlicher Splitter benötigt.

## Discovery

Die Discovery-Instanz sucht nach zeptrionAIR-Geräten im Netzwerk und liest die benötigten Geräte- und Kanalinformationen aus.

Unterstützt werden die zeptrionAIR-mDNS-Dienste `_zapp._tcp` sowie für ältere Geräte `_http._tcp`.

Beim Erstellen eines gefundenen Geräts wird die benötigte Kette aus **ZeptrionAir Device → Client Socket** automatisch angelegt.

## Versionen

### Version 1.8
- Läuft beim erneuten Öffnen des Client Sockets die Verbindungsfrist ab, erscheint die Meldung „Waiting for connect timed out“ im Instanz-Debug unter RECOVERY. Die Instanz bleibt auf 202 und wartet auf die Wiederverbindung durch Symcon. Bei Socketstatus 102 startet sofort `chscan`, danach folgt bei gültiger Antwort `chnotify`.
- Der Listener behält laufende Anfragen beim erneuten Start am selben Socket. Empfang, Statuswechsel und Timer koordinieren ihre Zugriffe pro Instanz.
- Nur HTTP 200 mit passendem XML und gültigen Kanalwerten bestätigt die Verbindung. Eine leere XML-Meldung `<chnotify/>` ist zulässig. Die Grenzen liegen bei 4 KiB für den HTTP-Header und 16 KiB für den Inhalt. Unterstützt werden Content-Length und vollständige XML-Dokumente ohne Längenangabe. Transfer-Encoding wird abgewiesen.
- Nach einem Kommunikationsfehler am aktiven Socket gilt die Wiederholungsfrist von standardmässig zehn Sekunden auch bei zusätzlichen Statusmeldungen. Ein inaktiver Socket bleibt unter Kontrolle von Symcon.
- Der bestehende minütliche Infotermin prüft die Startfrist von 60 Sekunden und holt verpasste Statuswechsel nach.

### Version 1.7
- Neue Bedienbefehle lösen ältere Szenen und Fahrten desselben Kanals erst nach erfolgreichem Versand ab. Timer und Bedienung sind je Instanz synchronisiert.
- Nach einem Neustart werden Lernfahrten und ausstehende Szenen verworfen. Bei einem noch fälligen oder höchstens fünf Sekunden überfälligen Motorstopp sendet das Modul nur `stop`. Ältere oder bereits fehlgeschlagene Stopps melden Status 202. In diesem Fall Position prüfen und Stopp manuell ausführen.
- Lernfahrten benötigen eine aktive Statusverbindung. Neue Fahrzeiten werden erst nach beiden Messungen gemeinsam übernommen.
- Smart-Taster-Debugausgaben enthalten keine Programmierdaten oder Callback-Token mehr.
- Eine einzelne Statusabfrage aktiviert kein Dauerpolling. Kanal-Istwerte folgen jeder numerischen Statusmeldung, auch nach −1.
- Bedienungsvariablen werden nach erfolgreicher Übertragung aktualisiert.

### Version 1.6
- Fehler beim Anlegen der Geräte behoben.

### Version 1.5
- Verbesserung der Kommunikation mit den Schaltern.

### Version 1.4
- Kleine Modifikationen und Fehlerverbesserung.

### Version 1.3
- Weiter Modifikationen an der Logik zur Rückgabe der Rollostellung bei Schalterbetätigung.

### Version 1.2
- Umbau auf CHNOTIFY Kommunikation um das aggressive Polling zu verhindern.

### Version 1.1
- Der Modulcode wurde überarbeitet und auf Store-Kompatibilität geprüft.

### Version 1.0
- Initiale Version

### Entwicklung

- Zentrale Kommunikation der Geräteinstanzen über den zeptrionAIR Splitter
- Smart-Taster-Konfiguration über zentralen WebHook
- Smart-Taster-Ziele für IP-Symcon Variablen, Skripte und eingebundene zeptrionAIR Geräte
- Koordinierte Gerätekommunikation bei Polling und Smart-Taster-Programmierung

## Branches

- **main** – stabil
- **beta** – Testversion
- **development** – laufende Entwicklung

## Voraussetzungen

- IP-Symcon ab Version 8.2
- Feller zeptrionAIR
- Netzwerkverbindung zwischen IP-Symcon und den verwendeten zeptrionAIR-Geräten

## Zugriff auf die Smart-Taster-Konfiguration

Das Smart-Taster-Webinterface wird über **„Smart-Taster konfigurieren“** im
Symcon-Konfigurationsformular geöffnet. Dieser Link enthält einen eigenen
Zugangsschlüssel und sollte vertraulich behandelt werden. Direkte Aufrufe des
Hook-Pfads ohne Schlüssel werden abgewiesen. Nach dem Modulupdate die
Geräteinstanz einmal übernehmen und das Webinterface über diesen Button neu
öffnen; alte Lesezeichen ohne Schlüssel funktionieren nicht mehr.

Der Gerätecallback verwendet weiterhin sein separates Token. Bereits
programmierte Smart-Taster müssen wegen des neuen Administrationszugangs nicht
neu programmiert werden.

Bei neu gespeicherten Dimmer-Szenen werden Helligkeit und Ein-/Aus-Zustand getrennt
geführt. Bestehende AUS-Szenen bitte erneut im gewünschten AUS-Zustand speichern,
damit auch deren Schaltzustand als Referenz erfasst wird.

Ein fehlgeschlagener zeitgesteuerter Motorstopp wird insgesamt höchstens dreimal
versucht. Nach einem unsicheren ersten Übertragungsversuch verwenden Wiederholungen
den API-Befehl `stop`. Bleiben alle Versuche erfolglos, meldet die Instanz einen
Fehler und behält den unbestätigten Stoppzustand. Dann den Stopp über die
Bedienungsvariable oder `ZEPA_Stop` erneut ausführen und die reale Position prüfen.

## Entwicklung und Regressionstests

Die lokalen Tests benötigen PHP mit cURL und SimpleXML:

```bash
bash tests/run.sh
```

Mit `PHP_BIN=/pfad/zu/php bash tests/run.sh` kann eine alternative PHP-CLI verwendet
werden. Die Tests verwenden kleine Symcon-Testadapter und einen lokalen
HTTP-Fixture-Server; sie senden keine Befehle an reale Geräte. Sie prüfen unter
anderem Zugriffsschutz, Listener-Recovery, Lamellenstopps, unbekannte Zustände,
Szenenreferenzen, die vollständige 730-Byte-Grenze sowie das Anlegen und
Aktualisieren der Bedienungsvariablen mit den dokumentierten Enumeration-Optionen.
Integrationstests mit IP-Symcon 8.2 und der tatsächlichen Gerätefirmware bleiben
zusätzlich erforderlich.

Änderungen werden ausschließlich auf dem Branch **development** veröffentlicht.
