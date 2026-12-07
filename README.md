# Matter Thread Map

**Deutsch** | [English](README.en.md)

> [!IMPORTANT]
> **Status: Beta – echte Daten aus Symcon Matter sind noch nicht möglich. Wir arbeiten daran.**
>
> Die Karte braucht die Thread-Nachbartabellen der Geräte. Symcon liest diese intern bereits
> (Matter Konfigurator → Geräteinformationen → *Verbindung analysieren*), gibt sie aber bis
> einschließlich **Symcon 9.1** nicht an PHP-Module weiter. Eine passende Funktion
> (z. B. `MATTER_GetConnectionInfo` oder `MATTER_ReadAttribute`) ist bei Symcon angefragt.
>
> **Was heute funktioniert:** die Kachel mit **Demo-Daten** und die Datenquelle
> **OpenThread Border Router** (nur mit eigenem OTBR, nicht mit Aqara, HomePod, Nest oder DIRIGERA).
>
> Sobald Symcon die Funktion bereitstellt, folgt ein Update – über **Aktualisieren** in Module Control.
> Bitte dazu keine neuen Issues anlegen, der Stand wird hier aktualisiert.

IP-Symcon-Modul, das das Thread-Netz deiner Matter-Geräte als interaktive Netzwerkkarte in der
Kachel-Visualisierung zeigt – angelehnt an die Netzwerkkarte von Zigbee2MQTT.

![Netzwerkkarte](docs/karte.png)

## Inhaltsverzeichnis

