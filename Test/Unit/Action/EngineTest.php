<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit\Action;

use KramKit\AiAssistant\Model\Action\Access;
use KramKit\AiAssistant\Model\Action\Engine;
use KramKit\AiAssistant\Model\Action\ProviderRegistry;
use KramKit\AiAssistant\Model\Action\FieldPolicy;
use KramKit\AiAssistant\Model\Action\Profiles;
use KramKit\AiAssistant\Model\Action\Storage;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\MessageQueue\PoisonPill\PoisonPillPutInterface;
use Magento\Framework\Module\Manager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class EngineTest extends TestCase
{
    private const CHAIN = [
        ['type' => 'default', 'id' => 0, 'code' => null],
        ['type' => 'websites', 'id' => 1, 'code' => 'base'],
        ['type' => 'stores', 'id' => 2, 'code' => 'example'],
    ];
    private const BEFORE = [
        'product' => ['value' => true, 'inherited' => true, 'writable' => true, 'rows' => [null, null, null]],
    ];
    private const AFTER = [
        'product' => ['value' => false, 'inherited' => false, 'writable' => true, 'rows' => [null, null, [
            'config_id' => 42,
            'value' => '0',
            'updated_at' => '2026-12-23 01:00:00',
        ]]],
    ];

    private Storage&MockObject $storage;
    private ReinitableConfigInterface&MockObject $config;
    private PoisonPillPutInterface&MockObject $consumerSignal;
    private array $plan;

    protected function setUp(): void
    {
        $this->storage = $this->createMock(Storage::class);
        $this->storage->method('transaction')->willReturnCallback(static fn (callable $operation) => $operation());
        $this->storage->method('scopeChain')->willReturn(self::CHAIN);
        $this->storage->method('insertPlan')->willReturnCallback(function (array $plan): void {
            $this->plan = $plan;
        });
        $this->storage->method('getPlan')->willReturnCallback(function (string $id, int $adminId): array {
            self::assertSame($id, $this->plan['action_id']);
            self::assertSame(17, $adminId);
            return $this->plan;
        });
        $this->storage->method('updatePlan')->willReturnCallback(function (array $plan, string $status, array $updates): bool {
            self::assertSame($this->plan['action_id'], $plan['action_id']);
            self::assertSame($this->plan['status'], $status);
            $this->plan = array_replace($this->plan, $updates);
            return true;
        });
        $this->config = $this->createMock(ReinitableConfigInterface::class);
        $this->consumerSignal = $this->createMock(PoisonPillPutInterface::class);
    }

    public function testApplyAndRollbackPreserveInheritanceAndRejectReplay(): void
    {
        $this->storage->method('snapshot')
            ->willReturnOnConsecutiveCalls(self::BEFORE, self::BEFORE, self::AFTER, self::AFTER, self::BEFORE);
        $this->storage->expects(self::once())->method('setValues')
            ->with(self::CHAIN[2], self::callback(is_array(...)), ['product' => false], self::BEFORE);
        $this->storage->expects(self::once())->method('restoreValues')
            ->with(self::CHAIN[2], self::callback(is_array(...)), ['product' => false], self::BEFORE, self::AFTER);
        $this->config->expects(self::exactly(2))->method('reinit')->willReturnSelf();
        $this->consumerSignal->expects(self::exactly(2))->method('put')->willReturn('signal');
        $engine = $this->engine();

        $preview = $engine->preview('KramKit_Promotion', 'stores', 2, ['product' => false]);
        self::assertSame('pending', $preview['status']);
        self::assertSame([
            'field' => 'product',
            'label' => 'Product page preview',
            'before' => true,
            'after' => false,
            'before_inherited' => true,
            'after_inherited' => false,
        ], $preview['changes'][0]);
        self::assertSame('applied', $engine->apply($preview['id'])['status']);
        $rollback = $engine->rollback($preview['id']);
        self::assertSame('rolled_back', $rollback['status']);
        self::assertTrue($rollback['changes'][0]['after']);
        self::assertTrue($rollback['changes'][0]['after_inherited']);
        $this->expectException(LocalizedException::class);
        $engine->apply($preview['id']);
    }

    public function testModelProposalCreatesOnlyAReviewWithBeforeAndAfterValues(): void
    {
        $this->storage->method('snapshot')->willReturn(self::BEFORE);
        $this->storage->expects(self::never())->method('setValues');
        $this->config->expects(self::never())->method('reinit');
        $this->consumerSignal->expects(self::never())->method('put');
        $engine = $this->engine();
        $context = $engine->capabilities('KramKit_Promotion', 'stores', 2);
        $preview = $engine->preview('KramKit_Promotion', 'stores', 2, ['product' => false], $context);
        self::assertSame('pending', $preview['status']);
        self::assertTrue($preview['changes'][0]['before']);
        self::assertTrue($preview['changes'][0]['before_inherited']);
        self::assertFalse($preview['changes'][0]['after']);
        self::assertFalse($preview['changes'][0]['after_inherited']);
    }

    public function testRejectsChangedInheritanceWhileWaitingForTheModel(): void
    {
        $snapshot = self::BEFORE;
        $snapshot['product']['inherited'] = false;
        $this->storage->method('snapshot')->willReturnOnConsecutiveCalls(self::BEFORE, $snapshot);
        $this->storage->expects(self::never())->method('insertPlan');
        $this->storage->expects(self::never())->method('setValues');
        $this->config->expects(self::never())->method('reinit');
        $this->consumerSignal->expects(self::never())->method('put');
        $engine = $this->engine();
        $context = $engine->capabilities('KramKit_Promotion', 'stores', 2);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Settings changed during the request');
        $engine->preview('KramKit_Promotion', 'stores', 2, ['product' => false], $context);
    }

    public function testARepeatedCurrentValueIsNotAnAiChange(): void
    {
        $this->storage->method('snapshot')->willReturn(self::BEFORE);
        $this->storage->expects(self::never())->method('insertPlan');
        $this->storage->expects(self::never())->method('setValues');
        $this->config->expects(self::never())->method('reinit');
        $this->consumerSignal->expects(self::never())->method('put');
        $engine = $this->engine();
        $context = $engine->capabilities('KramKit_Promotion', 'stores', 2);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('repeats a current value');
        $engine->preview('KramKit_Promotion', 'stores', 2, ['product' => true], $context);
    }

    public function testRejectsStalePreviewBeforeWriting(): void
    {
        $this->storage->method('snapshot')->willReturnOnConsecutiveCalls(self::BEFORE, self::AFTER);
        $this->storage->expects(self::never())->method('setValues');
        $this->config->expects(self::never())->method('reinit');
        $this->consumerSignal->expects(self::never())->method('put');
        $engine = $this->engine();
        $preview = $engine->preview('KramKit_Promotion', 'stores', 2, ['product' => false]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Configuration changed');
        $engine->apply($preview['id']);
    }

    public function testRefreshFailureCanBeRetriedWithoutRepeatingConfigurationWrites(): void
    {
        $this->storage->method('snapshot')->willReturnOnConsecutiveCalls(self::BEFORE, self::BEFORE, self::AFTER);
        $this->storage->expects(self::once())->method('setValues');
        $outage = true;
        $this->config->expects(self::exactly(2))->method('reinit')->willReturnCallback(function () use (&$outage) {
            if ($outage) {
                $outage = false;
                throw new \RuntimeException('Cache unavailable');
            }
            return $this->config;
        });
        $this->consumerSignal->expects(self::once())->method('put')->willReturn('signal');
        $engine = $this->engine();
        $preview = $engine->preview('KramKit_Promotion', 'stores', 2, ['product' => false]);

        self::assertTrue($engine->apply($preview['id'])['refresh_pending']);
        $retried = $engine->apply($preview['id']);
        self::assertSame('applied', $retried['status']);
        self::assertFalse($retried['refresh_pending']);
    }

    private function engine(): Engine
    {
        $policy = $this->createStub(FieldPolicy::class);
        $policy->method('permits')->willReturnCallback(
            static fn ($acl, $path) => str_starts_with($path, 'kramkit_promotion/')
        );
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn(true);
        $provider = new class {
            public function getDefinition(): array
            {
                return [
                    'acl' => 'KramKit_Promotion::config',
                    'fields' => [
                        'product' => [
                            'path' => 'kramkit_promotion/display/product',
                            'scopes' => ['stores'],
                            'schema' => ['type' => 'boolean', 'title' => 'Product page preview'],
                        ],
                    ],
                ];
            }
        };
        $access = $this->createStub(Access::class);
        $access->method('adminId')->willReturn(17);
        $cacheTypes = $this->createStub(TypeListInterface::class);
        $cacheTypes->method('getTypes')->willReturn([]);
        return new Engine(
            $access,
            new ProviderRegistry($modules, $policy, $this->createStub(Profiles::class), ['KramKit_Promotion' => $provider]),
            $this->storage,
            $this->config,
            $cacheTypes,
            $this->consumerSignal,
            new NullLogger(),
            $this->createStub(\Magento\Framework\Event\ManagerInterface::class),
        );
    }
}
