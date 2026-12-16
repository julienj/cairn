<?php

declare(strict_types=1);

namespace App\Tests\OAuth;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\Enum\OAuthResource;
use App\Entity\OAuthAuthorizationCode;
use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use App\Entity\OAuthToken;
use App\Factory\UserFactory;
use App\OAuth\OAuthPruner;
use App\OAuth\OpaqueSecret;
use App\Repository\OAuthClientRepository;
use App\Repository\OAuthGrantRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class OAuthPrunerTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    public function testWhatNobodyCanUseAnyMoreGoes(): void
    {
        self::mockTime('2026-03-03 10:00:00');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $user = UserFactory::new()->internal()->create();
        $used = OAuthClient::registered('Used', ['https://used.example/callback']);
        $abandoned = OAuthClient::registered('Abandoned', ['https://abandoned.example/callback']);
        $declared = OAuthClient::declared('Declared', ['https://declared.example/callback'], OpaqueSecret::generate(OpaqueSecret::CLIENT));
        $grant = new OAuthGrant($user, $used, ApiTokenScope::Read, OAuthResource::Mcp);
        $forgotten = new OAuthGrant($user, $abandoned, ApiTokenScope::Read, OAuthResource::Mcp);
        foreach ([$used, $abandoned, $declared, $grant, $forgotten,
            new OAuthToken($forgotten, OpaqueSecret::generate(OpaqueSecret::ACCESS), OpaqueSecret::generate(OpaqueSecret::REFRESH)),
            new OAuthAuthorizationCode(OpaqueSecret::generate(OpaqueSecret::CODE), $user, $used, 'https://used.example/callback', ApiTokenScope::Read, OAuthResource::Mcp, str_repeat('a', 43)),
        ] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        self::mockTime('2026-04-01 10:00:00');
        $entityManager->persist(new OAuthToken($grant, OpaqueSecret::generate(OpaqueSecret::ACCESS), OpaqueSecret::generate(OpaqueSecret::REFRESH)));
        $entityManager->flush();
        $pruner = self::getContainer()->get(OAuthPruner::class);

        self::mockTime('2026-04-05 10:00:00');
        self::assertSame(['codes' => 1, 'tokens' => 1, 'grants' => 1, 'clients' => 1], $pruner->prune());
        self::assertSame(['codes' => 0, 'tokens' => 0, 'grants' => 0, 'clients' => 0], $pruner->prune());

        $entityManager->clear();
        $names = array_map(static fn (OAuthClient $client): string => $client->getName(), self::getContainer()->get(OAuthClientRepository::class)->findAllOrdered());
        self::assertSame(['Declared', 'Used'], $names, 'an application an administrator declared stays, used or not');
        self::assertCount(1, self::getContainer()->get(OAuthGrantRepository::class)->findAll());
    }
}
