<?php

declare(strict_types=1);

use Frekvens\MqttClient;
use Frekvens\Payload;
use Frekvens\RingBuffer;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Socket\Connector;
use React\Socket\SocketServer;
use React\Stream\ThroughStream;

require __DIR__ . '/../vendor/autoload.php';

// --- Konfiguration via miljövariabler --------------------------------------

$env = static fn (string $k, ?string $default = null): ?string =>
    (($v = getenv($k)) !== false && $v !== '') ? $v : $default;

$config = [
    'mqtt_host'      => $env('MQTT_HOST', 'localhost'),
    'mqtt_port'      => (int) $env('MQTT_PORT', '1883'),
    'mqtt_tls'       => in_array(strtolower($env('MQTT_TLS', 'false')), ['1', 'true', 'yes', 'on'], true),
    'mqtt_topic'     => $env('MQTT_TOPIC', 'grid/frequency'),
    'mqtt_username'  => $env('MQTT_USERNAME'),
    'mqtt_password'  => $env('MQTT_PASSWORD'),
    'mqtt_client_id' => $env('MQTT_CLIENT_ID', 'frekvens-' . bin2hex(random_bytes(4))),
    'mqtt_json_key'  => $env('MQTT_JSON_KEY'),
    'http_port'      => (int) $env('HTTP_PORT', '8080'),
    'retention_h'    => (float) $env('RETENTION_HOURS', '24'),
    'max_points'     => (int) $env('MAX_POINTS', '200000'),
];

$log = static function (string $msg): void {
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL);
};

$publicDir = realpath(__DIR__ . '/../public');
$retention = $config['retention_h'] * 3600;
$buffer = new RingBuffer($config['max_points'], $retention);

/** @var SplObjectStorage<ThroughStream, null> $clients */
$clients = new SplObjectStorage();
$mqttConnected = false;
$lastMessageAt = null;

$broadcast = static function (string $event, array $data) use ($clients): void {
    $msg = "event: $event\ndata: " . json_encode($data) . "\n\n";
    foreach ($clients as $stream) {
        $stream->write($msg);
    }
};

// --- MQTT ------------------------------------------------------------------

$loop = Loop::get();
$scheme = $config['mqtt_tls'] ? 'tls' : 'tcp';
$mqtt = new MqttClient(
    $loop,
    new Connector(['timeout' => 10.0]),
    sprintf('%s://%s:%d', $scheme, $config['mqtt_host'], $config['mqtt_port']),
    $config['mqtt_client_id'],
    $config['mqtt_username'],
    $config['mqtt_password'],
);

$mqtt->on('connect', function () use ($log, $config, &$mqttConnected, $broadcast): void {
    $mqttConnected = true;
    $log("MQTT ansluten till {$config['mqtt_host']}:{$config['mqtt_port']}, prenumererar på '{$config['mqtt_topic']}'");
    $broadcast('status', ['mqtt' => true]);
});
$mqtt->on('disconnect', function () use ($log, &$mqttConnected, $broadcast): void {
    $mqttConnected = false;
    $log('MQTT frånkopplad');
    $broadcast('status', ['mqtt' => false]);
});
$mqtt->on('error', fn (string $e) => $log("MQTT: $e"));

$invalidLogged = 0;
$mqtt->on('message', function (string $topic, string $payload) use ($buffer, $broadcast, $config, $log, &$lastMessageAt, &$invalidLogged): void {
    $value = Payload::parse($payload, $config['mqtt_json_key']);
    if ($value === null) {
        if ($invalidLogged++ < 20) {
            $log(sprintf("Ignorerar ogiltigt värde på '%s': %s", $topic, substr($payload, 0, 80)));
        }
        return;
    }
    $t = $buffer->add(microtime(true), $value);
    $lastMessageAt = $t;
    $broadcast('point', ['t' => (int) round($t * 1000), 'v' => round($value, RingBuffer::CHART_DECIMALS)]);
});

$mqtt->subscribe($config['mqtt_topic']);
$mqtt->connect();

