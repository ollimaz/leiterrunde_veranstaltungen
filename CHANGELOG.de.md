# Änderungen

Was sich für euch ändert. Ältere Versionen: https://github.com/ollimaz/leiterrunde_veranstaltungen/releases

## 0.0.60 – 2027-01-02

### Neu

- **Regelmäßige Treffs:** Der neue Menüpunkt ist für alles, was immer wieder stattfindet und keine Anmeldung braucht, zum Beispiel eine wöchentliche Gruppe. Tragt Rhythmus, Uhrzeit, Ort und Alter ein, dazu Pausen wie Ferien. Familien sehen die nächsten Termine auf der Website, in der Übersicht aller Veranstaltungen.

### Geändert

- **Termine sind umgezogen:** Die Termine der Leiterrunde stehen jetzt in der Leiterrunde-App unter „Termine“, mit Einladung, Rückmeldung, Räumen und Autos und in eurem Nextcloud-Kalender. Eure Einträge werden übernommen, und alte Links führen dorthin.

### Nach dem Update

- Aktualisiert zuerst die Leiterrunde-App auf 0.0.21, dann diese App. Für die Treffs braucht die Website das Plugin 3.24.0.

## 0.0.58 – 2027-01-02

### Neu

- **Gespeicherte Orte:** Unter „Orte“ steht jeder Ort, den ihr bisher bei einer Veranstaltung eingetragen habt, mit Karte, Suche und allem, was dort schon war. Die Suche findet auch eure Notizen und die Namen der Veranstaltungen.
- **Notizen für das Team:** Haltet Kontakt, Preis, Betten fest oder was gut war. Das sieht nur das Team und geht nie an die Website.
- **Erst suchen, dann anlegen:** Tragt ihr bei einer Veranstaltung einen Ort ein, schlägt die App gespeicherte vor, auch bei etwas anderer Schreibweise. Ist einer ähnlich, fragt sie nach, bevor sie einen neuen anlegt. Doppelte Einträge lassen sich zusammenführen.
- **Karte mit OpenStreetMap:** Sucht nach einer Adresse oder klickt auf die Karte. Das ist kostenlos und braucht kein Konto.
- **Karte für Familien:** Die Seite einer Veranstaltung auf der Website zeigt Adresse und Karte, wenn der Ort auf der Karte liegt. Je Ort könnt ihr das ausschalten.

### Nach dem Update

- Aktualisiert zuerst das Plugin auf 3.23.2, dann die App. Eure Orte stehen schon in der Liste, liegen aber noch nicht auf der Karte: Ort öffnen, „Bearbeiten“, „Auf der Karte suchen“.
- Karten laden ihre Bilder von OpenStreetMap. Der Dienst erfährt dabei die IP-Adresse von allen, die eine ansehen, auf der Website erst nach einem Klick. Bitte nehmt das in eure Datenschutzerklärung auf.

## 0.0.56 – 2027-01-01

### Neu

- **Mehrere Rollen je Person:** Im Team einer Veranstaltung kann eine Person zum Beispiel Leitung, Erste Hilfe und medizinische Person zugleich sein. Hinter jedem Namen steht „Rollen“: ankreuzen, speichern, fertig. Entfernen und neu hinzufügen ist nicht mehr nötig.
- **Rollen selbst festlegen:** Unter „Einstellungen → Rollen im Team“ könnt ihr Rollen hinzufügen, umbenennen, sortieren und entfernen und festlegen, welche als Leitung zählen. Wer eine umbenannte Rolle hat, behält sie.
- **Leitung auf der Website:** Die Seite einer Veranstaltung nennt die Namen der Leitung. Die anderen aus dem Team erscheinen nur, wenn ihr das bei der Veranstaltung unter „Team“ auswählt, und ihr könnt die Namen dort ganz ausschalten. Die Website bekommt nur die Namen, keine Rollen, Nummern oder Adressen, und nach der Veranstaltung verschwinden sie.

### Nach dem Update

- Aktualisiert zuerst das Plugin auf 3.22.0, dann die App. Danach erscheinen die Namen der Leitung bei allen kommenden Veranstaltungen innerhalb von etwa 20 Minuten. Soll jemand nicht genannt werden, stellt ihr das vorher oder nachher im Team der Veranstaltung um.
- Die Rollen, die ihr bisher eingetippt habt, stehen schon in der Liste. Aus „Kitchen“ wird „Küche“.

## 0.0.55 – 2027-01-01

### Neu

