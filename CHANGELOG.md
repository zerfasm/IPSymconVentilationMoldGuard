# Versions-Historie

- 1.6.2 (31.12.2026)
  - Behoben: Ansagen „Lüften fertig“ (samt Benachrichtigung) und „Lüften dringend“ konnten 2- bis 3-mal direkt hintereinander kommen, wenn mehrere Messwerte fast gleichzeitig eintrafen. Dieselbe Ansage wird im selben Raum jetzt frühestens nach 60 Sekunden erneut ausgelöst; die eingestellte Wiederholung bleibt unverändert

- 1.6.1 (14.12.2026)
  - Übersicht: Tabelle wie in 1.6, alle Spalten linksbündig; bei wenig Platz seitlich scrollbar statt abgeschnitten

- 1.6 (14.12.2026)
  - Neu: Modul "Übersicht aller Räume" (eigene Instanz): Tabelle mit Raumtemperatur, Raumfeuchte, Wandtemperatur, TF70, TF80, Schimmelrisiko, Lüftungsempfehlung, Lüftungen und Lüftungsdauer heute für alle Räume; optional Tagesprotokoll um 23:59 Uhr

- 1.5 (11.12.2026)
  - Entfernt: Lüftungswärmeverlust (Leistung, Energie je Lüftung und Tag) samt Eingaben Raumfläche, Raumhöhe und Luftwechsel. Vorhandene Variablen und die Dummy-Instanz "Energie" werden beim Übernehmen gelöscht

- 1.4 (11.12.2026)
  - Änderung: Variablen werden in Dummy-Instanzen gruppiert (Protokoll, Lüftung heute, Warnungen, Schimmelschutz (Wand), Feuchte & Taupunkt, Messwerte, Energie) statt in Ordnern mit Links. Die Variablen ziehen um, nichts wird mehr ausgeblendet; IDs und Archivdaten bleiben erhalten
  - Ordner, Links und ausgeblendete Variablen aus 1.3 werden beim Übernehmen automatisch aufgeräumt
  - Schalter "Lüftung überwachen" und "Benachrichtigung aussetzen" bleiben direkt an der Instanz

- 1.3 (09.12.2026)
  - Neu: Protokoll (Variable "Protokoll", HTML-Box) mit Uhrzeit und farbigen Kategorien Lüftung, Empfehlung, Warnung, Schimmel, Steuerung, Ansage und Fehler; jede Kategorie einzeln abschaltbar, Fehler immer; Tagesbilanz um 0:00 Uhr ("heute nicht gelüftet" bei 0 Lüftungen); Auslöser bei Schaltungen (z. B. Wochenplan); Button "Protokoll leeren"
  - Neu: Variablen in Ordnern gruppiert (Lüftung heute, Warnungen, Schimmelschutz, Feuchte & Taupunkt, Messwerte, Energie, Steuerung) über Links, Originale ausgeblendet; abschaltbar

- 1.2 (07.12.2026)
  - Neu: Schalter "Messwerte in der Instanz anzeigen" (Standard an): Links auf Raumtemperatur, Raumluftfeuchte, Außentemperatur und Außenluftfeuchte unter der Instanz

- 1.1.2 (07.12.2026)
  - Fix: Eine leere Fensterbedingung (ohne Regel) wurde als erfüllt gewertet und meldete dauerhaft "Fenster offen". Leere Bedingungen gelten jetzt als nicht festgelegt.
  - Aktivitätsprotokoll zeigt bei Fensterwechseln die Werte der Fensterkontakte (Fehlersuche)
  - Lüftungsempfehlung "Lüftung läuft" heißt jetzt "Fensterlüftung läuft" (Verwechslung mit Badlüfter)

- 1.1.1 (07.12.2026)
  - Änderung: "Heute ausreichend gelüftet" ist jetzt ein Status mit drei Stufen (Nicht nötig / Noch offen / Ja, ausreichend gelüftet) statt Ja/Nein, damit es nicht der Lüftungsempfehlung widerspricht. Die alte Ja/Nein-Variable wird beim Übernehmen entfernt (neue Variable, Archivdaten der alten gehen verloren).

