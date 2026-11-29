<?php

declare(strict_types=1);

namespace Frekvens;

use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Socket\ConnectionInterface;
use React\Socket\ConnectorInterface;

/**
 * Minimal, helt asynkron MQTT 3.1.1-klient ovanpå ReactPHP.
 *
 * Stödjer det appen behöver: CONNECT (med valfri användare/lösenord),
 * SUBSCRIBE, mottagning av PUBLISH med QoS 0/1/2, PUBLISH QoS 0 (för
 * simulatorn), keep-alive med PINGREQ och automatisk återanslutning med
 * exponentiell backoff.
 */
final class MqttClient
{
    private const CONNECT = 1;
    private const CONNACK = 2;
    private const PUBLISH = 3;
    private const PUBACK = 4;
    private const PUBREC = 5;
    private const PUBREL = 6;
    private const PUBCOMP = 7;
    private const SUBSCRIBE = 8;
    private const SUBACK = 9;
    private const PINGREQ = 12;
    private const PINGRESP = 13;
    private const DISCONNECT = 14;

    private ?ConnectionInterface $conn = null;
    private string $buffer = '';
    private bool $connected = false;
    private bool $stopped = false;
    private int $packetId = 0;
    private float $lastReceived = 0.0;
    private int $backoff = 1;
    private ?TimerInterface $pingTimer = null;
    private ?TimerInterface $reconnectTimer = null;

    /** @var array<string,int> topic-filter => QoS */
    private array $subscriptions = [];

    /** @var array<string, list<callable>> */
    private array $listeners = [];

    public function __construct(
        private readonly LoopInterface $loop,
        private readonly ConnectorInterface $connector,
        private readonly string $uri,
        private readonly string $clientId,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        private readonly int $keepAlive = 30,
    ) {
    }

    /** Händelser: connect, disconnect, message(topic, payload), error(string) */
    public function on(string $event, callable $listener): void
    {
        $this->listeners[$event][] = $listener;
    }