- **Namen in der Datenschutzerklärung füllen sich von selbst:** Schreibt `{vorstand}` oder `{datenschutz}` in den Text, und die Website zeigt die Personen, die diese Aufgabe in der aktuellen Aufgabenliste haben. Die Namen ändern sich nur, wenn jemand eine Aufgabe oder eine Person speichert. Die Website zieht dann innerhalb von etwa 15 Minuten nach. Die Einstellungen zeigen, welche Namen erscheinen, und warnen bei unbekannten Platzhaltern.
- **E-Mail bei geänderter Datenschutzerklärung:** Habt ihr den Text geändert, bietet die App eine E-Mail an alle Familien an, deren Anmeldung noch gespeichert ist, auch bei vergangenen Veranstaltungen. Jede Familie bekommt eine, und verschickt wird erst, wenn ihr es bestätigt. Ein neuer Name aus der Aufgabenliste löst nie eine E-Mail aus.

### Geändert

- **Bankkonto nur noch in Nextcloud:** Familien sehen das Konto, das ihr unter „Einstellungen → Preise und Bankkonto“ für die Veranstaltung ausgewählt habt. Das Konto aus den Einstellungen der Website gibt es nicht mehr. Kostet eine Veranstaltung etwas und hat kein Konto, steht das unter „Offene Punkte“, und bis ihr eins auswählt, lässt sich keine Anmeldung bestätigen. Familien können sich weiter anmelden, und danach bestätigt die App automatische Anmeldungen von selbst.
- **Nextcloud meldet Änderungen an die Website:** Geänderte und gelöschte Anmeldungen und neue Flyer werden sofort gemeldet. Jede Meldung bleibt bis zu einer Woche in einer Warteschlange, bis die Website den Empfang bestätigt. Dafür fragt die Website viel seltener nach.
- **Website-Diagnose:** Unter „Einstellungen → Website-Diagnose“ steht, was auf die Website wartet, ob sie die letzten Meldungen bestätigt hat und was zu tun ist, wenn nicht. „Jetzt senden“ schickt alles sofort.
- **Auf Wunsch nur von festen Adressen:** Auf derselben Seite könnt ihr festlegen, von welchen IP-Adressen die Website sich melden darf, zusätzlich zur Signatur. Am Anfang ist das aus. Das Plugin hat dieselbe Einstellung für Aufrufe aus Nextcloud.

### Nach dem Update

- Bitte prüft unter „Offene Punkte“, ob bei einer Veranstaltung das Bankkonto fehlt. Das Plugin 3.21.0 behält das alte Konto der Website für laufende Veranstaltungen, bis ihr eines auswählt.
- Die Namen brauchen die App Leiterrunde 0.0.18 mit einer Aufgabenliste. Auch die festen Adressen brauchen 0.0.18.
- Die selteneren Nachfragen brauchen das Plugin 3.21.0. Mit einem älteren Plugin läuft alles wie bisher.

## 0.0.51 – 2027-01-01

### Neu

- **Datenschutzerklärung in der App pflegen:** Den Text schreibt ihr unter „Einstellungen → Einverständnis“, genau wie die Teilnahmebedingungen. Die Website zeigt ihn auf einer eigenen Seite, und im Anmeldeformular öffnet er sich am Häkchen „Datenschutz“ als Fenster.
- Zu jeder Anmeldung ist gespeichert, welche Fassung die Familie gesehen hat.

### Nach dem Update

- Das braucht das Plugin 3.20.0 und eine Seite mit dem Shortcode `[leiterrunde_datenschutz]`. Steht unter „Einstellungen → Einverständnis“ noch ein Link zum Datenschutz, leert ihn: Mit Link zählt nur der Link.

## 0.0.50 – 2026-12-31

### Neu

- **Vertraulichkeitshinweis:** Unter jeder E-Mail an Familien steht jetzt, für wen sie bestimmt ist und was bei einem Irrläufer zu tun ist. Den Text könnt ihr unter „Einstellungen → Absender“ ändern.
- **Erinnerung an die Fotos vom Tag:** Während einer Veranstaltung bekommt das Team jeden Abend um 20 Uhr eine Benachrichtigung in Nextcloud, die Fotos vom Tag hochzuladen. Sie öffnet den Fotoordner der Veranstaltung.
- Die Erinnerung kommt nur, wenn die Veranstaltung einen Fotoordner hat, und nur an Personen im Team, die mit einem Nextcloud-Konto verknüpft sind und in diesen Ordner Dateien legen dürfen. Ausschalten könnt ihr sie zusammen mit den anderen Benachrichtigungen: in den Einstellungen der Leiterrunde unter „Nextcloud-Benachrichtigung senden“.

### Nach dem Update

- Mit dem Plugin 3.19.0 steht der Hinweis auch unter den E-Mails der Website. Die erste E-Mail nach der Anmeldung bringt dann außerdem die Teilnahmebedingungen als PDF und den Link zu den Datenschutzhinweisen mit.

## 0.0.49 – 2026-12-31

### Geändert

