<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Provider;

use KramKit\AiAssistant\Api\Provider\TransportInterface;

class HttpsTransport implements TransportInterface
{
    private const BODY_LIMIT = 131072;
    private const HEADER_LIMIT = 32768;

    public function post(string $endpoint, #[\SensitiveParameter] array $headers, array $payload): array
    {
        $host = Endpoint::host($endpoint);
        if ($host === null) {
            throw new ProviderException(ProviderException::ENDPOINT);
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > self::BODY_LIMIT) {
            throw new ProviderException(ProviderException::SCHEMA);
        }
        $requestHeaders = ['Content-Type: application/json', 'Accept: application/json', 'Expect:'];
        foreach ($headers as $name => $value) {
            if (!in_array($name, ['Authorization', 'x-api-key', 'x-goog-api-key', 'anthropic-version'], true)
                || !is_string($value) || !preg_match('/\A[\x20-\x7e]{1,1040}\z/', $value)
            ) {
                throw new ProviderException(ProviderException::KEY);
            }
            $requestHeaders[] = $name . ': ' . $value;
        }

        // Resolve the absolute hostname once and pin a checked address to the TLS connection.
        try {
            $records = dns_get_record($host . '.', DNS_A | DNS_AAAA);
        } catch (\Throwable) {
            throw new ProviderException(ProviderException::UNAVAILABLE);
        }
        $pin = Endpoint::pin($records ?: []);
        $session = curl_init($endpoint);
        if ($session === false) {
            throw new ProviderException(ProviderException::UNAVAILABLE);
        }

        $body = '';
        $headerBytes = 0;
        $retryAfter = null;
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_RESOLVE => [$host . ':443:' . $pin],
            CURLOPT_PROXY => '',
            CURLOPT_NETRC => CURL_NETRC_IGNORED,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $header) use (&$headerBytes, &$retryAfter): int {
                $bytes = strlen($header);
                $headerBytes += $bytes;
                if ($headerBytes > self::HEADER_LIMIT) {
                    return 0;
                }
                if (str_starts_with($header, 'HTTP/')) {
                    $retryAfter = null;
                } elseif (strncasecmp($header, 'Retry-After:', 12) === 0) {
                    $seconds = self::retryAfter(trim(substr($header, 12)));
                    $retryAfter = max($retryAfter ?? 0, $seconds ?? 0) ?: null;
                }
                return $bytes;
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::BODY_LIMIT) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            }
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[constant('CURLOPT_PROTOCOLS_STR')] = 'https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if (!curl_setopt_array($session, $options)) {
            throw new ProviderException(ProviderException::UNAVAILABLE);
        }

        $received = curl_exec($session);
        $status = (int)curl_getinfo($session, CURLINFO_RESPONSE_CODE);
        if ($status >= 400) {
            throw match (true) {
                $status === 402 || $status === 429 => new ProviderException(ProviderException::QUOTA, false, $retryAfter),
                $status === 401 || $status === 403 => new ProviderException(ProviderException::AUTHORIZATION),
                $status === 408 || $status >= 500 => new ProviderException(ProviderException::UNAVAILABLE, false, $retryAfter),
                default => new ProviderException(ProviderException::SCHEMA)
            };
        }
        if ($received === false || $status < 200 || $status >= 300) {
            // A timeout or read error could follow a successful and billable submission.
            $beforeSend = $status === 0 && curl_errno($session) === CURLE_COULDNT_CONNECT
                && curl_getinfo($session, CURLINFO_REQUEST_SIZE) === 0;
            throw new ProviderException(ProviderException::UNAVAILABLE, $beforeSend);
        }

        $decoded = json_decode($body, true, 32);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new ProviderException(ProviderException::INVALID_RESPONSE);
        }
        return $decoded;
    }

    private static function retryAfter(string $value): ?int
    {
        if (ctype_digit($value)) {
            return min((int)$value, intdiv(PHP_INT_MAX, 2));
        }
        // Accept an absolute HTTP date as well as delay-seconds.
        $date = preg_match('/\A[A-Za-z]{3}, \d{2} [A-Za-z]{3} \d{4} \d{2}:\d{2}:\d{2} GMT\z/', $value)
            ? strtotime($value) : false;
        return $date === false ? null : max(0, $date - time());
    }
}
