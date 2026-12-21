<?php

declare(strict_types=1);

namespace Pimcore\Bundle\NewsletterBundle\Tests\Unit\CustomReports;

use Codeception\Test\Unit;
use Pimcore\Bundle\NewsletterBundle\CustomReports\Tool\Adapter\ReportAddressSourceAdapterFactory;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\ServiceLocator;

class ReportAddressSourceAdapterFactoryTest extends Unit
{
    private function createFactory(): ReportAddressSourceAdapterFactory
    {
        return new ReportAddressSourceAdapterFactory(new ServiceLocator([]));
    }

    public function testMissingReportIdThrowsControlledException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->createFactory()->create(['emailFieldName' => 'email']);
    }

    public function testNonStringReportIdThrowsControlledException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->createFactory()->create(['reportId' => ['x'], 'emailFieldName' => 'email']);
    }
}