- **Fotos: nur noch die Frage, ob sie öffentlich sein dürfen.** Das Formular bietet jetzt „Ja, auch öffentlich“ und „Nur intern“ an. Es erklärt dazu, dass ihr Fotos für die angemeldeten Familien und das Team macht.
- **Gar keine Fotos:** Widerspricht eine Familie, tragt ihr „Nein“ im Menü der Anmeldung ein. Frühere Antworten mit „Nein“ bleiben und stehen weiter in der Liste.
- **Datenschutz: Zustimmung bei jeder Anmeldung.** Das Häkchen steht als letztes vor dem Abschicken und ist Pflicht. Tragt bitte unter „Einstellungen → Einverständnis“ den Link zu euren Datenschutzhinweisen ein.
- Habt ihr unter „Einstellungen → Einverständnis“ eine eigene Erklärung zu Fotos geschrieben, prüft bitte, ob sie noch passt.

### Nach dem Update

- Mit dem Plugin 3.18.1 öffnen sich die Teilnahmebedingungen in einem Fenster über dem Formular. Auch das Datenschutz-Häkchen ohne eingetragene Seite braucht diese Version.

## 0.0.48 – 2026-12-31

### Neu

- **Einverständnis bei jeder Anmeldung:** Das Formular fragt jetzt bei allen Veranstaltungen nach der Fotoerlaubnis für jedes Kind, den Datenschutzhinweisen und den Teilnahmebedingungen. Beantwortet eine Familie eine Frage zur Gesundheit, etwa zu Allergien, fragt es auch dafür nach einer Einwilligung.
- **Texte an einem Ort:** Unter „Einstellungen → Einverständnis“ tragt ihr Teilnahmebedingungen, Datenschutzhinweise und die Erklärung zu Fotos ein. Eine Veranstaltung kann eigene Teilnahmebedingungen haben.
- **Teilnahmebedingungen auf der Website:** Den Text pflegt ihr in der App. Der Shortcode `[leiterrunde_teilnahmebedingungen]` zeigt ihn auf einer Seite eurer Website, und das Formular zeigt denselben Text.
- **Familien über Änderungen informieren:** Ändert ihr die Teilnahmebedingungen, bietet die App eine E-Mail an. Sie geht an Familien mit einer Anmeldung zu einer kommenden Veranstaltung, eine E-Mail je Familie, und erst, wenn ihr sie bestätigt. Wer sich schon mit dem neuen Text angemeldet hat, bekommt keine.
- **Fotos auf einen Blick:** Die Liste der Anmeldungen zeigt, von wem ihr keine Fotos machen oder sie nur intern zeigen dürft, und lässt sich danach filtern. Ändert eine Familie ihre Meinung, tragt ihr das im Menü der Anmeldung ein.
- **Nachweis:** Jede Anmeldung zeigt, wann die Familie zugestimmt hat und welchen Text sie dabei gesehen hat.

### Geändert

- **Die bisherige Fotoerlaubnis zieht um:** Das Feld verschwindet aus Vorlagen, Feld-Sets und bestehenden Veranstaltungen, die Antworten bleiben erhalten. Gab es dort nur „ja“ und „nein“, gilt ein „ja“ als „Nur intern“, weil es nichts über eine Veröffentlichung sagt. Die alte Antwort steht weiter in der Anmeldung.

### Nach dem Update

- Tragt die Teilnahmebedingungen ein. Solange sie fehlen, fragt das Formular nicht danach.
- Für die neuen Fragen braucht die Website das Plugin 3.18.0. Ein älteres Plugin fragt nur nach der Fotoerlaubnis.

## 0.0.47 – 2026-12-31

### Neu

- **Bestätigungsmails folgen ihrer Vorlage:** Ändert ihr eine E-Mail-Vorlage, bekommen alle kommenden Veranstaltungen, die deren Text unverändert als Bestätigung nutzen, den neuen Text automatisch. Nach dem Speichern seht ihr, wie viele das waren. Die Website bekommt ihn mit dem nächsten Hintergrund-Abgleich, meist innerhalb von 15 Minuten.
- Veranstaltungen, deren Text ihr selbst geändert habt, behalten ihn. Den neuen Text könnt ihr weiterhin unter „Einstellungen → Aus Vorlage übernehmen“ holen.
- Fehlen einer Veranstaltung Angaben für den neuen Text, nennt die App sie direkt nach dem Speichern.
- Hatte eine Veranstaltung schon vor diesem Update einen älteren Text der Vorlage, müsst ihr den neuen dort einmal von Hand übernehmen.

## 0.0.46 – 2026-12-31

### Neu

