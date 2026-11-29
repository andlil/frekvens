<?php

declare(strict_types=1);

namespace Frekvens;

/**
 * Tolkar ett MQTT-meddelande som ett frekvensvärde.
 *
 * Godtar:  "50.012"   "50,012"   "50.012 Hz"
 *          {"frequency": 50.012}  (nyckel styrs av MQTT_JSON_KEY; utan den
 *          används första numeriska fältet)
 */
final class Payload
{
    public static function parse(string $payload, ?string $jsonKey = null): ?float
    {
        $payload = trim($payload);
        if ($payload === '') {
            return null;
        }

        if ($payload[0] === '{' || $payload[0] === '[') {
            $data = json_decode($payload, true);
            if (!is_array($data)) {
                return null;
            }
            if ($jsonKey !== null && $jsonKey !== '') {
                $value = self::dig($data, $jsonKey);
            } else {
                $value = null;
                foreach ($data as $candidate) {
                    if (is_int($candidate) || is_float($candidate) || (is_string($candidate) && self::number($candidate) !== null)) {
                        $value = $candidate;
                        break;
                    }
                }
            }

            return match (true) {
                is_int($value), is_float($value) => self::finite((float) $value),
                is_string($value) => self::number($value),
                default => null,
            };
        }

        return self::number($payload);
    }

    private static function number(string $s): ?float
    {
        $s = trim(preg_replace('/\s*hz$/i', '', trim($s)) ?? '');
        $s = str_replace(',', '.', $s);

        return is_numeric($s) ? self::finite((float) $s) : null;
    }

    private static function finite(float $f): ?float
    {
        return is_finite($f) ? $f : null;
    }

    /** Stöd för punktnotation, t.ex. "grid.freq". */
    private static function dig(array $data, string $path): mixed
    {
        foreach (explode('.', $path) as $part) {
            if (!is_array($data) || !array_key_exists($part, $data)) {
                return null;
            }
            $data = $data[$part];
        }

        return $data;
    }
}
