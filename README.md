# Frekvens

Visar aktuell frekvens i elnätet på en webbsida. Mätvärden (decimaltal) tas emot
över MQTT och visas i ett diagram som uppdateras direkt när nya värden kommer in.

- Diagram 49,5–50,5 Hz med röda gränslinjer vid **49,8** och **50,2 Hz**
- Tidsperiod 5 min / 15 min / 1 h / 6 h / 24 h
- Stort aktuellt värde med status (inom normalband / över / under)
- Lägst, högst och medel för vald period, plus tabell med senaste värden
- Ljust och mörkt tema (följer systemet), fungerar i mobil

Data sparas **endast i RAM** i högst 24 timmar och försvinner vid omstart.

## Snabbstart

```bash
docker build -t frekvens .
```

```bash
docker run -d --name frekvens -p 8080:8080 \
  -e MQTT_HOST=192.168.1.10 \
  -e MQTT_TOPIC=grid/frequency \
  frekvens
```

Öppna sedan <http://localhost:8080>.

### Prova utan riktig mätare

Kör med en medföljande Mosquitto-broker och en simulator som publicerar
realistiska frekvensvärden:

```bash
docker compose --profile demo up --build
```

### Med egen broker via docker compose

Kopiera mallen och fyll i dina uppgifter (broker, topic, inloggning):

```bash
cp .env.example .env
```

```bash
docker compose up -d --build
```

`.env` läses automatiskt av docker compose och checkas inte in i git.

### Bakom Traefik

Kopiera exempelfilen och sätt `FREKVENS_HOST` i `.env`:

```bash
cp docker-compose.override.example.yml docker-compose.override.yml
```

Docker compose läser `docker-compose.override.yml` automatiskt. Den tar bort
den publicerade porten och lägger till Traefik-etiketter. Anpassa nätverk,
entrypoint och certresolver efter din Traefik (se kommentarerna i filen).
Liveuppdateringen (Server-Sent Events) fungerar genom Traefik utan extra
inställningar.

## Konfiguration (miljövariabler)

Alla finns med kommentarer i `.env.example`.

| Variabel          | Standard          | Beskrivning |
|-------------------|-------------------|-------------|
| `MQTT_HOST`       | `localhost`       | MQTT-brokerns adress |
| `MQTT_PORT`       | `1883`            | Port (oftast 8883 med TLS) |
| `MQTT_TLS`        | `false`           | `true` för krypterad anslutning |
| `MQTT_TOPIC`      | `grid/frequency`  | Topic att prenumerera på (wildcards `+`/`#` går bra) |
| `MQTT_USERNAME`   | –                 | Användarnamn |
| `MQTT_PASSWORD`   | –                 | Lösenord |
| `MQTT_CLIENT_ID`  | slumpat           | Klient-id |
| `MQTT_JSON_KEY`   | –                 | Fält att läsa om payload är JSON, t.ex. `frequency` eller `grid.freq` |
| `HTTP_PORT`       | `8080`            | Webbserverns port i containern |
| `WEB_PORT`        | `8080`            | Port på värddatorn (endast docker compose) |
| `RETENTION_HOURS` | `24`              | Hur länge data sparas |
| `MAX_POINTS`      | `200000`          | Max antal punkter i minnet (räcker för ~2 värden/s i 24 h) |
| `PHP_MEMORY_LIMIT`| `64M`             | PHP:s minnesgräns |
| `TZ`              | `Europe/Stockholm`| Tidszon för loggar |

### Godkända payloads

`50.01`, `50,01`, `50.01 Hz` eller JSON som `{"frequency": 50.01}`. Utan
`MQTT_JSON_KEY` används första numeriska fältet i JSON-objektet. Ogiltiga
värden ignoreras och loggas. Tidsstämpeln är när servern tog emot värdet.

Alla värden visas med **två decimaler**. Kommer fler decimaler in sparas de
oavrundade, så att min, max och medel räknas på de exakta värdena. Diagrammet
ritas med fyra decimalers precision så att kurvan blir mjuk i stället för att
gå i trappsteg om 0,01 Hz.

## Hur det fungerar

```
MQTT-broker ──► PHP-process (ReactPHP) ──► webbläsare
                 ├─ egen asynkron MQTT 3.1.1-klient
                 ├─ ringbuffert i RAM (24 h)
                 ├─ GET /api/data    historik, komprimerad till min/max/medel per pixel
                 └─ GET /api/stream  Server-Sent Events med varje nytt värde
```

Allt körs i **en enda PHP-process** (PHP 8.3 + ReactPHP), utan databas och utan
externa JavaScript-bibliotek. Diagrammet ritas på en canvas. Långa perioder
skickas komprimerade (min/max/medel per tidsintervall), så att även 24 h med
många värden per sekund laddas snabbt och toppar fortfarande syns som ett
ljusblått band.

Ett dygn med ett värde per sekund tar ungefär 6 MB minne. I `docker-compose.yml`
är containern begränsad till 128 MB (`mem_limit`) och PHP till 64 MB. Höjer du
`MAX_POINTS` kraftigt, höj båda.

Övriga endpoints: `GET /api/status` (anslutning, antal punkter, senaste värde)
och `GET /healthz` (används av Dockers healthcheck).

## Utveckling utan Docker

```bash
composer install
```

```bash
MQTT_HOST=localhost php bin/server.php
```

```bash
MQTT_HOST=localhost php bin/simulate.php
```

## Filer

```
bin/server.php       webbserver + MQTT-prenumeration
bin/simulate.php     testsimulator som publicerar frekvensvärden
src/MqttClient.php   minimal asynkron MQTT-klient
src/RingBuffer.php   tidsserie i RAM med nedsampling
src/Payload.php      tolkning av MQTT-meddelanden
public/              webbsidan (HTML, CSS, JS)
```