- **Offene Punkte:** Über der Liste der Veranstaltungen öffnet „Offene Punkte“ eine Übersicht aller kommenden Veranstaltungen, die nächste zuerst. Sie zeigt je Veranstaltung, welche Angaben noch fehlen und welche Einträge im Zeitplan überfällig sind. „Eintragen“ führt direkt an die richtige Stelle.
- Geprüft werden Ort, Beschreibung, Leitung im Team, Tagesplan bei mehreren Tagen, Preis, Plätze, Anmeldeschluss, Alter, Flyer und leere Platzhalter in der eigenen Bestätigungsmail. Ohne Anmeldung auf der Website fragt die App nicht nach Preis, Plätzen, Anmeldeschluss, Alter und Flyer.
- Braucht eine Veranstaltung etwas nicht, klickt auf „Nicht nötig“. Das könnt ihr jederzeit zurücknehmen.
- Die fehlenden Angaben stehen auch in der Übersicht der Veranstaltung.
- Hat die Vorlage einer Veranstaltung Angaben, die ihr fehlen, führt die Liste direkt zu „Aus Vorlage übernehmen“.

## 0.0.45 – 2026-12-31

### Neu

- **Bestehende Veranstaltungen übernehmen Neues aus der Vorlage:** Ergänzt ihr eine Vorlage, zum Beispiel um Schlagwörter, eine Frage oder eine Frist, können bestehende Veranstaltungen das jetzt auch übernehmen. Öffnet dazu in der Veranstaltung „Einstellungen → Aus Vorlage übernehmen“. Was in der Veranstaltung fehlt, ist schon ausgewählt. Was sie selbst eingetragen hat, bleibt, außer ihr wählt es aus. Fragen, die nur die Veranstaltung hat, werden nie entfernt.
- **Alle Veranstaltungen auf einmal:** Unter „Einstellungen → Veranstaltungsvorlagen“ seht ihr, wenn bestehenden Veranstaltungen etwas aus ihrer Vorlage fehlt, und findet sie auf einer Seite.
- Eine Veranstaltung ohne Vorlage kann so nachträglich eine bekommen. Ohne Vorlage kann sie die Standard-Anmeldefelder übernehmen.

## 0.0.44 – 2026-12-29

### Neu

- **Benachrichtigung bei Änderungen am Zeitplan:** Wenn jemand im Zeitplan einer Veranstaltung etwas hinzufügt, ändert, erledigt oder löscht, bekommt der Rest des Teams eine Benachrichtigung in Nextcloud. Darin steht, wer was geändert hat. Das passiert nur, während die Veranstaltung läuft oder wenn der Eintrag in den nächsten 3 Tagen fällig ist. Frühe Planung bleibt also still.
- Pro Veranstaltung gibt es eine Benachrichtigung, eine neue Änderung ersetzt die ältere. Sie geht nur an Personen im Team, die mit einem Nextcloud-Konto verknüpft sind, und nie an die Person, die etwas geändert hat.
- Ausschalten könnt ihr sie zusammen mit den anderen Benachrichtigungen: in den Einstellungen der Leiterrunde unter „Nextcloud-Benachrichtigung senden“.

## 0.0.43 – 2026-12-29

### Neu

- **Benachrichtigung bei neuen Anmeldungen:** Meldet sich eine Familie über die Website an, bekommt das Team der Veranstaltung eine Benachrichtigung in Nextcloud. Darin steht, ob die Anmeldung bestätigt ist, auf Freigabe wartet oder auf der Warteliste steht.
- Sie geht nur an Personen im Team der Veranstaltung, die mit einem Nextcloud-Konto verknüpft sind und Anmeldungen sehen dürfen. Anmeldungen, die ihr von Hand eintragt, lösen keine aus.
- Ausschalten könnt ihr sie zusammen mit den anderen Benachrichtigungen: in den Einstellungen der Leiterrunde unter „Nextcloud-Benachrichtigung senden“.

## 0.0.42 – 2026-12-29

### Neu

- **Schlagwörter in den Vorlagen:** Unter „Einstellungen → Veranstaltungsvorlagen“ legt ihr jetzt auch die Schlagwörter und die Sichtbarkeit auf der Website fest. Neue Veranstaltungen aus der Vorlage starten damit, und ihr könnt sie je Veranstaltung weiter ändern. Bestehende Veranstaltungen bleiben, wie sie sind.

## 0.0.41 – 2026-12-28

### Neu

