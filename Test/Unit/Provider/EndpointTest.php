<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit\Provider;

use KramKit\AiAssistant\Model\Provider\Endpoint;
use KramKit\AiAssistant\Model\Provider\HttpsTransport;
use KramKit\AiAssistant\Model\Provider\ProviderException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EndpointTest extends TestCase
{
    public function testProviderPathsAndPublicDnsNames(): void
    {
        self::assertSame('api.example.org', Endpoint::host('https://API.example.org:443/v1/chat/completions'));
        self::assertSame('api.example.org', Endpoint::host('https://api.example.org/client/v4/ai/run/@cf/test/model'));
        self::assertSame('api.example.org', Endpoint::host('https://api.example.org/v1/models/test:generateContent'));
    }

    #[DataProvider('invalidEndpoints')]
    public function testRestrictedEndpointsCannotStartARequest(string $endpoint): void
    {
        self::assertNull(Endpoint::host($endpoint));
        $this->expectException(ProviderException::class);
        (new HttpsTransport())->post($endpoint, [], []);
    }

    public static function invalidEndpoints(): array
    {
        return array_map(static fn(string $url): array => [$url], [
            'http://api.example.org/v1/chat/completions',
            'https://api.example.org:80/v1/chat/completions',
            'https://api.example.org/v1/chat/completions?key=fixture',
            'https://api.example.org/v1/chat/completions#anchor',
            'https://admin@api.example.org/v1/chat/completions',
            'https://api.example.org/../chat/completions',
            'https://api.example.org/%2e%2e/chat/completions',
            'https://api.example.org\\other.example.org/chat/completions',
            'https://api.example.org//chat/completions',
            'https://api.example.org/',
            'https://service.local/chat/completions',
            'https://169.254.169.254/latest',
            'https://127.0.0.1/chat/completions',
            'https://[::1]/chat/completions',
            'https://0x7f000001/chat/completions'
        ]);
    }

    public function testPublicDnsAddressesArePinned(): void
    {
        self::assertSame('1.1.1.1', Endpoint::pin([['ipv6' => '2606:4700:4700::1111'], ['ip' => '1.1.1.1']]));
        self::assertSame('[2606:4700:4700::1111]', Endpoint::pin([['ipv6' => '2606:4700:4700::1111']]));
    }

    public function testHeaderInjectionFailsBeforeResolvingTheEndpoint(): void
    {
        try {
            (new HttpsTransport())->post(
                'https://api.example.org/v1/chat/completions',
                ['Authorization' => "Bearer fixture\r\nUnexpected: value"],
                []
            );
            self::fail('Expected invalid credentials to be rejected.');
        } catch (ProviderException $error) {
            self::assertSame(ProviderException::KEY, $error->reason);
        }
    }

    #[DataProvider('restrictedAddresses')]
    public function testMixedPublicAndRestrictedDnsRecordsAreRejected(string $address): void
    {
        self::assertFalse(Endpoint::isPublicAddress($address));
        $this->expectException(ProviderException::class);
        Endpoint::pin([['ip' => '1.1.1.1'], [str_contains($address, ':') ? 'ipv6' : 'ip' => $address]]);
    }

    public static function restrictedAddresses(): array
    {
        return array_map(static fn(string $address): array => [$address], [
            '127.0.0.1', '10.1.2.3', '172.16.0.2', '192.168.1.1', '100.100.100.200', '169.254.169.254',
            '168.63.129.16', '224.0.0.1', '192.0.2.1', '::1', 'fe80::1', 'fc00::1', '::ffff:127.0.0.1', '2002:7f00:1::'
        ]);
    }
}