// Rensa gamla punkter även om data slutar komma in
$loop->addPeriodicTimer(60, fn () => $buffer->prune());
// Håll SSE-anslutningar vid liv genom proxyer
$loop->addPeriodicTimer(15, function () use ($clients): void {
    foreach ($clients as $stream) {
        $stream->write(": ping\n\n");
    }
});

// --- HTTP ------------------------------------------------------------------

$json = static fn (array $data, int $status = 200): Response => new Response(
    $status,
    ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
    json_encode($data)
);

$mime = [
    'html' => 'text/html; charset=utf-8',
    'js'   => 'text/javascript; charset=utf-8',
    'css'  => 'text/css; charset=utf-8',
    'svg'  => 'image/svg+xml',
    'ico'  => 'image/x-icon',
    'png'  => 'image/png',
];

$http = new HttpServer(function (ServerRequestInterface $request) use (
    $buffer, $clients, $config, $json, $mime, $publicDir, $retention, &$mqttConnected, &$lastMessageAt
) {
    $path = $request->getUri()->getPath();

    if ($request->getMethod() !== 'GET' && $request->getMethod() !== 'HEAD') {
        return $json(['error' => 'Method not allowed'], 405);
    }

    switch ($path) {
        case '/healthz':
            return new Response(200, ['Content-Type' => 'text/plain'], "ok\n");

        case '/api/status':
            $last = $buffer->last();
            return $json([
                'mqtt'      => $mqttConnected,
                'topic'     => $config['mqtt_topic'],
                'points'    => $buffer->count(),
                'last'      => $last ? ['t' => (int) round($last[0] * 1000), 'v' => round($last[1], 2)] : null,
                'retention' => $retention,
                'clients'   => count($clients),
            ]);

        case '/api/data':
            $q = $request->getQueryParams();
            $range = max(10.0, min($retention, (float) ($q['range'] ?? 3600)));
            $points = max(50, min(5000, (int) ($q['points'] ?? 1500)));
            $now = microtime(true);
            $result = $buffer->query($now - $range, $now, $points);
            $result['now'] = (int) round($now * 1000);
            $result['range'] = $range;
            $result['mqtt'] = $mqttConnected;
            return $json($result);

        case '/api/stream':
            $stream = new ThroughStream();
            $clients->attach($stream);
            $stream->on('close', fn () => $clients->detach($stream));
            Loop::futureTick(function () use ($stream, &$mqttConnected): void {
                $stream->write("retry: 3000\n");
                $stream->write("event: status\ndata: " . json_encode(['mqtt' => $mqttConnected]) . "\n\n");
            });
            return new Response(200, [
                'Content-Type'      => 'text/event-stream',
                'Cache-Control'     => 'no-cache',
                'X-Accel-Buffering' => 'no',
            ], $stream);
    }

    // Statiska filer
    if ($path === '/') {
        $path = '/index.html';
    }
    $file = realpath($publicDir . $path);
    if ($file === false || !str_starts_with($file, $publicDir . DIRECTORY_SEPARATOR) || !is_file($file)) {
        return new Response(404, ['Content-Type' => 'text/plain'], "Hittades inte\n");
    }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

    return new Response(200, [
        'Content-Type'  => $mime[$ext] ?? 'application/octet-stream',
        'Cache-Control' => 'no-cache',
    ], file_get_contents($file));
});

$http->on('error', fn (\Throwable $e) => $log('HTTP-fel: ' . $e->getMessage()));

$socket = new SocketServer('0.0.0.0:' . $config['http_port']);
$http->listen($socket);
$log("Webbserver lyssnar på port {$config['http_port']}");

// Snygg avstängning i Docker
if (extension_loaded('pcntl')) {
    foreach ([SIGTERM, SIGINT] as $signal) {
        $loop->addSignal($signal, function () use ($loop, $mqtt, $socket, $clients, $log): void {
            $log('Stänger ner...');
            $mqtt->disconnect();
            $socket->close();
            foreach ($clients as $stream) {
                $stream->end();
            }
            $loop->stop();
        });
    }
}

$loop->run();