- **Sichtbarkeit auf der Website:** Unter „Einstellungen → Website und Flyer“ legt ihr je Veranstaltung fest, ob die Website sie überall zeigt, nur in Listen mit einem bestimmten Schlagwort oder gar nicht. Beim Ausblenden bleibt in Nextcloud alles erhalten, und angemeldete Familien bekommen weiter ihre E-Mails.
- **Schlagwörter:** Gebt einer Veranstaltung zum Beispiel das Schlagwort „minis“. Die Liste `[leiterrunde_veranstaltungen schlagwort="minis"]` zeigt auf der Website dann nur Veranstaltungen mit diesem Schlagwort.
- **Anmeldung ausschalten:** Unter „Einstellungen → Anmeldung“ könnt ihr die Anmeldung über die Website für eine Veranstaltung ganz ausschalten, zum Beispiel für einen Gottesdienst. Die Website zeigt die Veranstaltung dann ohne Formular. Von Hand anmelden könnt ihr weiter. Für eine kurze Unterbrechung gibt es wie bisher „Anmeldung pausieren“.
- **Leitung in der Anmeldebestätigung:** {leitung} füllt sich jetzt von selbst aus. Die App nimmt den Namen der Person, die im Team der Veranstaltung die Rolle „Leitung“ hat. Sind es mehrere, stehen alle Namen da.
- Ändert sich das Team, ziehen die E-Mails der Website von selbst nach.
- **Eine Versicherung für alle Veranstaltungen:** Ihr tragt sie einmal unter „Einstellungen“, „Versicherung“ ein. Sie steht dann überall, wo eine E-Mail {versicherung} verwendet.
- Eine Veranstaltung kann für all das weiter einen eigenen Text haben. Was ihr bei einer Veranstaltung schon eingetragen habt, bleibt und hat Vorrang. Leert das Feld, damit der automatische Wert gilt.
- **E-Mail-Adresse je Veranstaltung:** Unter „Einstellungen → Titel, Datum und Ort“ könnt ihr eine E-Mail-Adresse für die Veranstaltung eintragen. {leitung mail} setzt sie in die E-Mails ein. Persönliche E-Mail-Adressen und Handynummern der Leitung bekommen die Familien nicht.
- Auch in Veranstaltungsvorlagen könnt ihr eine E-Mail-Adresse hinterlegen. Neue Veranstaltungen übernehmen sie.
- **Abgeschlossene Veranstaltungen archivieren:** Unter „Einstellungen → Archivieren“ archiviert ihr eine Veranstaltung, sobald sie vorbei ist. Sie verschwindet dann aus der App und von der Website, und die Daten der Familien werden gelöscht: Namen, Kontaktdaten, Antworten und Nachrichten. Titel, Datum, Kosten und der Plan ohne Namen bleiben im neuen Archiv. Das lässt sich nicht rückgängig machen.
- **Archivierung von selbst:** Jede Veranstaltung hat dafür ein Datum im Zeitplan, 90 Tage nach dem letzten Tag oder so lange, wie ihr Familien ohne Einwilligung aufbewahrt. Ihr könnt es ändern oder entfernen. An dem Tag archiviert die App die Veranstaltung von selbst, außer wenn eine Anmeldung nicht bezahlt ist oder ein Kind noch Taschengeld hat.
- **Abzeichen:** Nach dem Archivieren merkt sich die App, wer dabei war, für das Team und für Kinder, deren Familien dem Speichern zugestimmt haben. Ihr seht es im Team, bei Anmeldungen und bei der Familie: Bronze ab 3 Veranstaltungen, Silber ab 5, Gold ab 10, Platin ab 20.
- Braucht ihr die Teilnehmerliste noch, zum Beispiel für Zuschüsse? Ihr könnt sie vor dem Archivieren als Datei speichern.
- **Ordner für jede Veranstaltung:** In einer Veranstaltung legt ihr unter „Einstellungen → Ordner und Fotos“ mit einem Klick ihren Ordner in „Dateien“ an, zum Beispiel `/Leiterrunde/Aktionen/2027/Zeltlager`. Gibt es den Ordner schon, verwendet ihn die App. Die Übersicht der Veranstaltung verlinkt ihn.
- **Fotos von Eltern:** An derselben Stelle legt ihr einen Fotoordner an, zum Beispiel `/Fotos/2027/Zeltlager`, und entscheidet je Veranstaltung, ob Eltern Fotos hochladen können. Sie bekommen einen Link und brauchen kein Konto. Sie können nur hochladen und sehen keine Fotos, auch nicht die anderer Familien. Die Fotos landen im Unterordner „Von Eltern“. In E-Mails steht {fotolink} für den Link.
- **Fotos für Eltern:** Ein zweiter Link zeigt Eltern nur die Fotos, die euer Team in den Unterordner „Für Eltern“ legt. Von selbst kommt dort nichts hinein. In E-Mails steht {fotogalerie} für diesen Link. Für beide Links gibt es neue Beispieltexte.

### Nach dem Update

