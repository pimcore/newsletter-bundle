<?php

declare(strict_types=1);

namespace Pimcore\Bundle\NewsletterBundle\Tests\Unit\Controller;

use Codeception\Test\Unit;
use Pimcore\Bundle\CustomReportsBundle\Tool\Config;
use Pimcore\Bundle\NewsletterBundle\Controller\Document\NewsletterController;
use Pimcore\Model\User;
use Pimcore\Security\User\User as UserProxy;
use ReflectionMethod;

class NewsletterControllerReportAccessTest extends Unit
{
    private function controllerFor(?User $user): NewsletterController
    {
        return new class ($user) extends NewsletterController {
            public function __construct(private ?User $testUser)
            {
            }

            protected function getAdminUser(bool $proxyUser = false): UserProxy|User|null
            {
                return $this->testUser;
            }
        };
    }

    private function isAllowed(NewsletterController $controller, Config $report): bool
    {
        $method = new ReflectionMethod(NewsletterController::class, 'isReportAllowedForUser');

        return $method->invoke($controller, $report);
    }

    public function testUserWithReportsConfigPermissionMayUseUnsharedReport(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isAdmin')->willReturn(false);
        $user->method('isAllowed')->willReturnCallback(static fn (string $key): bool => $key === 'reports_config');
        $user->method('getId')->willReturn(42);
        $user->method('getRoles')->willReturn([]);

        $report = new Config();
        $report->setShareGlobally(false);

        $this->assertTrue($this->isAllowed($this->controllerFor($user), $report));
    }

    public function testUserWithoutAccessMayNotUseUnsharedReport(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isAdmin')->willReturn(false);
        $user->method('isAllowed')->willReturn(false);
        $user->method('getId')->willReturn(42);
        $user->method('getRoles')->willReturn([]);

        $report = new Config();
        $report->setShareGlobally(false);

        $this->assertFalse($this->isAllowed($this->controllerFor($user), $report));
    }

    public function testWithoutAdminUserNoReportIsAllowed(): void
    {
        $report = new Config();
        $report->setShareGlobally(true);

        $this->assertFalse($this->isAllowed($this->controllerFor(null), $report));
    }
}
