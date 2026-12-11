<?php

namespace App\Support;

final class NfcPayload
{
    public const PREFIX = 'TP1:';

    public const NDEF_OVERHEAD_BYTES = 12;

    private const TAG_CAPACITY = [
        'ntag213' => 144,
        'ntag215' => 504,
        'ntag216' => 888,
    ];

    public static function encode(string $outerSerial, string $innerSerial): string
    {
        return self::PREFIX.trim($outerSerial).'|'.trim($innerSerial);
    }

    /**
     * @return array{outer_serial: string, inner_serial: string, payload: string}|null
     */
    public static function decode(string $payload): ?array
    {
        $payload = trim(str_replace("\0", '', $payload));

        if (! str_starts_with($payload, self::PREFIX)) {
            return null;
        }

        $body = substr($payload, strlen(self::PREFIX));
        $separator = strrpos($body, '|');

        if ($separator === false || $separator === 0 || $separator === strlen($body) - 1) {
            return null;
        }

        $outer = trim(substr($body, 0, $separator));
        $inner = trim(substr($body, $separator + 1));

        if ($outer === '' || $inner === '') {
            return null;
        }

        return [
            'outer_serial' => $outer,
            'inner_serial' => $inner,
            'payload' => self::PREFIX.$outer.'|'.$inner,
        ];
    }

    /**
     * @return array{
     *     payload: string,
     *     byte_length: int,
     *     required_bytes: int,
     *     encoding: string,
     *     ndef_type: string,
     *     ndef_language: string,
     *     tag_compatibility: array<string, bool>,
     *     recommended_tag: string,
     *     payload_hex: string,
     *     hex_dump: string
     * }
     */
    public static function metadata(string $payload): array
    {
        $required = strlen($payload) + self::NDEF_OVERHEAD_BYTES;
        $compatibility = [];

        foreach (self::TAG_CAPACITY as $tag => $capacity) {
            $compatibility[$tag] = $required <= $capacity;
        }

        $recommended = 'ntag213';
        foreach (self::TAG_CAPACITY as $tag => $capacity) {
            if ($required <= $capacity) {
                $recommended = $tag;
                break;
            }
        }

        return [
            'payload' => $payload,
            'byte_length' => strlen($payload),
            'required_bytes' => $required,
            'encoding' => 'ascii',
            'ndef_type' => 'text',
            'ndef_language' => 'en',
            'tag_compatibility' => $compatibility,
            'recommended_tag' => $recommended,
            'payload_hex' => strtoupper(bin2hex($payload)),
            'hex_dump' => self::hexDump($payload),
        ];
    }

    public static function hexDump(string $value): string
    {
        $lines = [];
        $length = strlen($value);

        for ($offset = 0; $offset < $length; $offset += 16) {
            $chunk = substr($value, $offset, 16);
            $hex = strtoupper(implode(' ', str_split(bin2hex($chunk), 2)));
            $ascii = preg_replace('/[^\x20-\x7E]/', '.', $chunk) ?? '';
            $lines[] = sprintf('%04X  %-47s  %s', $offset, $hex, $ascii);
        }

        return implode("\n", $lines);
    }
}