- Für Sichtbarkeit, Schlagwörter und das Ausschalten der Anmeldung braucht die Website das Plugin ab Version 3.13.0. Aktualisiert es am besten zuerst.
- Verwendet eure Anmeldebestätigung {leitung mail}, tragt bei der Veranstaltung oder in ihrer Vorlage eine E-Mail-Adresse ein. Ohne Adresse bekommen die Familien die normale Bestätigung statt eures Textes.
- Auch bestehende Veranstaltungen bekommen ein Datum für die Archivierung. Bei Veranstaltungen, die schon lange vorbei sind, liegt es einen Monat nach dem Update. Bis dahin könnt ihr das Datum bei jeder Veranstaltung unter „Einstellungen → Archivieren“ ändern oder entfernen.
- Ordner und Fotos sind zuerst ausgeschaltet. Ihr schaltet sie in den Einstellungen der App unter „Ordner und Fotos“ ein und legt dort auch die Pfade fest. Die Pfade müssen mit einem Gruppenordner beginnen.
- Wird eine Veranstaltung archiviert oder gelöscht, enden beide Links. Ordner und Fotos in „Dateien“ löscht die App nie. Löscht dort bitte Fotos, die ihr nicht mehr braucht.
- Für beide Links auf der Familienseite braucht die Website das Plugin ab Version 3.15.0.

## 0.0.34 – 2026-12-27

### Neu

- **Editor für Anmeldefelder:** Die Felder im Anmeldeformular müsst ihr nicht mehr als JSON schreiben. Ihr könnt sie mit ein paar Klicks hinzufügen, bearbeiten, verschieben und entfernen und bei jedem Feld wählen, welche Art von Antwort es braucht und ob es Pflicht ist. Den Editor gibt es in den Einstellungen einer Veranstaltung unter „Anmeldung“ und ebenso in Vorlagen, in gemeinsamen Feld-Sets und in den Verwaltungseinstellungen.
- In einer Veranstaltung könnt ihr die Felder eines gemeinsamen Feld-Sets mit einem Klick hinzufügen.
- Eine Vorlage zeigt jetzt die Felder, die sie aus ihrem Feld-Set bekommt. Einzelne davon könnt ihr nur für diese Vorlage ändern.
- Benennt ihr ein Feld um, bleiben die bisherigen Antworten zugeordnet.

### Behoben

- **Nur noch eine Mitgliedschaft pro Person:** Meldet sich ein Mitglied für mehrere Veranstaltungen an, bekommt ihr jetzt nur noch eine Anfrage. Eure Entscheidung gilt für alle Anmeldungen dieser Person. Ist sie schon verifiziert, fragt die App nicht noch einmal. Bisher konnte dasselbe Mitglied mehrfach in der Liste stehen, vor allem wenn die Familie ihre Daten nicht dauerhaft speichern lässt.
- Als dieselbe Person zählt, wer denselben Namen und dasselbe Geburtsdatum hat und dazu dieselbe E-Mail-Adresse der Familie oder dieselbe Mitgliedsnummer im selben Verein. Stimmen nur Name und Geburtsdatum, entscheidet weiter ihr. Unter „Mitgliedschaften“ steht dann ein Hinweis, und sobald beide verifiziert sind, wird daraus ein Eintrag.

### Nach dem Update

- Doppelte Mitgliedschaften und Anfragen werden beim Update automatisch zusammengeführt. Wartet noch eine Anmeldung von jemandem, der schon verifiziert ist, wird sie kurz danach bestätigt. Bestätigt ihr eine Veranstaltung von Hand, bleibt das bei euch.

## 0.0.32 – 2026-12-26

### Neu

- **Tagesplan:** Jede Veranstaltung hat jetzt den Reiter „Tagesplan“. Dort plant ihr jeden Tag mit Uhrzeit, Ort, Notizen und Zuständigen, zum Beispiel Programm, Mahlzeiten, Tischdienst oder Nachtwache. Zuständig ist eine Gruppe wie „Zelt 3“, oder es sind Personen aus dem Team. Einen Eintrag könnt ihr gleich für mehrere Tage anlegen.
- Den Tagesplan sehen alle, die Veranstaltungen sehen dürfen. Ändern können ihn alle, die Veranstaltungen bearbeiten dürfen. Auf der Website erscheint er nicht.
- Verschiebt ihr die ganze Veranstaltung, wandert der Tagesplan mit.
- **Normaler Tag in Vorlagen:** In einer Vorlage könnt ihr eintragen, was jeden Tag gleich ist, zum Beispiel Wecken und die Mahlzeiten mit Tischdienst. Neue Veranstaltungen aus dieser Vorlage haben das gleich im Tagesplan. Einzelne Tage könnt ihr weiter ändern, oder einen Eintrag an allen Tagen, an denen er gleich ist. Für bestehende Veranstaltungen gibt es „Normalen Tag eintragen“.
- **Dienste, die weiterwandern:** Unter „Dienste einteilen“ wählt ihr die Tagesleitungen. Wer Tagesleitung ist, hat am nächsten Tag Tischdienst, dann Putzdienst und dann Kiosk, wenn er eingeschaltet ist. Der Tagesplan zeigt, wer welchen Dienst hat.

