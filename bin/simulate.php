<?php

declare(strict_types=1);

/**
 * Testsimulator: publicerar en realistisk nätfrekvens (slumpvandring runt
 * 50 Hz med enstaka större avvikelser) till MQTT. Bra för att prova appen
 * utan riktig mätare.
 *
 * Miljövariabler: MQTT_HOST, MQTT_PORT, MQTT_TOPIC, MQTT_USERNAME,
 * MQTT_PASSWORD, SIM_INTERVAL (sekunder, standard 1).
 */

use Frekvens\MqttClient;
use React\EventLoop\Loop;
use React\Socket\Connector;

require __DIR__ . '/../vendor/autoload.php';

$env = static fn (string $k, ?string $d = null): ?string =>
    (($v = getenv($k)) !== false && $v !== '') ? $v : $d;

$topic = $env('MQTT_TOPIC', 'grid/frequency');
$interval = (float) $env('SIM_INTERVAL', '1');

$loop = Loop::get();
$mqtt = new MqttClient(
    $loop,
    new Connector(['timeout' => 10.0]),
    sprintf('tcp://%s:%d', $env('MQTT_HOST', 'localhost'), (int) $env('MQTT_PORT', '1883')),
    'frekvens-sim-' . bin2hex(random_bytes(3)),
    $env('MQTT_USERNAME'),
    $env('MQTT_PASSWORD'),
);
$mqtt->on('connect', fn () => fwrite(STDOUT, "Simulator ansluten, publicerar på '$topic' var {$interval}s\n"));
$mqtt->on('error', fn (string $e) => fwrite(STDERR, "$e\n"));
$mqtt->connect();

$f = 50.0;
$drift = 0.0;
$loop->addPeriodicTimer($interval, function () use ($mqtt, $topic, &$f, &$drift): void {
    $rand = static fn (): float => (mt_rand() / mt_getrandmax()) * 2 - 1;

    $drift = 0.95 * $drift + 0.0015 * $rand();
    $f += $drift + 0.003 * $rand() - 0.03 * ($f - 50.0); // återförs mot 50 Hz
    if (mt_rand(1, 600) === 1) {
        $f += 0.15 * $rand() * 1.5; // simulerad störning
    }
    // Som en riktig mätare: tre decimaler (appen visar två)
    $mqtt->publish($topic, number_format($f, 3, '.', ''));
});

$loop->run();
