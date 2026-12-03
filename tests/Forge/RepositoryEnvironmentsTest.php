<?php

declare(strict_types=1);

namespace App\Tests\Forge;

use App\Entity\RepositoryEnvironment;
use App\Forge\GitLab\GitLabApi;
use App\Forge\RepositoryEnvironments;
use App\Tests\MessageHandler\Command\Forge\ForgeTestSupport;
use App\Tests\Security\AccessFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class RepositoryEnvironmentsTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private ForgeTestSupport $forge;
    private AccessFixtures $access;
    private MockHttpClient $client;

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get('cache.app')->clear();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->forge = new ForgeTestSupport($this->entityManager);
        $this->access = new AccessFixtures($this->entityManager);
    }

    private function gitlab(string $token, MockResponse ...$responses): void
    {
        $this->client = new MockHttpClient(array_values($responses));
        self::getContainer()->set(GitLabApi::class, new GitLabApi($this->client, self::getContainer()->get(UrlGeneratorInterface::class), 'https://gitlab.test/', $token, 'https://cairn.test'));
    }

    private function environments(): RepositoryEnvironments
    {
        return self::getContainer()->get(RepositoryEnvironments::class);
    }

    public function testTheEnvironmentsOfTheForgeAndTheOnesSeenAreMergedAndSorted(): void
    {
        $repository = $this->forge->link($this->access->shop);
        $this->entityManager->persist(new RepositoryEnvironment($repository, 'Staging', str_repeat('a', 40)));
        $this->entityManager->persist(new RepositoryEnvironment($repository, 'review/old', str_repeat('a', 40)));
        $this->entityManager->flush();
        $this->gitlab('glpat-test', new MockResponse('[{"name":"production"},{"name":"Staging"}]'));

        self::assertSame(['production', 'review/old', 'Staging'], $this->environments()->of($this->access->shop));
    }

    public function testTheForgeIsAskedOnceForARepositoryWhateverTheNumberOfForms(): void
    {
        $this->forge->link($this->access->shop);
        $this->gitlab('glpat-test', new MockResponse('[{"name":"production"}]'));

        $this->environments()->of($this->access->shop);
        $this->environments()->of($this->access->shop);

        self::assertSame(1, $this->client->getRequestsCount());
    }

    public function testAForgeThatRefusesLeavesTheEnvironmentsSeenAndIsNotAskedAgainAtOnce(): void
    {
        $repository = $this->forge->link($this->access->shop);
        $this->entityManager->persist(new RepositoryEnvironment($repository, 'production', str_repeat('a', 40)));
        $this->entityManager->flush();
        $this->gitlab('glpat-test', new MockResponse('{"message":"500"}', ['http_code' => 500]));

        $first = $this->environments()->of($this->access->shop);
        $second = $this->environments()->of($this->access->shop);

        self::assertSame(['production'], $first, 'the environments seen remain');
        self::assertSame($first, $second);
        self::assertSame(1, $this->client->getRequestsCount(), 'a form must not wait on a forge that is down every time');
    }

    public function testWithoutAnInstanceTokenTheForgeIsNotAsked(): void
    {
        $this->forge->link($this->access->shop);
        $this->gitlab('');

        self::assertSame([], $this->environments()->of($this->access->shop));
        self::assertSame(0, $this->client->getRequestsCount());
    }

    public function testTheRepositoriesOfAnotherProjectAreNotMixedIn(): void
    {
        $this->forge->link($this->access->intranet, 'maison-dupont/intranet');
        $this->gitlab('glpat-test', new MockResponse('[{"name":"intranet-prod"}]'));

        self::assertSame([], $this->environments()->of($this->access->shop));
        self::assertSame(0, $this->client->getRequestsCount());
    }
}