### Geändert

- **Kiosk nur an den Tagen der Veranstaltung:** Verkäufe zählen jetzt für einen Tag der Veranstaltung. Ihr könnt einen anderen dieser Tage auswählen, und der Kiosk zeigt deutlich, wenn es nicht der heutige ist. Taschengeld könnt ihr weiter jederzeit ein- und auszahlen.

## 0.0.30 – 2026-12-25

### Neu

- **Mitglieder zuerst:** In den Anmeldungen einer Veranstaltung stehen verifizierte Mitglieder jetzt oben, dann Mitglieder, die ihr noch nicht verifiziert habt, dann alle anderen. Innerhalb jeder Gruppe zählt, wer sich zuerst angemeldet hat. Ein Schild am Namen zeigt, wer Mitglied ist.
- **Vorverkauf nur für verifizierte Mitglieder:** Bestätigt ihr während des Vorverkaufs jemand anderen, warnt die App und fragt nach. „Alle bestätigen“ lässt alle ohne verifizierte Mitgliedschaft aus. Kinder mit einer Ausnahme zählen wie Mitglieder.
- **Anmeldung ablehnen:** Eine Anmeldung, die noch nicht bestätigt ist oder auf der Warteliste steht, könnt ihr jetzt ablehnen, ob Mitglied oder nicht. Die Familie bekommt eine eigene E-Mail dazu.
- **Grund beim Ablehnen und Stornieren:** Lehnt ihr eine Anmeldung oder eine Mitgliedschaft ab oder storniert ihr eine Anmeldung, könnt ihr einen Grund angeben. Er steht in der E-Mail an die Familie. Lehnt ihr eine Mitgliedschaft ab, bekommt die Familie jetzt immer eine E-Mail, solange ihre Anmeldung noch offen ist.
- **Mitgliedsnummer ändern:** Leiterrunde-Admins können eine falsche Mitgliedsnummer verbessern, unter „Mitgliedschaften“ und im Menü der Anmeldung.

### Geändert

- Eine Mitgliedschaft könnt ihr jetzt auch direkt im Menü der Anmeldung verifizieren oder ablehnen.

### Behoben

- Der Import der Mitgliederliste kann nicht mehr mit „Interner Fehler“ abbrechen, nachdem die Liste schon gespeichert ist. Danach endeten auch Mitgliedschaften nicht, deren Nummer nicht mehr auf der Liste stand.
- Fehlermeldungen beim Ändern einer Anmeldung sind jetzt auf Deutsch.

### Nach dem Update

- Damit der Grund in den E-Mails steht, braucht die Website das Plugin „Leiterrunde Anmeldung“ ab 3.12.0.

## 0.0.29 – 2026-12-25

### Neu

- **Falsch geschriebenes Kind zusammenführen:** Steht ein Kind wegen eines Tippfehlers doppelt in derselben Familie, könnt ihr die beiden jetzt zusammenführen. Wählt im Menü des Kindes „Mit anderem Kind zusammenführen“ oder verbessert einfach den Namen. Alle Anmeldungen bleiben mit Status, Zahlung und Taschengeld. Gibt es zwei für dieselbe Veranstaltung, sind sie markiert, und ihr storniert die überflüssige.

### Geändert

- **Einzelheiten nur für das Team:** Wer die Berechtigung hat, sieht, wer angemeldet ist. Kontaktdaten, Geburtsdatum, Antworten, Zahlungen und Nachrichten sieht jetzt nur noch das Team der Veranstaltung, und nur das Team kann Anmeldungen ändern. Dafür muss die Person im Team unter „Personen“ mit ihrem Nextcloud-Konto verknüpft sein. Leiterrunde-Admins sehen weiterhin alles. Mit der neuen Berechtigung „Alle Angaben zu Anmeldungen sehen, auch ohne im Team zu sein“ könnt ihr das auch anderen Rollen geben.
- **Familien nur für Admins:** Den Bereich „Familien“ sehen jetzt nur noch Leiterrunde-Admins. Auch Kinder von Hand anmelden können nur noch sie. Unter „Rollen & Berechtigungen“ könnt ihr das mit „Familien lesen“ wieder für andere Rollen öffnen.
- **Plätze auf einen Blick:** Der Balken unter „Anmeldungen“ zeigt jetzt auch Anmeldungen, die noch nicht bestätigt sind, schraffiert und mit Anzahl. Sind es mehr als Plätze, markiert ein Strich den letzten Platz.
- **Bestätigen, obwohl alles voll ist:** Bestätigt ihr eine einzelne Anmeldung, obwohl alle Plätze vergeben sind, fragt die App vorher nach.

