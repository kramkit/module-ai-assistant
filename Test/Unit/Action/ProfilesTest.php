<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit\Action;

use KramKit\AiAssistant\Model\Action\FieldPolicy;
use KramKit\AiAssistant\Model\Action\Profiles;
use KramKit\AiAssistant\Model\Action\ProviderRegistry;
use Magento\Config\Model\Config\BackendFactory;
use Magento\Config\Model\Config\Compiler\IncludeElement;
use Magento\Config\Model\Config\SchemaLocator;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Converter;
use Magento\Config\Model\Config\Structure\Mapper\Dependencies;
use Magento\Config\Model\Config\Structure\Mapper\ExtendsMapper;
use Magento\Config\Model\Config\Structure\Mapper\Factory;
use Magento\Config\Model\Config\Structure\Mapper\Helper\RelativePathConverter;
use Magento\Config\Model\Config\Structure\Reader;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Config\FileResolverInterface;
use Magento\Framework\Config\ValidationStateInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem\Directory\ReadFactory;
use Magento\Framework\Filesystem\DriverPool;
use Magento\Framework\Module\Dir\Reader as ModuleDirectoryReader;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\View\TemplateEngine\Xhtml\Compiler;
use Magento\Framework\View\TemplateEngine\Xhtml\Compiler\Attribute;
use Magento\Framework\View\TemplateEngine\Xhtml\Compiler\Cdata;
use Magento\Framework\View\TemplateEngine\Xhtml\Compiler\Comment;
use Magento\Framework\View\TemplateEngine\Xhtml\Compiler\Text;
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

    private function configStructure(string $root): Structure
    {
        $files = [];
        foreach (glob($root . '/KramKit_*/etc/adminhtml/system.xml') as $file) {
            $files[$file] = file_get_contents($file);
        }
        $resolver = $this->createStub(FileResolverInterface::class);
        $resolver->method('get')->willReturn($files);
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('create')->willReturnCallback(
            static fn (string $class) => match ($class) {
                Dependencies::class, ExtendsMapper::class => new $class(new RelativePathConverter()),
                default => new $class(),
            }
        );
        $directories = $this->createStub(ModuleDirectoryReader::class);
        $directories->method('getModuleDir')->willReturnCallback(
            static fn ($type, $module) => $root . '/' . $module . '/' . $type
        );
        $compiler = new Compiler(new Text([]), new Attribute([]), new Cdata(), new Comment(), [
            'include' => new IncludeElement($directories, new ReadFactory(new DriverPool())),
        ]);
        $reader = new Reader(
            $resolver,
            new Converter(new Factory($objectManager)),
            $this->createStub(SchemaLocator::class),
            $this->createStub(ValidationStateInterface::class),
            $compiler
        );
        $sections = $reader->read()['config']['system']['sections'];
        $structure = $this->createStub(Structure::class);
        $structure->method('getElement')->willReturnCallback(static function (string $path) use ($sections): DataObject {
            $children = $sections;
            $element = [];
            foreach (explode('/', $path) as $part) {
                $element = $children[$part] ?? [];
                $children = $element['children'] ?? [];
            }
            return new DataObject($element);
        });
        return $structure;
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
        $policy = new FieldPolicy($this->configStructure($root), $this->createStub(BackendFactory::class));
        $registry = new ProviderRegistry($manager, $policy, $profiles, [
            'KramKit_FreeGift' => new \KramKit\FreeGift\Model\Assistant\ConfigurationProvider(),
        ]);
        self::assertCount(count($catalog), array_unique(array_column($catalog, 'module')));
        self::assertCount(count($catalog), array_unique(array_column($catalog, 'package')));
        $configurable = array_filter($catalog, static fn (array $item) => empty($item['guidance_only']));
        self::assertGreaterThanOrEqual(31, count($configurable));
        foreach ($catalog as $product) {
            $module = $product['module'];
            $package = json_decode(file_get_contents($root . '/' . $module . '/composer.json'), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame($product['package'], $package['name']);
            $found = [];
            $acl = '';
            foreach (['default', 'websites', 'stores'] as $scope) {
                try {
                    $definition = $registry->get($module, $scope);
                } catch (LocalizedException) {
                    continue;
                }
                $found += $definition['fields'];
                $acl = $definition['acl'];
                self::assertStringNotContainsString('kramkit_', json_encode($registry->schema($definition['fields'])));
            }
            if (!empty($product['guidance_only'])) {
                self::assertSame([], $found, $module);
                continue;
            }
            self::assertNotEmpty($found, $module);
            $aclOwner = explode('::', $acl, 2)[0];
            $aclXml = simplexml_load_file($root . '/' . $aclOwner . '/etc/acl.xml');
            self::assertNotFalse($aclXml, $aclOwner);
            self::assertNotEmpty($aclXml->xpath('//resource[@id="' . $acl . '"]'), $module);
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
        self::assertGreaterThanOrEqual(49, count($paths));
    }

    public function testCatalogAdvicePreservesUnknownAndLockedValues(): void
    {
        $profiles = $this->profiles();
        $caps = ['module' => 'KramKit_Blog', 'current' => [
            'linked_products' => ['value' => false, 'writable' => false],
            'catalog_search' => ['value' => true, 'writable' => true],
        ]];
        self::assertTrue($profiles->needsCatalogSize($caps));
        self::assertSame([], $profiles->suggest($caps, [])['changes']);
        self::assertSame([], $profiles->suggest($caps, ['catalog_products' => 'empty'])['changes']);
        self::assertSame([], $profiles->suggest($caps, ['catalog_products' => '1-100'])['changes']);
        self::assertSame(['catalog_search' => false], $profiles->suggest($caps, ['catalog_products' => '10001+'])['changes']);
        $caps['current']['catalog_search']['writable'] = false;
        $caps['current']['linked_products']['writable'] = true;
        self::assertFalse($profiles->needsCatalogSize($caps));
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