- 1.1 (07.12.2026)
  - Neu: Lüftungen zählen (nur mit Fensterbedingung): "Lüftungen heute" ab einstellbarer Mindestdauer (Standard 3 min), "Letzte Lüftung (Beginn)" und "(Dauer)", "Lüftungsdauer heute", "Heute ausreichend gelüftet"; Reset um 0:00 Uhr
  - Neu: Erinnerung "Lange nicht gelüftet" (Standard 8 h ohne Lüftung und Raumfeuchte über Richtwert) mit Ansage und Benachrichtigung VentilationOverdue
  - Neu: Warnung "Fenster zu lange offen" (Heizperiode, Standard 20 min, auch gekippt) mit Ansage und Benachrichtigung WindowOpenTooLong
  - Neuer Platzhalter {hours} für Ansagen

- 1.0.1 (07.12.2026)
  - Komplett auf Deutsch: Formular, Variablennamen, Profile, Meldungen und Aktivitätsprotokoll direkt in Deutsch (keine Abhängigkeit mehr von der Symcon-Übersetzung)
  - Bestehende Instanzen: Variablen mit dem früheren englischen Standardnamen werden bei "Änderungen übernehmen" automatisch umbenannt
  - Behoben: Profil-Assoziationen wurden nicht angelegt (Warnungen "Undefined array key Value" / "Assoziation kann für Boolean-Profil nicht gelöscht werden"); Profile werden beim nächsten Übernehmen sauber neu aufgebaut
  - Hilfsfunktionen in libs/ModuleHelper.php mit Präfix VMG_ und protected (Konflikt mit IPSModule::MaintainAction behoben)

- 1.0 (06.12.2026)
  - Erstveröffentlichung als eigenständiges Modul "Lüftung & Schimmelschutz" (eigene GUIDs, Präfix VMG), basierend auf VentilationMonitoring 1.8.1
  - Neu: Wandoberflächentemperatur als Variable
  - Neu: TF60, TF70, TF80, relative Feuchte an der Wandoberfläche, Sicherheitsabstand zu TF80, max. schimmelsichere Raumfeuchte
  - Neu: Temperaturfaktor fRsi und Prüfung Mindestwärmeschutz DIN 4108-2 (fRsi >= 0,70)
  - Neu: Wandmodell wahlweise über U-Wert, RT, fRsi oder Oberflächensensor
  - Neu: Auswahl der Situation vor der Wand (frei 0,13 / Standard 0,25 / freistehender Schrank 0,50 / Einbauschrank 1,00 / eigener Wert); Berechnung über den Schichtwiderstand der Wand
  - Neu: optionale Glättung der Außentemperatur (Trägheit der Wand)
  - Neu: Schimmelrisiko in 5 Stufen nach Oberflächenfeuchte (statt Taupunktabstand), mit Hysterese
  - Neu: kritische Stunden (24 h / 7 Tage) und Benachrichtigung bei Schimmelrisiko
  - Neu: Langzeitwarnung (Tage mit >= 12 h über der Schimmelgrenze innerhalb von 7 Tagen)
  - Neu: Raumtyp (Wohnraum, Schlafzimmer, Bad, Keller, benutzerdefiniert) mit Richtwerten
  - Neu: Duscherkennung (schneller Feuchteanstieg) mit Lüftungserinnerung
  - Neu: Sensorüberwachung (Ausfall, unplausible Werte)
  - Neu: Kalibrierung des Wandmodells per sporadischer Thermometer-Messung (Wandmodell "Messung", Messung übernehmen, Datum gespeichert)
  - Neu: Luftdruck-Variable optional als auf Meereshöhe reduzierter Wert (QNH) mit Umrechnung über die Höhe
  - Neu: Lüftungsempfehlung (Raumfeuchte, Oberflächenfeuchte), empfohlene Stoßlüftungsdauer, Trocknungspotenzial
  - Neu: Lüftungswärmeverlust (Leistung, Energie je Lüftung und Tag), Raumgröße als Fläche und Höhe
  - Neu: "Lüften fertig" (Feuchte-, Zeit- und Obergrenzen-Kriterium) mit Ansage über Alexa (Echo Remote, mehrere Geräte, Lautstärke, Ruhezeit, Wiederholung) und Benachrichtigung VentilationDone
  - Neu: Luftdruck optional (Ersatz über Höhe über NN)
  - Neu: Fensterbedingungen optional (reine Raumklima-Überwachung möglich)
  - Änderung: alle Float-Variablen mit Profilen mit 2 Nachkommastellen; Rechenwerte werden nicht mehr vorab auf 1 Nachkommastelle gerundet
  - Änderung: keine Git-Submodule mehr nötig (CommonStubs entfernt), Formular als form.json
  - Fix: Kalibrierung prüft Mindest-Temperaturdifferenz; Wechsel offen/gekippt startet keine neue Lüftungsphase