### Behoben

- Storniert ihr eine unbezahlte Anmeldung in der Liste, verschwindet jetzt auch der offene Betrag in den Finanzen. Reaktiviert ihr sie, ist er wieder da. Bezahlte Anmeldungen und frühere Stornierungen bleiben, wie sie sind.

### Nach dem Update

- Tragt bei jeder Veranstaltung unter „Team“ ein, wer dabei ist. Sonst sehen dort nur Admins Kontaktdaten, Antworten und Zahlungen.
- Prüft unter „Personen“, ob alle im Team mit ihrem Nextcloud-Konto verknüpft sind. Außerdem brauchen sie die Berechtigung, Anmeldungen zu sehen. Vorstand und Kasse haben sie schon, Leitern gebt ihr sie unter „Rollen & Berechtigungen“.

## 0.0.28 – 2026-12-25

### Neu

- **Kinder von Hand anmelden:** Das Team kann Kinder direkt in Nextcloud anmelden, zum Beispiel bei Anmeldungen auf Papier. Ihr sucht eine bekannte Familie oder legt eine neue an. Damit die Familie dazu E-Mails bekommt, braucht es das WordPress-Plugin ab 3.11.0.
- **Schutz der Familiendaten:** Öffnet ein Konto in kurzer Zeit ungewöhnlich viele verschiedene Familien, wird es langsamer und am Ende gesperrt, bis ihr es in den Einstellungen wieder freigebt. Anmeldungen über die Website betrifft das nie. Die Grenzen könnt ihr ändern oder alles ausschalten.
- **Kiosk mit Taschengeld:** Ihr zahlt Taschengeld ein, und die Kinder kaufen an der Kasse auf dem Laptop ein, mit Bildern der Produkte. Ein Tageslimit gilt für alle, für einzelne Kinder und Tage könnt ihr es ändern. Was nicht mehr ins Guthaben oder Limit passt, wird grau.
- **Verkaufen ohne Internet:** Fällt die Verbindung aus, verkauft ihr einfach weiter. Die Kasse überträgt alles, sobald sie wieder online ist. Nutzt offline nur einen Laptop, lasst die Seite offen und meldet euch erst von Nextcloud ab, wenn alles übertragen ist.
- **Fehler korrigieren:** Jede Buchung im Kiosk lässt sich rückgängig machen und bleibt im Verlauf sichtbar.
- **Nachrichten an Familien:** Schreibt allen Familien einer Veranstaltung oder nur einzelnen. Eine Packliste geht auf Wunsch auch an alle, die sich später anmelden.
- **E-Mail-Vorlagen:** Speichert Texte mit Platzhaltern für Name, Veranstaltung und Preis und verwendet sie wieder.
- **Eigene Anmeldebestätigung:** Für jede Veranstaltung könnt ihr einen eigenen Text hinterlegen. Dafür braucht es das WordPress-Plugin ab 3.11.0.
- **Bankkonto je Veranstaltung:** Ihr wählt, auf welches Konto die Familien überweisen. Dafür braucht es die App Finanzen ab 0.0.11.
- **Belege:** Belege lassen sich direkt auf der Seite der Veranstaltung hochladen und prüfen.

### Geändert

- **Übersichtlichere Veranstaltungsseite:** weniger Reiter, eine Liste mit offenen Aufgaben und alle Einstellungen an einem Ort.
- **Geschwisterpreis:** Er gilt jetzt auch, wenn ein Geschwisterkind erst später angemeldet wird.
- **Eine Bestätigung je Familie:** Bestätigt das Team Geschwister, bekommt die Familie eine gemeinsame E-Mail.
- **Bekannte Familien:** Anmeldungen von Familien, die ihr schon kennt, werden zuverlässiger geprüft.
- **E-Mail-Adresse einer Familie:** Eine Anmeldung ändert die gespeicherte Adresse nicht mehr. Das Team ändert sie unter „Familien“.

### Behoben

- Die App lässt sich jetzt auch auf einer ganz neuen Nextcloud 29, 30, 31 oder 32 installieren. Bisher brach das mit einem Fehler ab. Wer die App schon nutzt, war davon nicht betroffen.

### Nach dem Update

- Vorstand, Kasse und Admins können den Kiosk nutzen. Anderen gebt ihr das Recht unter „Rollen & Berechtigungen“.
- Öffnet jede veröffentlichte Veranstaltung einmal und speichert sie, damit die Website die neuen Angaben bekommt.
- Links zum Zusammenführen von Familien aus E-Mails, die vor dem Update verschickt wurden, gelten nicht mehr. Führt die Einträge dann unter „Familien“ von Hand zusammen.
