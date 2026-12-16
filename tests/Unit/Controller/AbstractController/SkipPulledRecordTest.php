<?php

declare(strict_types=1);

namespace Tests\Unit\Controller\AbstractController;

use Jtl\Connector\Core\SyncError\SyncErrorCollectorInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Tests\Support\Controller\ConcreteAbstractController;
use Tests\Support\InMemorySyncErrorCollector;

/**
 * Covers skipPulledRecord(): a pull skips a record that it cannot map instead of failing, and reports its error.
 */
final class SkipPulledRecordTest extends TestCase
{
    public function testLogsAndCollectsTheErrorWithTheIdOfTheRecord(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(self::stringContains('Skipped CustomerOrder 6 in the pull'));
        $collector  = new InMemorySyncErrorCollector();
        $controller = new ConcreteAbstractController();
        $controller->injectLogger($logger);
        $controller->setSyncErrorCollector($collector);

        $controller->callSkipPulledRecord('CustomerOrder', '6', new \RuntimeException('broken order'));

        $errors = $collector->getAll();
        self::assertCount(1, $errors);
        self::assertSame('CustomerOrder', $errors[0]->getController());
        self::assertSame('pull', $errors[0]->getAction());
        self::assertSame('6', $errors[0]->getEntityId());
        // JTL-Wawi gets the errors of pushes with its own ids
        self::assertSame('PrestaShop id 6: broken order', $errors[0]->getMessage());
    }

    public function testCollectsARecordOnlyOncePerSync(): void
    {
        // every pull of a sync selects the skipped record again, as it stays unlinked
        $collector  = new InMemorySyncErrorCollector();
        $controller = new ConcreteAbstractController();
        $controller->setSyncErrorCollector($collector);

        $controller->callSkipPulledRecord('CustomerOrder', '6', new \RuntimeException('broken order'));
        $controller->callSkipPulledRecord('CustomerOrder', '6', new \RuntimeException('broken order'));
        $controller->callSkipPulledRecord('Customer', '6', new \RuntimeException('broken customer'));

        // the next pull of the sync is another request, with another controller
        $nextRequest = new ConcreteAbstractController();
        $nextRequest->setSyncErrorCollector($collector);
        $nextRequest->callSkipPulledRecord('CustomerOrder', '6', new \RuntimeException('broken order'));

        $errors = $collector->getAll();
        self::assertCount(2, $errors);
        self::assertSame('CustomerOrder', $errors[0]->getController());
        self::assertSame('Customer', $errors[1]->getController());
    }

    public function testAFailingCollectorDoesNotFailThePull(): void
    {
        $collector = $this->createMock(SyncErrorCollectorInterface::class);
        $collector->method('getAll')->willThrowException(new \RuntimeException('sync_errors.s3db is not writable'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(self::stringContains('Could not collect the sync error of Payment 101'));
        $controller = new ConcreteAbstractController();
        $controller->injectLogger($logger);
        $controller->setSyncErrorCollector($collector);

        $controller->callSkipPulledRecord('Payment', '101', new \RuntimeException('broken payment'));
    }
}
