<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit\Action;

use KramKit\AiAssistant\Model\Action\ProviderRegistry;
use KramKit\AiAssistant\Model\Action\FieldPolicy;
use KramKit\AiAssistant\Model\Action\Profiles;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProviderRegistryTest extends TestCase
{
    public function testValidatesRegisteredValuesAndKeepsPathsOutOfSchema(): void
    {
        $registry = $this->registry();
        $definition = $registry->get('KramKit_Promotion', 'stores');
        $schema = $registry->schema($definition['fields']);

        $registry->validate(
            'KramKit_Promotion',
            'stores',
            1,
            $schema,
            ['display_banner' => false, 'message' => 'Öffnungszeiten'],
            ['display_banner' => true, 'message' => 'Bienvenue à São Paulo'],
        );

        self::assertSame(['display_banner', 'message'], array_keys((array) $schema['properties']));
        self::assertStringNotContainsString('kramkit_promotion/', json_encode($schema, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('invalidChanges')]
    public function testRejectsInvalidChanges(array $changes): void
    {
        $registry = $this->registry();
        $schema = $registry->schema($registry->get('KramKit_Promotion', 'stores')['fields']);

        $this->expectException(LocalizedException::class);
        $registry->validate(
            'KramKit_Promotion',
            'stores',
            1,
            $schema,
            ['display_banner' => false, 'message' => 'Welcome'],
            $changes,
        );
    }

    public static function invalidChanges(): array
    {
        return [
            'empty' => [[]],
            'unregistered field' => [['enabled' => true]],
            'unregistered path' => [['web/secure/base_url' => 'https://example.com']],
            'wrong type' => [['display_banner' => 1]],
            'wrong shape' => [['display_banner' => ['value' => true]]],
            'schema maximum' => [['message' => str_repeat('a', 65)]],
        ];
    }

    public function testRejectsDirectPathsOutsideOwningModule(): void
    {
        $registry = $this->registry('web/secure/base_url');
        $this->expectException(\UnexpectedValueException::class);
        $registry->get('KramKit_Promotion', 'stores');
    }

    public function testRejectsTwoAliasesForTheSameConfigurationPath(): void
    {
        $registry = $this->registry('kramkit_promotion/display/message');
        $this->expectException(\UnexpectedValueException::class);
        $registry->get('KramKit_Promotion', 'stores');
    }

    public function testRejectsDisabledProvider(): void
    {
        $registry = $this->registry(enabled: false);
        $this->expectException(LocalizedException::class);
        $registry->get('KramKit_Promotion', 'stores');
    }

    private function registry(string $path = 'kramkit_promotion/display/banner', bool $enabled = true): ProviderRegistry
    {
        $policy = $this->createStub(FieldPolicy::class);
        $policy->method('permits')->willReturnCallback(
            static fn ($acl, $path) => str_starts_with($path, 'kramkit_promotion/')
        );
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn($enabled);
        $provider = new class ($path) {
            public function __construct(private readonly string $path)
            {
            }

            public function getDefinition(): array
            {
                return [
                    'acl' => 'KramKit_Promotion::config',
                    'fields' => [
                        'display_banner' => [
                            'path' => $this->path,
                            'scopes' => ['websites', 'stores'],
                            'schema' => ['type' => 'boolean'],
                        ],
                        'message' => [
                            'path' => 'kramkit_promotion/display/message',
                            'scopes' => ['stores'],
                            'schema' => ['type' => 'string', 'maxLength' => 64],
                        ],
                    ],
                ];
            }
        };
        return new ProviderRegistry($modules, $policy, $this->createStub(Profiles::class), ['KramKit_Promotion' => $provider]);
    }
}