1. [Funktionsumfang](#funktionsumfang)
2. [Voraussetzungen](#voraussetzungen)
3. [Installation](#installation)
4. [Einrichtung](#einrichtung)
5. [Datenquellen](#datenquellen)
6. [Lesefunktion für Symcon Matter](#lesefunktion-für-symcon-matter)
7. [Grenzen](#grenzen)
8. [PHP-Befehlsreferenz](#php-befehlsreferenz)
9. [Tests](#tests)
10. [Änderungshistorie](#änderungshistorie)
11. [Entstehung](#entstehung)
12. [Haftungsausschluss](#haftungsausschluss)

## Funktionsumfang

- **Knoten nach Thread-Rolle:** Leader (Sechseck), Router, REED (routerfähig), Endgerät, schlafendes Endgerät (gestrichelt).
- **Border Router** mit „BR“-Markierung. Fremde Knoten (HomePod, DIRIGERA, Nest …) erscheinen kursiv und hohl.
- **Verbindungen nach Linkqualität** (LQI 0–3) eingefärbt: Router-Links durchgezogen, Eltern–Kind gestrichelt.
- **Bedienung:** Zoomen (Mausrad / zwei Finger), Verschieben, Knoten ziehen. Doppelklick löst festgehaltene Knoten.
- **Details per Klick:** Rolle, RLOC16, Router-ID, Extended Address, Node-ID und alle Verbindungen mit LQI und RSSI.
- **Schalter** für Endgeräte und LQI/RSSI-Beschriftung, Knopf **Aktualisieren** direkt in der Kachel.
- **Kopfzeile** mit Netzname, Kanal, PAN-ID, Anzahl Router/Endgeräte und schwacher Verbindungen.
- **Automatische Aktualisierung** in einstellbarem Intervall.
- Passt sich hellem und dunklem Design an.

![Details](docs/details.png)

## Voraussetzungen

- IP-Symcon ab Version 8.2 mit Matter-Unterstützung (Linux, SymBox oder Docker mit Host-Netz; Matter läuft nicht unter Windows).
- Matter-Geräte über Thread, eingebunden über den **Matter Konfigurator**.
- Kachel-Visualisierung.

## Installation

### Über Module Control (empfohlen)

1. In der Symcon-Konsole **Kern-Instanzen → Module Control** öffnen.
2. Auf **Hinzufügen** klicken und die folgende URL eintragen:

   ```
   https://github.com/reblade69/SymconMatterThreadMap.git
   ```

3. Bestätigen. Das Modul wird geladen.

Updates gibt es später in Module Control über den Button **Aktualisieren** beim Eintrag „Matter Thread Map“. Danach die Instanz einmal öffnen und auf **Übernehmen** klicken sowie die Kachel-Visualisierung im Browser neu laden.

### Manuell auf der SymBox / dem Server

Den Repo-Ordner nach `/var/lib/symcon/modules/` kopieren, sodass `library.json` direkt im Ordner `SymconMatterThreadMap` liegt, und Symcon neu starten:

```bash
sudo mkdir -p /var/lib/symcon/modules
sudo git clone https://github.com/reblade69/SymconMatterThreadMap.git /var/lib/symcon/modules/SymconMatterThreadMap
sudo systemctl restart symcon
```

## Einrichtung

1. Im Objektbaum **Instanz hinzufügen → Matter Thread Map** wählen.
2. Die Instanz startet mit **Demo-Daten**, damit die Karte sofort sichtbar ist.
3. Die Instanz in der Kachel-Visualisierung als Kachel hinzufügen (am besten groß oder im Vollbild).
4. Unter **Datenquelle** „Symcon Matter“ wählen und auf **Übernehmen** klicken.
5. Mit **Karte jetzt aktualisieren** oder dem Knopf in der Kachel einlesen.

Fremde Thread-Knoten erscheinen zunächst als „Thread 0x…“. Unter **Namen für fremde Thread-Knoten** kannst du ihnen über die Extended Address (steht in der Detailansicht) einen Namen geben und sie als Border Router markieren.

## Datenquellen

| Quelle | Woher die Karte kommt |
|---|---|
| Symcon Matter | Jedes Matter-Gerät wird über den Cluster *Thread Network Diagnostics* (0x0035) gefragt: Rolle, Nachbartabelle, Routentabelle. Die eigene Thread-Adresse kommt aus *General Diagnostics* (0x0033). |
| OpenThread Border Router | `GET http://<otbr>:8081/diagnostics` liefert die Sicht des ganzen Netzes, auch fremder Router. Nur mit einem eigenen OTBR, nicht mit HomePod, Nest oder DIRIGERA. |
| OTBR + Symcon Matter | Topologie vom OTBR, Namen der Matter-Geräte aus Symcon. |
| Demo-Daten | Erfundenes Netz zum Ausprobieren. |

## Lesefunktion für Symcon Matter

Symcon dokumentiert bisher keine öffentliche PHP-Funktion, mit der man beliebige Matter-Attribute liest. Das Modul sucht deshalb unter allen registrierten `MATTER_*`-Funktionen nach einer Lesefunktion (Name enthält „Read“ und „Attribute“) und belegt die Parameter anhand ihrer Namen.

Wird nichts gefunden, steht das in der Instanzkonfiguration. Dann:

1. **Matter-Funktionen anzeigen** klicken. Das listet alle `MATTER_*`-Funktionen deiner Symcon-Version mit Parametern.
2. Die passende Funktion als Vorlage eintragen, z. B.

   ```
   MATTER_ReadAttribute({controller}, {node}, {endpoint}, {cluster}, {attribute})
   ```

   Platzhalter: `{controller}` (Matter Controller), `{instance}` (Geräte-Instanz), `{node}`, `{endpoint}`, `{cluster}`, `{attribute}`. Feste Zahlen und `'Text'` sind erlaubt.
3. Mit **Node-ID** und **Lesen testen** prüfen, was zurückkommt (Schnittstellen, Rolle, Nachbartabelle).

Rückgaben als Array oder JSON-Text, mit Feldnamen oder Feld-IDs, Adressen als Zahl, Hex oder Base64 werden erkannt.

## Grenzen

- Die Karte zeigt nur Verbindungen, die ein abgefragtes Gerät meldet. Verbindungen **zwischen zwei fremden Routern** (z. B. HomePod ↔ HomePod) sind nur mit der OTBR-Quelle sichtbar.
- Schlafende Geräte (ICD) werden standardmäßig nicht befragt, um die Batterie zu schonen. Ihre Verbindung kennt das Elternteil; den Namen ordnet das Modul über die einmal gelesene Thread-Adresse zu.
- LQI ist die Thread-Linkqualität 0–3 (3 = sehr gut), RSSI in dBm.

## PHP-Befehlsreferenz

```php
MTM_UpdateMap(int $InstanzID): bool      // Netz neu einlesen
MTM_GetSnapshot(int $InstanzID): string  // letzte Karte als JSON (Knoten, Verbindungen, Statistik)
```

## Tests

```bash
php tests/run.php                                                   # Logik, ohne Symcon
git clone https://github.com/symcon/SymconStubs.git tests/stubs
php tests/ModuleTest.php                                            # Modul gegen die Symcon-Stubs
```

## Änderungshistorie

### 0.1
- Hinweis: Live-Daten aus Symcon Matter warten auf eine Lesefunktion von Symcon (siehe Status oben).
- Erste Version: Kachel mit Netzwerkkarte, Datenquellen Symcon Matter, OpenThread Border Router und Demo.

## Entstehung

Dieses Modul wurde von Reblade gemeinsam mit **Claude** (KI-Assistent von Anthropic) entwickelt.
Konzept, Tests auf dem eigenen System und Freigabe liegen bei Reblade; große Teile des Codes und der
Dokumentation hat Claude geschrieben.

## Haftungsausschluss

Die Nutzung dieses Moduls erfolgt **auf eigene Gefahr**. Die Software wird „wie besehen“ (*as is*)
bereitgestellt, **ohne jede Gewährleistung oder Garantie**, weder ausdrücklich noch stillschweigend,
insbesondere nicht für Funktionsfähigkeit, Fehlerfreiheit oder Eignung für einen bestimmten Zweck.

Soweit gesetzlich zulässig, übernehmen die Autoren **keine Haftung** für Schäden jeglicher Art, die
aus der Nutzung oder Nichtnutzung des Moduls entstehen – etwa Abstürze, Fehlfunktionen oder
Datenverlust in IP-Symcon, Störungen von Geräten oder des Matter-/Thread-Netzes. Bitte vor der
Installation ein Backup der Symcon-Installation anlegen.

Dies ist kein offizielles Produkt der Symcon GmbH, von Anthropic oder eines Geräteherstellers.
Alle genannten Marken gehören ihren jeweiligen Inhabern.
