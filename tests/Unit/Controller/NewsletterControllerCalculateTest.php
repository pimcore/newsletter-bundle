<?php

declare(strict_types=1);

namespace Pimcore\Bundle\NewsletterBundle\Tests\Unit\Controller;

use Codeception\Test\Unit;
use Pimcore\Bundle\NewsletterBundle\Controller\Document\NewsletterController;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class NewsletterControllerCalculateTest extends Unit
{
    public function testCalculateRequiresAccessibleNewsletterDocument(): void
    {
        $subclass = new class () extends NewsletterController {
            public function __construct()
            {
            }

            protected function checkPermission(string $permission): void
            {
                // feature permission `newsletters` is granted; only object-level checks are under test
            }
        };
        $controller = (new ReflectionClass($subclass))->newInstanceWithoutConstructor();

        $request = new Request([], [
            'id' => '999999999',
            'addressAdapterName' => 'csvList',
            'adapterParams' => '{"csvList":"a@example.com"}',
        ]);

        try {
            $controller->calculateAction($request);
            $this->fail('calculate must load the newsletter document and enforce a document permission');
        } catch (HttpException $e) {
            // unknown or inaccessible document: 404 or 403
            $this->assertContains($e->getStatusCode(), [403, 404]);
        }
    }
}