    public function subscribe(string $topic, int $qos = 0): void
    {
        $this->subscriptions[$topic] = max(0, min(2, $qos));
        if ($this->connected) {
            $this->sendSubscribe([$topic => $this->subscriptions[$topic]]);
        }
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function connect(): void
    {
        $this->stopped = false;
        $this->reconnectTimer = null;

        $this->connector->connect($this->uri)->then(
            function (ConnectionInterface $conn): void {
                $this->conn = $conn;
                $this->buffer = '';
                $this->lastReceived = microtime(true);

                $conn->on('data', fn (string $data) => $this->onData($data));
                $conn->on('close', fn () => $this->onClose());
                $conn->on('error', fn (\Throwable $e) => $this->emit('error', 'Anslutningsfel: ' . $e->getMessage()));

                $conn->write($this->buildConnect());
            },
            function (\Throwable $e): void {
                $this->emit('error', 'Kunde inte ansluta till ' . $this->uri . ': ' . $e->getMessage());
                $this->scheduleReconnect();
            }
        );
    }

    public function publish(string $topic, string $payload, bool $retain = false): void
    {
        if (!$this->connected || $this->conn === null) {
            return;
        }
        $body = self::str($topic) . $payload;
        $this->conn->write(self::packet(self::PUBLISH, $retain ? 0x01 : 0x00, $body));
    }

    public function disconnect(): void
    {
        $this->stopped = true;
        if ($this->reconnectTimer !== null) {
            $this->loop->cancelTimer($this->reconnectTimer);
            $this->reconnectTimer = null;
        }
        if ($this->conn !== null) {
            $this->conn->end(self::packet(self::DISCONNECT, 0, ''));
        }
    }

    // ---------------------------------------------------------------------

    private function onData(string $data): void
    {
        $this->lastReceived = microtime(true);
        $this->buffer .= $data;

        while (true) {
            $len = strlen($this->buffer);
            if ($len < 2) {
                return;
            }

            // Avkoda "remaining length" (1–4 bytes, 7 bitar per byte)
            $multiplier = 1;
            $remaining = 0;
            $pos = 1;
            do {
                if ($pos >= $len) {
                    return; // ofullständigt huvud, vänta på mer data
                }
                if ($pos > 4) {
                    $this->emit('error', 'Felaktigt MQTT-paket (för lång längdkodning)');
                    $this->conn?->close();
                    return;
                }
                $byte = ord($this->buffer[$pos++]);
                $remaining += ($byte & 0x7F) * $multiplier;
                $multiplier *= 128;
            } while (($byte & 0x80) !== 0);

            if ($len < $pos + $remaining) {
                return; // vänta på resten av paketet
            }

            $header = ord($this->buffer[0]);
            $body = substr($this->buffer, $pos, $remaining);
            $this->buffer = substr($this->buffer, $pos + $remaining);

            $this->handlePacket($header >> 4, $header & 0x0F, $body);
        }
    }

    private function handlePacket(int $type, int $flags, string $body): void
    {
        switch ($type) {
            case self::CONNACK:
                $rc = strlen($body) >= 2 ? ord($body[1]) : 255;
                if ($rc !== 0) {
                    $reasons = [
                        1 => 'protokollversion stöds ej',
                        2 => 'klient-id avvisat',
                        3 => 'servern otillgänglig',
                        4 => 'fel användarnamn eller lösenord',
                        5 => 'ej behörig',
                    ];
                    $this->emit('error', 'Brokern nekade anslutning: ' . ($reasons[$rc] ?? "kod $rc"));
                    $this->conn?->close();
                    return;
                }
                $this->connected = true;
                $this->backoff = 1;
                $this->startPing();
                if ($this->subscriptions !== []) {
                    $this->sendSubscribe($this->subscriptions);
                }
                $this->emit('connect');
                return;

            case self::PUBLISH:
                if (strlen($body) < 2) {
                    return;
                }
                $qos = ($flags >> 1) & 0x03;
                $topicLen = unpack('n', $body)[1];
                $topic = substr($body, 2, $topicLen);
                $offset = 2 + $topicLen;
                $id = null;
                if ($qos > 0) {
                    $id = unpack('n', substr($body, $offset, 2))[1];
                    $offset += 2;
                }
                $payload = (string) substr($body, $offset);

                if ($qos === 1) {
                    $this->conn?->write(self::packet(self::PUBACK, 0, pack('n', $id)));
                } elseif ($qos === 2) {
                    $this->conn?->write(self::packet(self::PUBREC, 0, pack('n', $id)));
                }
                $this->emit('message', $topic, $payload);
                return;

            case self::PUBREL:
                $this->conn?->write(self::packet(self::PUBCOMP, 0, substr($body, 0, 2)));
                return;

            case self::SUBACK:
                for ($i = 2, $n = strlen($body); $i < $n; $i++) {
                    if (ord($body[$i]) === 0x80) {
                        $this->emit('error', 'Brokern nekade prenumerationen');
                    }
                }
                return;

            case self::PINGRESP:
            case self::PUBACK:
            case self::PUBREC:
            case self::PUBCOMP:
                return;
        }
    }

    private function onClose(): void
    {
        $wasConnected = $this->connected;
        $this->connected = false;
        $this->conn = null;
        if ($this->pingTimer !== null) {
            $this->loop->cancelTimer($this->pingTimer);
            $this->pingTimer = null;
        }
        if ($wasConnected) {
            $this->emit('disconnect');
        }
        $this->scheduleReconnect();
    }

    private function scheduleReconnect(): void
    {
        if ($this->stopped || $this->reconnectTimer !== null) {
            return;
        }
        $delay = $this->backoff;
        $this->backoff = min(30, $this->backoff * 2);
        $this->reconnectTimer = $this->loop->addTimer($delay, fn () => $this->connect());
    }

    private function startPing(): void
    {
        if ($this->pingTimer !== null) {
            $this->loop->cancelTimer($this->pingTimer);
        }
        $interval = max(1, intdiv($this->keepAlive, 2));
        $this->pingTimer = $this->loop->addPeriodicTimer($interval, function (): void {
            if (microtime(true) - $this->lastReceived > $this->keepAlive * 1.5) {
                $this->emit('error', 'Inget svar från brokern, ansluter om');
                $this->conn?->close();
                return;
            }
            $this->conn?->write(self::packet(self::PINGREQ, 0, ''));
        });
    }

    /** @param array<string,int> $topics */
    private function sendSubscribe(array $topics): void
    {
        $this->packetId = ($this->packetId % 65535) + 1;
        $body = pack('n', $this->packetId);
        foreach ($topics as $topic => $qos) {
            $body .= self::str((string) $topic) . chr($qos);
        }
        // SUBSCRIBE måste ha flaggorna 0b0010
        $this->conn?->write(self::packet(self::SUBSCRIBE, 0x02, $body));
    }

    private function buildConnect(): string
    {
        $flags = 0x02; // clean session
        $payload = self::str($this->clientId);
        if ($this->username !== null && $this->username !== '') {
            $flags |= 0x80;
            $payload .= self::str($this->username);
            if ($this->password !== null && $this->password !== '') {
                $flags |= 0x40;
                $payload .= self::str($this->password);
            }
        }
        $variable = self::str('MQTT') . chr(4) . chr($flags) . pack('n', $this->keepAlive);

        return self::packet(self::CONNECT, 0, $variable . $payload);
    }

    private function emit(string $event, mixed ...$args): void
    {
        foreach ($this->listeners[$event] ?? [] as $listener) {
            $listener(...$args);
        }
    }

    private static function str(string $s): string
    {
        return pack('n', strlen($s)) . $s;
    }

    private static function packet(int $type, int $flags, string $body): string
    {
        $n = strlen($body);
        $len = '';
        do {
            $digit = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) {
                $digit |= 0x80;
            }
            $len .= chr($digit);
        } while ($n > 0);

        return chr(($type << 4) | $flags) . $len . $body;
    }
}
