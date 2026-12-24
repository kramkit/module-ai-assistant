<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Provider;

class Endpoint
{
    private const RESERVED_SUFFIXES = [
        'alt', 'arpa', 'corp', 'example', 'home', 'internal', 'invalid', 'lan', 'local', 'localdomain', 'localhost',
        'onion', 'test'
    ];

    public static function host(string $endpoint): ?string
    {
        $pattern = '~\Ahttps://([a-z0-9.-]+)(?::443)?(/[a-z0-9._@:/-]+)\z~i';
        if (strlen($endpoint) > 1024 || !preg_match($pattern, $endpoint, $parts)
            || array_intersect(['.', '..', ''], explode('/', substr($parts[2], 1)))
        ) {
            return null;
        }
        $host = strtolower($parts[1]);
        $suffix = substr($host, (int)strrpos($host, '.') + 1);
        if (!str_contains($host, '.') || !preg_match('/\A[a-z][a-z0-9-]*\z/', $suffix)
            || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || in_array($suffix, self::RESERVED_SUFFIXES, true)
        ) {
            return null;
        }
        return $host;
    }

    public static function isPublicAddress(string $address): bool
    {
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }

        $bytes = inet_pton($address);
        if (strlen($bytes) === 4) {
            $network = substr($address, 0, (int)strrpos($address, '.'));
            return ord($bytes[0]) < 224
                && !in_array($network, ['192.0.0', '192.31.196', '192.52.193', '192.88.99', '192.175.48'], true)
                && $address !== '168.63.129.16';
        }

        $prefix = unpack('nfirst/nsecond', $bytes);
        return ($prefix['first'] & 0xe000) === 0x2000
            && !($prefix['first'] === 0x2001 && (($prefix['second'] & 0xfe00) === 0 || $prefix['second'] === 0xdb8))
            && !in_array($prefix['first'], [0x2002, 0x3ffe], true)
            && !($prefix['first'] === 0x3fff && ($prefix['second'] & 0xf000) === 0);
    }

    public static function pin(array $records): string
    {
        $ipv4 = null;
        $ipv6 = null;
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if ($address === null) {
                continue;
            }
            if (!self::isPublicAddress($address)) {
                throw new ProviderException(ProviderException::ENDPOINT);
            }
            if (isset($record['ip'])) {
                $ipv4 ??= $address;
            } else {
                $ipv6 ??= '[' . $address . ']';
            }
        }

        return $ipv4 ?? $ipv6 ?? throw new ProviderException(ProviderException::UNAVAILABLE);
    }
}
