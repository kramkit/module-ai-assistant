<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit\Action;

use KramKit\AiAssistant\Model\Action\FieldPolicy;
use KramKit\AiAssistant\Model\Action\Profiles;
use KramKit\AiAssistant\Model\Action\ProviderRegistry;
use Magento\Config\Model\Config\BackendFactory;
use Magento\Config\Model\Config\Structure;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProfilesTest extends TestCase
{
    private function profiles(): Profiles
    {
        $root = dirname(__DIR__, 4);
        if (!is_file($root . '/KramKit_Blog/etc/assistant.json')) {
            self::markTestSkipped('Run the product matrix in a complete source workspace.');
        }
        $registrar = $this->createStub(ComponentRegistrarInterface::class);
        $registrar->method('getPath')->willReturnCallback(static fn ($type, $name) => $root . '/' . $name);
        return new Profiles($registrar);
    }

    public function testCatalogDistinguishesGuidanceFromConfiguration(): void
    {
        $profiles = $this->profiles();
        $catalog = json_decode(file_get_contents(dirname(__DIR__, 3) . '/etc/products.json'), true, 8, JSON_THROW_ON_ERROR);
        $paths = [];
        $root = dirname(__DIR__, 4);
        require_once $root . '/KramKit_Checkout/Model/Config.php';
        require_once $root . '/KramKit_FreeGift/Model/Assistant/ConfigurationProvider.php';
        $manager = $this->createStub(Manager::class);
        $manager->method('isEnabled')->willReturn(true);
        $policy = $this->createStub(FieldPolicy::class);
        $policy->method('permits')->willReturn(true);
        $registry = new ProviderRegistry($manager, $policy, $profiles, [
            'KramKit_FreeGift' => new \KramKit\FreeGift\Model\Assistant\ConfigurationProvider(),
        ]);
        self::assertCount(count($catalog), array_unique(array_column($catalog, 'module')));
        self::assertCount(count($catalog), array_unique(array_column($catalog, 'package')));
        self::assertCount(26, array_filter($catalog, static fn (array $item) => empty($item['guidance_only'])));
        foreach ($catalog as $product) {
            $module = $product['module'];
            $package = json_decode(file_get_contents($root . '/' . $module . '/composer.json'), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame($product['package'], $package['name']);
            $found = [];
            foreach (['default', 'websites', 'stores'] as $scope) {
                try {
                    $definition = $registry->get($module, $scope);
                } catch (LocalizedException) {
                    continue;
                }
                $found += $definition['fields'];
                self::assertStringNotContainsString('kramkit_', json_encode($registry->schema($definition['fields'])));
            }
            if (!empty($product['guidance_only'])) {
                self::assertSame([], $found, $module);
                continue;
            }
            self::assertNotEmpty($found, $module);
            foreach ($found as $alias => $field) {
                self::assertSame('boolean', $field['schema']['type']);
                self::assertArrayNotHasKey($field['path'], $paths, $module);
                $paths[$field['path']] = $module;
                if ($module === 'KramKit_FreeGift') {
                    continue;
                }
                $caps = ['module' => $module, 'current' => [$alias => ['value' => false, 'writable' => true]]];
                $advice = $profiles->suggest($caps, ['catalog_products' => '101-10000']);
                if (!$advice['changes']) {
                    $caps['current'][$alias]['value'] = true;
                    $advice = $profiles->suggest($caps, ['catalog_products' => '101-10000']);
                }
                self::assertSame([$alias => !$caps['current'][$alias]['value']], $advice['changes']);
                self::assertNotEmpty($advice['answer']);
                $caps['current'][$alias]['writable'] = false;
                self::assertSame([], $profiles->suggest($caps, ['catalog_products' => '101-10000'])['changes']);
            }
        }
        self::assertCount(41, $paths);
    }

    public function testCatalogAdvicePreservesUnknownAndLockedValues(): void
    {
        $profiles = $this->profiles();
        $caps = ['module' => 'KramKit_Blog', 'current' => [
            'linked_products' => ['value' => false, 'writable' => false],
            'catalog_search' => ['value' => true, 'writable' => true],
        ]];
        self::assertSame([], $profiles->suggest($caps, [])['changes']);
        self::assertSame([], $profiles->suggest($caps, ['catalog_products' => 'empty'])['changes']);
        self::assertSame([], $profiles->suggest($caps, ['catalog_products' => '1-100'])['changes']);
        self::assertSame(['catalog_search' => false], $profiles->suggest($caps, ['catalog_products' => '10001+'])['changes']);
    }

    public function testAdapterCannotWriteAnotherAdaptersField(): void
    {
        $profiles = $this->createStub(Profiles::class);
        $profiles->method('definition')->willReturn($this->profiles()->definition('KramKit_CheckoutStripe'));
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn(true);
        $policy = $this->createMock(FieldPolicy::class);
        $policy->expects(self::never())->method('permits');
        $this->expectException(\UnexpectedValueException::class);
        (new ProviderRegistry($modules, $policy, $profiles))->get('KramKit_CheckoutMollie', 'stores');
    }

    public static function ineligible(): array
    {
        return [
            ['kramkit_example/general/enabled', null, ''],
            ['kramkit_example/general/secret_key', null, ''],
            ['kramkit_example/general/display', 'kramkit_example/general/private_key', ''],
            ['kramkit_checkout/customization/show_coupon', 'kramkit_checkout/general/show_comment', ''],
            ['kramkit_ga/server/display_delivery', null, ''],
            ['kramkit_ga/server/display_delivery', null, 'Magento\Config\Model\Config\Backend\Encrypted'],
            ['kramkit_example/general/display', null, 'Other\Module\Model\Backend'],
            ['kramkit_core/general/display', null, ''],
            ['kramkit_assistant/general/display', null, ''],
        ];
    }

    #[DataProvider('ineligible')]
    public function testRejectsUnsafeFieldsBeforeConsultingTheConfigTree(string $path, ?string $storage, string $model): void
    {
        $tree = $this->createMock(Structure::class);
        $tree->expects(self::never())->method('getElement');
        $policy = new FieldPolicy($tree, $this->createStub(BackendFactory::class));
        self::assertFalse($policy->permits('KramKit_Example::config', $path, ['default'], $storage, $model, true));
    }

    public function testRejectsMissingParentVisibilityAndUnexpectedBackend(): void
    {
        $path = 'kramkit_example/general/display';
        $acl = 'KramKit_Example::config';
        $flags = ['showInDefault' => '1', 'showInStore' => '1'];
        $field = new DataObject($flags + [
            'path' => 'kramkit_example/general', 'id' => 'display', 'type' => 'select', '_elementType' => 'field',
            'source_model' => 'Magento\Config\Model\Config\Source\Yesno',
        ]);
        $tree = $this->createStub(Structure::class);
        $tree->method('getElement')->willReturnMap([
            ['kramkit_example', new DataObject(['resource' => $acl] + $flags)],
            ['kramkit_example/general', new DataObject(['showInDefault' => '1'])],
            [$path, $field],
        ]);
        $policy = new FieldPolicy($tree, $this->createStub(BackendFactory::class));
        self::assertTrue($policy->permits($acl, $path, ['default'], boolean: true));
        self::assertFalse($policy->permits($acl, $path, ['stores'], boolean: true));
        $field->setData('backend_model', 'Other\Module\Model\Backend');
        self::assertFalse($policy->permits($acl, $path, ['default'], boolean: true));
    }
}
