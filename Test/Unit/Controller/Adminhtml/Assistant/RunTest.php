<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit\Controller\Adminhtml\Assistant;

use KramKit\AiAssistant\Controller\Adminhtml\Assistant\Run;
use KramKit\AiAssistant\Model\Workspace;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Locale\ResolverInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RunTest extends TestCase
{
    public static function actions(): array
    {
        return [
            'chat uses the active Admin locale' => ['ask', 'fr_CA'],
            'local search needs no chat locale' => ['search', null],
        ];
    }

    #[DataProvider('actions')]
    public function testLocaleComesFromMagentoInsteadOfTheWidget(string $action, ?string $expected): void
    {
        $payload = ['token' => 'page', 'action' => $action, 'question' => 'Blog?', 'locale' => 'de_DE'];
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn(true);
        $request->method('getPostValue')->willReturn(json_encode($payload, JSON_THROW_ON_ERROR));
        $resolver = $this->createMock(ResolverInterface::class);
        $resolver->expects($expected === null ? self::never() : self::once())->method('getLocale')->willReturn('fr_CA');
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getLocaleResolver')->willReturn($resolver);
        $validator = $this->createStub(Validator::class);
        $validator->method('validate')->willReturn(true);
        $workspace = $this->createMock(Workspace::class);
        $workspace->expects(self::once())->method('run')->with('page', $action, $payload, $expected)->willReturn([]);
        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setData')->with(['data' => []])->willReturnSelf();
        $factory = $this->createStub(JsonFactory::class);
        $factory->method('create')->willReturn($result);

        $controller = new Run($context, $factory, $validator, $workspace, new NullLogger());
        self::assertSame($result, $controller->execute());
    }
}
