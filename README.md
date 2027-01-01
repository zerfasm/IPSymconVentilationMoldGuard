[![IPS-Version](https://img.shields.io/badge/Symcon_Version-6.0+-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
![Code](https://img.shields.io/badge/Code-PHP-blue.svg)
[![License](https://img.shields.io/badge/License-CC%20BY--NC--SA%204.0-green.svg)](https://creativecommons.org/licenses/by-nc-sa/4.0/)

# Lüftung & Schimmelschutz (VentilationMoldGuard)

IP-Symcon-Modul zur Überwachung von Lüftung, Raumklima und Schimmelrisiko eines Raumes.
Weiterentwicklung von [VentilationMonitoring](https://github.com/demel42/IPSymconVentilationMonitoring) von Ch. Damsky.

## 1. Funktionsumfang

- **Fensterüberwachung** (offen/gekippt über Bedingungen), Absenkung der Solltemperatur beim Lüften, Benachrichtigung nach Lüftungsdauer (aus dem Original übernommen)
- **Wandoberflächentemperatur θsi** als Variable (über U-Wert, RT, fRsi, Oberflächensensor oder **Kalibrierung per Thermometer-Messung**)
- **Situation vor der Wand** wählbar: freie Wand, Standard/Ecke, freistehender Schrank, Einbauschrank
- **Taupunkt** innen und außen
- **TF60 / TF70 / TF80**: Oberflächentemperatur, bei der die Raumluft an der Wand 60 / 70 / 80 % relative Feuchte erreicht
- **Relative Feuchte an der Wandoberfläche**, **Sicherheitsabstand θsi − TF80**, **max. schimmelsichere Raumluftfeuchte**
- **Temperaturfaktor fRsi** und Prüfung **Mindestwärmeschutz DIN 4108-2** (fRsi ≥ 0,70)
- **Schimmelrisiko** in 5 Stufen, **kritische Stunden** (24 h / 7 Tage), **Langzeitwarnung** bei mehreren kritischen Tagen, Benachrichtigung
- **Raumtyp** (Wohnraum, Schlafzimmer, Bad, Keller) mit passenden Richtwerten
- **Duscherkennung**: schneller Feuchteanstieg löst eine Lüftungserinnerung aus
- **Sensorüberwachung**: Warnung bei Ausfall oder unplausiblen Messwerten
- **Lüftungsempfehlung** (Raumfeuchte, Oberflächenfeuchte, Feuchtespitzen), **empfohlene Stoßlüftungsdauer**, **Trocknungspotenzial**
- **Absolute und spezifische Feuchte** innen/außen, „Entfeuchten durch Lüften möglich“
- **„Lüften fertig“** als Ansage über Alexa (Modul Echo Remote), mehrere Echo-Geräte, Ruhezeit, Wiederholung
- **Messwerte in der Instanz:** optional Links auf die vier Sensoren (Raum-/Außentemperatur, Raum-/Außenluftfeuchte), damit alle Werte beisammen stehen
- **Lüftungen zählen:** Lüftungen heute, letzte Lüftung (Beginn und Dauer), Lüftungsdauer heute, „Heute ausreichend gelüftet“ (Reset um 0:00 Uhr)
- **Erinnerungen:** „Fenster zu lange offen“ (Heizperiode) und „Lange nicht gelüftet“ (bei hoher Raumfeuchte), jeweils mit Ansage
- **Protokoll** mit Uhrzeit und farbigen Kategorien (Lüftung, Empfehlung, Warnung, Schimmel, Steuerung, Ansage, Fehler), einzeln abschaltbar, Fehler immer, Tagesbilanz um 0:00 Uhr
- **Übersicht aller Räume** (eigene Instanz): Tabelle mit allen Räumen und optionales Tagesprotokoll
- **Variablen in Dummy-Instanzen** thematisch gruppiert (Protokoll, Lüftung heute, Warnungen, Schimmelschutz, Feuchte & Taupunkt, Messwerte), abschaltbar

Alle Float-Variablen haben Profile mit **2 Nachkommastellen** (`VMG.*`).

## 2. Voraussetzungen

- IP-Symcon ab Version 6.0
- Sensoren: Raumtemperatur und -feuchte; für Wandtemperatur zusätzlich Außentemperatur; für Lüftungsbewertung Außenfeuchte. Luftdruck optional (sonst aus der Höhe über NN).

## 3. Installation

1. Den Ordner dieses Zips als eigenes GitHub-Repository hochladen (Repository-Name z. B. `IPSymconVentilationMoldGuard`, die Datei `library.json` muss im Wurzelverzeichnis liegen).
2. In `library.json` und `VentilationMoldGuard/module.json` den Platzhalter `DEIN-GITHUB-NAME` durch den eigenen GitHub-Namen ersetzen.
3. In IP-Symcon: *Kern Instanzen → Modules → Hinzufügen* und die Repository-URL `https://github.com/DEIN-GITHUB-NAME/IPSymconVentilationMoldGuard.git` eintragen.
4. Instanz *Lüftung & Schimmelschutz* anlegen und konfigurieren.

Das Modul hat eigene GUIDs und kann parallel zum Original installiert werden. Es übernimmt keine Einstellungen des Originals automatisch.

## 4. Berechnungsgrundlagen

| Größe | Formel / Quelle |
| :-- | :-- |
| Sättigungsdampfdruck | Magnus, Koeffizienten nach Sonntag (DWD): über Wasser 6,112·exp(17,62·t/(243,12+t)), unter 0 °C über Eis |
| Taupunkt | Umkehrung der Magnus-Formel |
| absolute Feuchte | 216,68 · e / T [g/m³] |
| spezifische Feuchte | 622 · e / (p − 0,378·e) [g/kg]; p = absoluter Luftdruck am Standort, ohne Sensor aus Höhe über NN |
| TFxx | Temperatur, bei der E(TFxx) = e_innen / xx % |
| Schichtwiderstand der Wand | R = 1/U − 0,13 − 0,04 (bzw. R = RT − 0,17) |
| Temperaturfaktor | fRsi = 1 − Rsi / (Rsi + R + 0,04) mit Rsi der gewählten Wandsituation (DIN 4108-2, DIN EN ISO 13788) |
| Wandoberflächentemperatur | θsi = θe + fRsi·(θi − θe) |
| Oberflächenfeuchte | φsi = e_innen / E(θsi) |
| max. Raumfeuchte | φi,max = 80 % · E(θsi) / E(θi) |

Kontrolle mit dem Referenzfall der DIN 4108-2 (20 °C / 50 %, außen −5 °C): TF80 = 12,62 °C, entspricht fRsi = 0,70.

### Situation vor der Wand (Möbel)

Steht ein Schrank vor der Außenwand, kommt kaum warme Raumluft an die Wand. Der innere Wärmeübergangswiderstand Rsi steigt, die Wand wird kälter, die Feuchte an der Wand steigt. Die Raumfeuchte selbst bleibt gleich, daher ändern sich **TF60/TF70/TF80 nicht**, wohl aber Wandtemperatur, Oberflächenfeuchte, Sicherheitsabstand, max. Raumfeuchte und Schimmelrisiko.

| Auswahl | Rsi [m²K/W] | Quelle |
| :-- | :-- | :-- |
| Freie Wandfläche | 0,13 | DIN EN ISO 6946 |
| Standard Schimmelnachweis, Außenecke, Vorhang | 0,25 | DIN 4108-2 |
| Freistehender Schrank/Möbel vor der Wand | 0,50 | DIN 4108-8 |
| Einbauschrank direkt an der Wand | 1,00 | DIN 4108-8 |
| Eigener Wert | frei | z. B. aus Gutachten |

Beispiel innen 20 °C / 50 %, außen −5 °C (TF80 = 12,62 °C):

| Wand | frei | Standard | freistehender Schrank | Einbauschrank |
| :-- | :-- | :-- | :-- | :-- |
| ungedämmter Altbau, U = 1,4 | 15,45 °C / 67 % | 12,51 °C / 81 % (hoch) | 8,47 °C / Tauwasser | 4,22 °C / Tauwasser |
| gedämmt, U = 0,35 | 18,86 °C / 54 % | 17,90 °C / 57 % | 16,13 °C / 64 % | 13,29 °C / 77 % (erhöht) |

(Wandtemperatur / relative Feuchte an der Wand). Ergebnis: Vor ungedämmten Außenwänden sollten Schränke mit mindestens 5 bis 10 cm Abstand stehen oder an Innenwände gestellt werden. Der Mindestwärmeschutz (fRsi ≥ 0,70) wird unabhängig von der Möbelauswahl immer mit Rsi = 0,25 nach DIN 4108-2 bewertet. Für mehrere kritische Stellen eines Raumes (z. B. freie Wand und hinter dem Kleiderschrank) einfach mehrere Instanzen anlegen.

### Schimmelrisiko (Variable „Schimmelrisiko“)

| Stufe | Oberflächenfeuchte φsi | Bedeutung |
| :-- | :-- | :-- |
| 0 Keins | < 60 % | unkritisch |
| 1 Gering | ≥ 60 % | Milben/Feuchte erhöht, beobachten |
| 2 Erhöht | ≥ 70 % (einstellbar) | erste Schimmelarten möglich bei längerer Dauer |
| 3 Hoch | ≥ 80 % (einstellbar) | Schimmelgrenze nach DIN 4108-2 |
| 4 Tauwasser | ≥ 100 % bzw. θsi ≤ Taupunkt | Kondensat an der Wand |

Schimmel wächst nicht sofort: maßgeblich ist, wie lange die Bedingungen anhalten. Deshalb zählt das Modul die **kritischen Stunden** (φsi ≥ Schimmelgrenze) der letzten 24 Stunden und 7 Tage. Ab der eingestellten Dauer (Standard 12 h in 24 h) gibt es eine Benachrichtigung.

**Langzeitwarnung (vereinfachte Dauerbewertung):** Ein Tag gilt als kritisch, wenn die Wandoberfläche an diesem Kalendertag mindestens 12 Stunden (einstellbar) über der Schimmelgrenze lag. Liegen innerhalb von 7 Tagen mindestens 3 solcher Tage vor (einstellbar), wird die Variable „Langzeitwarnung Schimmel“ aktiv und es gibt eine Benachrichtigung. Das ist eine bewusst einfache Faustregel in Anlehnung an DIN 4108-8 und die Erkenntnis, dass Schimmelsporen mehrere Tage mit hoher Oberflächenfeuchte zum Auskeimen brauchen. Ein vollständiges Isoplethenmodell (Temperatur, Feuchte und Material) ist bewusst nicht enthalten, das Modul liefert Richtwerte.

### Raumtyp

| Raumtyp | max. Raumfeuchte | Hinweis |
| :-- | :-- | :-- |
| Wohnraum / Küche | 60 % | Richtwert Umweltbundesamt 40 bis 60 % |
| Schlafzimmer | 55 % | oft kühler, nachts hoher Feuchteeintrag |
| Bad | 70 % | kurze Spitzen nach dem Duschen sind normal und werden über die Duscherkennung behandelt |
| Keller | 65 % | unbeheizt; im Sommer ist Lüften oft nicht sinnvoll (warme Außenluft kondensiert an kalten Wänden) |
| Benutzerdefiniert | frei | eigener Wert |

Der Raumtyp bestimmt die Schwellen der Lüftungsempfehlung. Das Schimmelrisiko selbst wird immer aus der Feuchte an der Wand berechnet.

### Duscherkennung (Feuchtespitzen)

Steigt die Raumfeuchte innerhalb von 10 Minuten um mindestens 10 Prozentpunkte (beides einstellbar), wird „Feuchtespitze erkannt“ aktiv, die Lüftungsempfehlung springt auf „Lüften dringend“ und es gibt eine Benachrichtigung (`HumidityPeak`). Die Spitze endet, wenn die Feuchte wieder nahe am Ausgangswert oder unter dem Richtwert des Raumtyps liegt, spätestens nach 3 Stunden. Funktioniert auch bei Kochen oder Wäschetrocknen.

### Sensorüberwachung

Variable „Sensorstatus“: 0 OK, 1 Keine Aktualisierung (Ausfall), 2 Unplausibler Wert. Ausfall: ein Sensor wurde länger als die eingestellte Zeit (Standard 120 min, 0 = aus) nicht aktualisiert. Plausibilitätsgrenzen: Raumtemperatur −5 bis 45 °C, Außentemperatur −45 bis 50 °C, Feuchte 1 bis 100 %, Luftdruck 700 bis 1100 hPa. Unplausible Werte werden nicht verrechnet; die berechneten Variablen behalten dann ihren letzten Wert. Bei Problemen gibt es eine Benachrichtigung (`SensorFault`), Details stehen im Experten-Bereich. Hinweis: Sensoren, die nur bei Änderung senden, ggf. mit längerer Zeit oder 0 konfigurieren.

### Lüftungsempfehlung

| Wert | Bedeutung |
| :-- | :-- |
| 0 Nicht nötig | Raum- und Oberflächenfeuchte im Rahmen |
| 1 Lüften empfohlen | Raumfeuchte > Richtwert des Raumtyps oder Oberflächenfeuchte ≥ Warnschwelle |
| 2 Lüften dringend | Raumfeuchte > Richtwert + 10 %, Oberflächenfeuchte ≥ Schimmelgrenze oder Feuchtespitze erkannt |
| 3 Lüften nicht sinnvoll | Feuchte zu hoch, aber außen ist die Luft feuchter (z. B. Sommer); Entfeuchter verwenden |
| 4 Fensterlüftung läuft | Fenster offen/gekippt |
| 5 Fenster schließen | Stoßlüftungsdauer in der Heizperiode überschritten oder Lüften trocknet nicht mehr |

Die Stoßlüftungsdauer richtet sich nach der Außentemperatur (≤ −10 °C: 4 min, 0 °C: 5 min, 10 °C: 15 min, 20 °C: 30 min, dazwischen linear).

## 5. Plausibilitätsprüfung der Wandtemperatur im Original

Die Formel des Originals θsi = θi + (0,13 / R)·(θe − θi) ist physikalisch richtig (stationäres Modell). Für die Schimmelbewertung gab es aber folgende Schwachstellen:

1. **Rsi = 0,13 m²K/W** gilt für eine ungestörte, frei angeströmte Wandfläche. Für den Schimmelnachweis schreibt DIN 4108-2 **Rsi = 0,25 m²K/W** vor (Ecken, hinter Möbeln, Vorhänge). Mit 0,13 wurde die Wand für Ecken und Möbelstellungen zu warm berechnet. Beispiel U = 1,4 W/m²K, 20 °C / 50 %, außen −5 °C: Original 15,45 °C, nach DIN 12,51 °C (Oberflächenfeuchte 81 %, also an der Schimmelgrenze), hinter einem Einbauschrank nur 4,22 °C.
2. **Bewertung über Abstand zum Taupunkt (1 K / 2 K)** erkennt erst Tauwasser (100 %), nicht Schimmel (80 %). Im Beispiel 20 °C / 60 % liefert das Original „keine Gefahr“ (3,45 K Abstand), die Wand liegt aber bereits an der Schimmelgrenze von 80 %.
3. **Bezeichnung**: Der Parameter „Gesamtwärmeübergangswiderstand“ ist eigentlich der **Wärmedurchgangswiderstand RT = 1/U** (inkl. Rsi und Rse). Wer z. B. 0,17 (nur Rsi + Rse) einträgt, erhält unsinnige Werte; bei RT < 0,13 lag die berechnete Wand sogar unter der Außentemperatur. Das neue Modul prüft das.
4. **Trägheit**: Das stationäre Modell reagiert sofort auf die Außentemperatur, eine massive Wand braucht Stunden. Optional kann die Außentemperatur für das Wandmodell geglättet werden (Empfehlung 6 bis 24 h).
5. **Sommer**: Ist es außen wärmer als innen, wird die Wand im neuen Modul mit Raumtemperatur angesetzt.
6. **Rundung**: Taupunkt und Wandtemperatur wurden vor der Bewertung auf 1 Nachkommastelle gerundet; jetzt wird ungerundet gerechnet und nur die Anzeige hat 2 Nachkommastellen.

## 6. Konfiguration (Auszug)

| Eigenschaft | Standard | Beschreibung |
| :-- | :-- | :-- |
| Wandmodell | U-Wert | U-Wert, RT, fRsi direkt oder gemessene Oberflächentemperatur |
| U-Wert | 0 | U-Wert der Außenwand in W/m²K (Richtwerte: ungedämmter Altbau 1,2 bis 1,6; 70er/80er 0,6 bis 1,0; EnEV/GEG 0,2 bis 0,28) |
| Situation vor der Wand | Standard (0,25) | freie Wand 0,13, Standard/Ecke 0,25, freistehender Schrank 0,50, Einbauschrank 1,00, eigener Wert |
| Glättung Außentemperatur | 0 h | Trägheit der Wand (0 = aus) |
| Oberflächenfeuchte „Erhöht“ / „Hoch“ | 70 / 80 % | Schwellen der Risikostufen |
| Kritische Dauer | 12 h | Benachrichtigung, wenn so lange in 24 h über der Schimmelgrenze |
| Benachrichtigen ab Risikostufe | Hoch | 0 = nie |
| Raumtyp | Wohnraum | bestimmt die max. Raumfeuchte (60/55/70/65 % oder eigener Wert) |
| Feuchtespitzen erkennen | an | Anstieg um 10 % in 10 min |
| Langzeitwarnung ab | 3 Tage | Tage mit ≥ 12 h über der Schimmelgrenze innerhalb von 7 Tagen |
| Sensorausfall nach | 120 min | 0 = aus |
| Echo-Geräte, Ansagetexte, Ruhezeit | –, 22:00 bis 07:00 | Sprachausgabe „Lüften fertig“ |
| Berechnungsintervall | 1 min | Neuberechnung zusätzlich zu Änderungen der Messwerte |

### Kalibrierung per Thermometer-Messung (ohne bekannten U-Wert)

Wer den U-Wert nicht kennt und die Wand nicht dauerhaft messen kann, misst sie gelegentlich mit einem (Infrarot-)Thermometer:

1. Wandmodell „Messung (Kalibrierung mit Thermometer)“ wählen, Messstelle angeben (freie Wandfläche oder Außenecke/kritische Stelle).
2. Im Aktionsbereich „Wand-Kalibrierung mit Thermometer“ die gemessene Wandtemperatur eintragen und **Messung übernehmen** klicken.
3. Das Modul nimmt dazu die aktuelle Innen- und Außentemperatur der Sensoren, berechnet den Temperaturfaktor f = (θsi − θe)/(θi − θe) und daraus den Wärmedurchlasswiderstand der Wand (R = Rsi,Messstelle/(1 − f) − Rsi,Messstelle − 0,04). Datum und Werte der Messung werden gespeichert und angezeigt.
4. Danach rechnet das Modul dauerhaft mit dieser Wand und der gewählten **Situation vor der Wand** (z. B. Schrank). Eine Messung an der freien Wand reicht also, um auch die Stelle hinter dem Schrank abzuschätzen.

**So wird die Messung gut:**
- Kalter Tag: außen mindestens 10 K kälter als innen (darunter lehnt das Modul ab), besser 15 K und mehr.
- Früh morgens, keine Sonne auf der Außenwand in den Stunden davor, Heizung seit Stunden gleichmäßig in Betrieb, Fenster geschlossen.
- Infrarot-Thermometer mit Emissionsgrad 0,95 (Putz, Tapete, Farbe), senkrecht und aus kurzer Distanz messen; nicht am Heizkörper, nicht hinter Möbeln, nicht direkt neben dem Fenster.
- Am besten 3 bis 5 Punkte messen und den Mittelwert eintragen; die Messung an mehreren kalten Tagen wiederholen und vergleichen.
- Eine massive Wand reagiert träge. Bei stark schwankender Außentemperatur die Glättung (z. B. 12 h) aktivieren; das Modul nutzt dann auch für die Kalibrierung die geglättete Außentemperatur.

### Luftdruck

Für die **spezifische Feuchte (g/kg)** und damit für „Entfeuchten durch Lüften möglich“ wird der **absolute Luftdruck am Standort** (Stationsdruck) benötigt, nicht der auf Meereshöhe reduzierte Wert aus Wetterberichten. Ohne Sensor berechnet das Modul ihn aus der Höhe über NN; das reicht völlig (Fehler durch Wetterschwankungen ca. 2 bis 3 %, auf die Lüftungsentscheidung praktisch ohne Einfluss). Liefert der Sensor bzw. Wetterdienst einen auf Meereshöhe reduzierten Wert (QNH), die Option „ist auf Meereshöhe reduziert“ aktivieren, dann rechnet das Modul mit der Höhe um. Wandtemperatur, Taupunkt, TF-Werte und Schimmelrisiko hängen nicht vom Luftdruck ab.

### Wann ist „Lüften fertig“?

Bei offenem oder gekipptem Fenster in der Heizperiode (außen kälter als „Heizung aus ab“) springt die Lüftungsempfehlung auf **„Fenster schließen“**, sobald das Erste von diesen eintritt:

1. **Feuchte-Kriterium:** Seit dem Öffnen sind 70 % des Feuchteüberschusses abgeführt (absolute Feuchte innen beim Öffnen minus außen), frühestens nach 3 Minuten. Damit ist die **Raumgröße automatisch berücksichtigt**: Ein großer Raum trocknet langsamer, die Meldung kommt entsprechend später.
2. **Zeit-Kriterium:** Die empfohlene Stoßlüftungsdauer ist erreicht (abhängig von der Außentemperatur), sofern keine dringende Feuchte vorliegt.
3. **Obergrenze:** Spätestens nach der doppelten Stoßlüftungsdauer, damit die Wände nicht auskühlen.
4. **Lüften bringt nichts mehr:** Außen ist es absolut feuchter als innen.

Während einer erkannten Feuchtespitze (Duschen) gilt nur das Feuchte-Kriterium bzw. die Obergrenze. Im Sommer (keine Heizperiode) gibt es keine Schließ-Meldung über Zeit, da kein Energieverlust entsteht.

**Rolle der Raumgröße:** Sie muss nicht eingegeben werden. Für Wandtemperatur, Taupunkt, TF-Werte und Schimmelrisiko spielt sie keine Rolle, und „Lüften fertig“ berücksichtigt sie automatisch über das Feuchte-Kriterium.

### Messwerte in der Instanz anzeigen

Schalter im Bereich „Messwerte“ (Standard an). Das Modul legt unter der Instanz **Links** auf die gewählten Sensoren an: Raumtemperatur, Raumluftfeuchte, Außentemperatur, Außenluftfeuchte (nur für belegte Felder), ganz oben in der Reihenfolge. Es sind keine Kopien: angezeigt werden die echten, aktuellen Werte mit dem Profil und der Archivierung des Sensors. Wird ein anderer Sensor gewählt, wird der Link beim Übernehmen angepasst; Ausschalten entfernt die Links. Eigene Umbenennungen der Links bleiben erhalten.

### Protokoll und Variablengruppen

Einstellungen im Bereich „Protokoll und Darstellung“.

**Protokoll** (Variable „Protokoll“, HTML-Box): Liste mit Uhrzeit, farbiger Kategorie und Meldung, neueste oben, höchstens „Maximale Anzahl Einträge“ (Standard 50). Jede Kategorie ist einzeln abschaltbar, nur **Fehler** werden immer protokolliert (auch wenn „Protokoll führen“ aus ist, sie erscheinen dann beim Wiedereinschalten).

| Kategorie | Farbe | Inhalt |
| :-- | :-- | :-- |
| Lüftung | blau | Fenster geöffnet/gekippt, geschlossen nach x min mit Feuchteabfall, zu kurze Öffnung, **Tagesbilanz** um 0:00 Uhr (Anzahl, Minuten, ausreichend; ohne Lüftung „heute nicht gelüftet“) |
| Empfehlung | grün | Lüften empfohlen, dringend, nicht sinnvoll (außen feuchter), nicht mehr nötig, Lüften fertig. Wechsel werden erst nach 3 min gleicher Empfehlung eingetragen (kein Flattern an der Grenze), „Lüften fertig“ sofort |
| Warnung | orange | Raumfeuchte über/wieder unter Richtwert (Hysterese 2 %-Punkte), Feuchtespitze, Fenster zu lange offen, lange nicht gelüftet, Tagesbilanz ohne ausreichende Lüftung bei erhöhter Feuchte |
| Schimmel | lila | Wechsel der Schimmelrisiko-Stufe mit Wandtemperatur, TF80 und Feuchte an der Wand; Langzeitwarnung an/aus |
| Steuerung | türkis | „Lüftung überwachen“, „Benachrichtigung aussetzen“, Temperaturabsenkung gestartet/beendet, Solltemperatur während der Absenkung geändert. Mit Auslöser, soweit Symcon ihn mitliefert: Wochenplan bzw. Ereignis (mit Name), von Hand, Sprachsteuerung, Skript |
| Ansage | grau (Standard aus) | Alexa-Ansagen mit Text und Gerät, wegen Ruhezeit übersprungene Ansagen, gesendete Benachrichtigungen |
| Fehler | rot, immer | Sensorproblem und „Sensoren wieder in Ordnung“, Echo nicht erreichbar, Echo Remote fehlt, Benachrichtigungs- oder Absenkungs-Skript mit Fehler, Solltemperatur nicht setzbar, Konfigurationsfehler |

Laufende Messwerte werden bewusst nicht protokolliert (dafür ist das Archiv da); jede Meldung nennt die Werte zum Zeitpunkt des Ereignisses. Button „Protokoll leeren“ im selben Bereich.

**Variablen in Dummy-Instanzen gruppieren** (Standard an): Direkt an der Instanz bleiben Schimmelrisiko, Lüftungsempfehlung, Fensterzustand, Sensorstatus und die Schalter „Lüftung überwachen“ und „Benachrichtigung aussetzen“ (damit Schaltbefehle, auch per Wochenplan, sicher beim Modul ankommen). Alle anderen Variablen legt das Modul in Dummy-Instanzen unter der Instanz:

| Dummy-Instanz | Inhalt |
| :-- | :-- |
| Protokoll | Protokoll-Liste |
| Lüftung heute | Lüftungen heute, letzte Lüftung (Beginn/Dauer), Lüftungsdauer heute, empfohlene Stoßlüftungsdauer, heute ausreichend gelüftet, Fenster geöffnet um |
| Warnungen | Fenster zu lange offen, lange nicht gelüftet, Feuchtespitze, Langzeitwarnung Schimmel |
| Schimmelschutz (Wand) | Wandtemperatur, Feuchte an der Wand, TF60/70/80, Sicherheitsabstand, max. Raumluftfeuchte, fRsi, Mindestwärmeschutz, kritische Stunden und Tage |
| Feuchte & Taupunkt | Taupunkte, absolute und spezifische Feuchte innen/außen, Trocknungspotenzial, Entfeuchten möglich |
| Messwerte | Links auf die vier Sensoren |

Die Variablen **ziehen um** (keine Kopien, nichts ausgeblendet); ID, Archivdaten und eigene Skripte bleiben erhalten. Sollte Symcon das Verschieben einer Variable einmal verweigern, legt das Modul sie in der Dummy-Instanz neu an und übernimmt den aktuellen Wert (deren Archivdaten beginnen dann neu). Dummy-Instanzen ohne Inhalt entfallen. Namen der Dummy-Instanzen dürfen geändert werden. Ausschalten holt alle Variablen zurück direkt an die Instanz. Ordner und Links aus Version 1.3 werden beim Übernehmen automatisch entfernt.

### Übersicht aller Räume (eigenes Modul)

Zweites Modul derselben Bibliothek: „Lüftung & Schimmelschutz – Übersicht aller Räume“. Einmal fürs ganze Haus anlegen (Instanz hinzufügen, nach „Übersicht“ suchen). Die Raum-Instanzen werden dabei nicht verändert.

- **Variable „Übersicht“** (HTML-Box): eine Zeile je Raum mit Raumtemperatur, Raumfeuchte, Wandtemperatur, TF70, TF80, Schimmelrisiko (farbig), Lüftungsempfehlung (farbig), Lüftungen heute und Lüftungsdauer heute. Ist eine Funktion im Raum aus, steht dort „–“. Inaktive Räume werden blass dargestellt.
- **Räume:** Standard sind alle Instanzen „Lüftung & Schimmelschutz“ automatisch (neue Räume erscheinen von selbst). Alternativ Räume selbst auswählen.
- **Name:** der „Raumname für Ansagen“ der Raum-Instanz, ist er leer, ihr Instanzname.
- **Darstellung:** Tabelle, alle Spalten linksbündig. Ist die Kachel zu schmal, lässt sich die Tabelle seitlich scrollen.
- **Sortierung:** nach Schimmelrisiko (kritischster Raum oben) oder nach Name. Aktualisierung jede Minute (einstellbar).
- **Tagesprotokoll** (optional, Variable „Tagesprotokoll“): täglich um 23:59 Uhr, also vor dem Tagesreset der Räume, eine Zeile je Raum mit Lüftungen, Lüftungsdauer, höchstem Schimmelrisiko des Tages, kritischen Stunden (24 h) und „ausreichend gelüftet“. Aufbewahrung einstellbar (Standard 30 Tage), Button „Tagesprotokoll leeren“.

### Lüftungen zählen und Erinnerungen

Nur wenn eine Fensterbedingung (offen oder gekippt) festgelegt ist. Einstellungen im Bereich „Lüftungen zählen und Erinnerungen“.

- **Lüftungen heute:** Jede Fensteröffnung (offen oder gekippt) ab der Mindestdauer zählt als eine Lüftung, Standard **3 Minuten**. Kürzeres Auf und Zu zählt nicht. Ein Wechsel zwischen offen und gekippt bleibt eine Lüftung. Gezählt wird beim Schließen.
- **Letzte Lüftung (Beginn)** und **Letzte Lüftung (Dauer)** in Minuten. Alle einzelnen Zeiten zeigt die **Archivierung** von „Letzte Lüftung (Beginn)“ (Archivierung für die Variable einschalten).
- **Lüftungsdauer heute:** Summe der gezählten Lüftungen in Minuten.
- **Heute ausreichend gelüftet** (Status mit drei Stufen):
  - **Nicht nötig:** Raumfeuchte lag heute bisher durchgehend unter dem Richtwert des Raumtyps (und die Wandfeuchte unter Stufe „Erhöht“).
  - **Noch offen:** Die Feuchte war heute bei geschlossenem Fenster erhöht, aber es gab noch keine ausreichende Lüftung.
  - **Ja, ausreichend gelüftet:** wird gesetzt, sobald bei einer Lüftung das Fenster **offen** (nicht nur gekippt) mindestens die empfohlene Stoßlüftungsdauer erreicht hat, oder wenn das Feuchte-Kriterium von „Lüften fertig“ erfüllt ist (70 % des Feuchteüberschusses abgeführt, gilt auch gekippt).
- Zähler, Lüftungsdauer heute und „Heute ausreichend gelüftet“ werden **um 0:00 Uhr** zurückgesetzt (Status auf „Nicht nötig“). Eine Lüftung über Mitternacht zählt am Tag, an dem das Fenster geschlossen wird.
- **Fenster zu lange offen:** in der Heizperiode (außen kälter als „Heizung aus ab“), wenn das Fenster offen oder gekippt länger als die eingestellte Zeit ist, Standard **20 Minuten** (0 = aus). Gedacht vor allem für dauerhaft gekippte Fenster: Die Laibung kühlt aus und dort entsteht leicht Schimmel. Einmal je Lüftung: Variable, Ansage und Benachrichtigung `WindowOpenTooLong`. Ergänzt „Lüften fertig“; die Liste „Lüftungsdauer bis zur Benachrichtigung“ aus dem Original bleibt unverändert nutzbar.
- **Lange nicht gelüftet:** wenn seit der letzten gezählten Lüftung mindestens die eingestellte Zeit vergangen ist, Standard **8 Stunden** (0 = aus), das Fenster zu ist **und** die Raumfeuchte über dem Richtwert des Raumtyps liegt. Einmal bis zur nächsten Lüftung: Variable, Ansage und Benachrichtigung `VentilationOverdue`. Fällt der Zeitpunkt in die Ruhezeit, kommt die Ansage danach.

### Sprachausgabe über Alexa (Echo Remote)

Voraussetzung ist das Modul **Echo Remote** aus dem Module Store mit eingerichteten Echo-Geräten. Im Bereich „Sprachausgabe über Alexa“:

- **Echo-Geräte:** Liste, beliebig viele Echo-Remote-Instanzen, je Gerät optional eine Lautstärke (0 = unverändert; sonst wird `ECHOREMOTE_TextToSpeechVolume` genutzt, das die Lautstärke danach zurückstellt, sonst `ECHOREMOTE_TextToSpeech`).
- **Ansage „Lüften fertig“** (Standard an): `Im Raum {room} ist genug gelüftet. Bitte das Fenster schließen.` Wiederholung alle 5 Minuten, solange das Fenster offen bleibt, maximal 2-mal (einstellbar, 0 = keine Wiederholung).
- **Ansage „Lüften dringend“** (Standard aus): bei geschlossenem Fenster, wenn die Empfehlung auf „Lüften dringend“ wechselt.
- **Ansage „Fenster zu lange offen“** (Standard an): `Im Raum {room} ist das Fenster seit {minutes} Minuten offen. Bitte schließen, damit die Wände nicht auskühlen.`
- **Ansage „Lange nicht gelüftet“** (Standard an): `Im Raum {room} wurde seit {hours} Stunden nicht gelüftet. Die Luftfeuchte beträgt {humidity} Prozent.`
- **Platzhalter:** `{room}` (Raumname, leer = Instanzname), `{humidity}` (Raumfeuchte %), `{wallhumidity}` (Wandfeuchte %), `{temperature}` (°C), `{minutes}` (Fenster offen seit Minuten), `{hours}` (Stunden seit der letzten Lüftung, nur bei „Lange nicht gelüftet“).
- **Ruhezeit:** Standard 22:00 bis 07:00 Uhr keine Ansagen.
- **Schutz vor Mehrfachansagen:** „Lüften fertig“ und „Lüften dringend“ werden je Raum frühestens nach 60 Sekunden erneut ausgelöst, auch wenn mehrere Messwerte gleichzeitig eintreffen.
- Die Variable „Benachrichtigung aussetzen“ unterdrückt auch die Ansagen. Mit „Testansage (Alexa)“ im Aktionsbereich lässt sich die Ausgabe prüfen (ignoriert die Ruhezeit).
- Zusätzlich wird das Benachrichtigungs-Script mit dem Grund `VentilationDone` aufgerufen.

### Benachrichtigungs-Script

Gründe (`$_IPS['reason']`): `Duration` (Lüftungsdauer erreicht), `ReduceHumidityImpossible` (Lüften erhöht die Feuchte), `MoldRisk` (Risikostufe erreicht), `MoldCriticalDuration` (kritische Stunden in 24 h überschritten), `MoldLongTerm` (Langzeitwarnung), `HumidityPeak` (Feuchtespitze, z. B. Duschen), `SensorFault` (Sensorausfall oder unplausibler Wert, Details in `SensorProblems`), `VentilationDone` (Lüften fertig), `WindowOpenTooLong` (Fenster zu lange offen), `VentilationOverdue` (lange nicht gelüftet). Zusätzlich werden `instanceID`, `ClosureState`, `RiskOfMoldText` und alle berechneten Werte (z. B. `WallTemperature`, `TF80`, `WallSurfaceHumidity`) übergeben.

```php
<?php
$text = 'Raum ' . IPS_GetName($_IPS['instanceID']) . ': ' . $_IPS['reason'];
if (isset($_IPS['WallSurfaceHumidity'])) {
    $text .= ', Wandfeuchte ' . round((float) $_IPS['WallSurfaceHumidity'], 2) . ' %';
}
// z. B. WFC_PushNotification(12345, 'Lüftung', $text, '', 0);
IPS_LogMessage('VMG', $text);
```

### Absenkungs-Script

Unverändert zum Original: Parameter `instanceID`, `lower` (true/false), `save` (JSON); Rückgabe eines JSON-Objekts mit `save` ersetzt die gesicherten Werte.

## 7. Variablen

| Ident | Typ | Profil |
| :-- | :-- | :-- |
| ClosureState, TriggerTime, MonitorVentilation, SuspendNotification | int/bool | VMG.ClosureState, ~UnixTimestamp, ~Switch, VMG.YesNo |
| SensorStatus | int | VMG.SensorStatus |
| VentilationsToday | int | VMG.Count |
| LastVentilation | int | ~UnixTimestamp |
| LastVentilationDuration, VentilationDurationToday | float | VMG.Minutes |
| VentilationStatusToday | int | VMG.VentilationStatus |
| WindowOpenTooLong, VentilationOverdue | bool | VMG.Alert |
| HumidityPeak, LongTermMoldWarning | bool | VMG.Alert |
| CriticalDays7d | int | VMG.Days |
| VentilationAdvice | int | VMG.VentilationAdvice |
| RecommendedVentilationDuration | float | VMG.Minutes |
| ReduceHumidityPossible | bool | VMG.ReduceHumidityPossible |
| RiskOfMold | int | VMG.MoldRisk |
| WallTemperature, TF60, TF70, TF80 | float | VMG.Temperature |
| WallSurfaceHumidity, MaxIndoorHumidity | float | VMG.Humidity |
| MoldSafetyMargin | float | VMG.Kelvin |
| TemperatureFactor | float | VMG.Factor |
| MinimumInsulation | bool | VMG.MinimumInsulation |
| CriticalHours24h, CriticalHours7d | float | VMG.Hours |
| IndoorDewpoint, OutsideDewpoint | float | VMG.Dewpoint |
| IndoorAbsoluteHumidity, OutsideAbsoluteHumidity | float | VMG.AbsoluteHumidity |
| IndoorSpecificHumidity, OutsideSpecificHumidity | float | VMG.SpecificHumidity |
| HumidityDifference | float | VMG.HumidityDifference |
| Protocol | string | ~HTMLBox |

## 8. Annahmen und Grenzen

- Stationäres, eindimensionales Wandmodell. Wärmebrücken (Ecken, Fensterlaibungen, Rollladenkästen) können deutlich kälter sein; dafür Rsi = 0,25 verwenden oder fRsi der Wärmebrücke direkt eintragen bzw. einen Oberflächensensor nutzen.
- Raumfeuchte wird als gleichmäßig angenommen; hinter Möbeln kann sie lokal höher sein.
- „Kritische Stunden“ werden auf Stundenbasis gezählt; das 24-h-Fenster umfasst daher 24 bis 25 Stunden.
- Das Modul ersetzt keine Bauteilbewertung durch einen Sachverständigen.

## 9. Anhang

### GUIDs

- Bibliothek: `{4600E161-58EE-46E7-A856-36DA93B00786}`
- Modul VentilationMoldGuard: `{22E6B5EE-DC4D-422E-A292-6EC2AD9FAD5C}`
- Modul VentilationMoldOverview (Übersicht aller Räume): `{AD91754F-9FF8-4496-84A1-5056B216DD80}`, Präfix VMGO

### Quellen
- DIN 4108-2 (Mindestanforderungen an den Wärmeschutz), DIN 4108-8 (Vermeidung von Schimmelwachstum in Wohngebäuden), DIN EN ISO 13788, DIN EN ISO 6946
- Umweltbundesamt: Leitfaden zur Vorbeugung, Erfassung und Sanierung von Schimmelbefall in Gebäuden; Leitwerte für Kohlendioxid in der Innenraumluft
- Sonntag (1990), Magnus-Koeffizienten; https://www.wetterochs.de/wetter/feuchte.html
- Original: https://github.com/demel42/IPSymconVentilationMonitoring

### Lizenz
CC BY-NC-SA 4.0, siehe [LICENSE.md](LICENSE.md). Siehe auch [CHANGELOG.md](CHANGELOG.md).
