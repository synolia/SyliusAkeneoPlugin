<?php

declare(strict_types=1);

namespace Tests\Synolia\SyliusAkeneoPlugin\PHPUnit\Controller;

use PHPUnit\Framework\Attributes\CoversNothing;
use Sylius\Component\Core\Model\AdminUserInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * @internal
 */
#[CoversNothing]
final class ApiConfigurationPageTest extends WebTestCase
{
    public function testTheAdminApiConfigurationPageRemovedInV5IsNotFound(): void
    {
        $client = self::createClient();
        $adminUser = self::getContainer()->get('sylius.repository.admin_user')->findOneBy(['username' => 'sylius']);
        self::assertInstanceOf(AdminUserInterface::class, $adminUser);
        $client->loginUser($adminUser, 'admin');

        $client->request('GET', '/admin/akeneo/api/configuration');

        self::assertResponseStatusCodeSame(404);
    }
}
