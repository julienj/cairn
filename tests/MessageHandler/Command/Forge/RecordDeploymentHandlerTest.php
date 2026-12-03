<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Command\Forge;

use App\Entity\CodeRepository;
use App\Entity\Enum\JournalEntryType;
use App\Entity\Issue;
use App\Entity\RepositoryEnvironment;
use App\Forge\GitLab\GitLabApi;
use App\Message\Command\Forge\RecordDeployment;
use App\Message\CommandBus;
use App\Tests\KernelHelpers;
use App\Tests\MessageHandler\Command\Issue\IssueFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Exception\ValidationFailedException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class RecordDeploymentHandlerTest extends KernelTestCase
{
    use KernelHelpers;

    private const string FIRST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string SECOND = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string THIRD = 'cccccccccccccccccccccccccccccccccccccccc';

    private CommandBus $commands;
    private EntityManagerInterface $entityManager;
    private ForgeTestSupport $forge;
    private Issue $issue;
    private CodeRepository $repository;
    /** @var list<MockResponse> */
    private array $responses = [];

    protected function setUp(): void
    {
        self::bootKernel();
        self::applyConfiguration();
        $this->commands = self::commandBus();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $fixtures = new IssueFixtures($this->entityManager, $this->commands);
        $this->forge = new ForgeTestSupport($this->entityManager);
        $this->issue = $fixtures->createIssue($fixtures->client);
        $this->repository = $this->forge->link($fixtures->access->shop);
    }

    private function gitlab(string $token, MockResponse ...$responses): void
    {
        $this->responses = array_values($responses);
        self::getContainer()->set(GitLabApi::class, new GitLabApi(new MockHttpClient($this->responses), self::getContainer()->get(UrlGeneratorInterface::class), 'https://gitlab.test/', $token, 'https://cairn.test'));
    }

    /** What the forge answers when asked for the commits between two others. */
    private function commits(string ...$messages): MockResponse
    {
        $commits = [];
        foreach (array_values($messages) as $i => $message) {
            $commits[] = ['id' => str_pad((string) $i, 40, 'd', \STR_PAD_LEFT), 'title' => strtok($message, "\n"), 'message' => $message, 'web_url' => 'https://gitlab.test/c/'.$i, 'author_name' => 'Nadia Benali'];
        }

        return new MockResponse((string) json_encode(['commits' => $commits]));
    }

    private function deploy(string $sha, string $environment = 'production'): mixed
    {
        return $this->commands->dispatch(new RecordDeployment((int) $this->repository->getId(), $environment, $sha, 'https://gitlab.test/maison-dupont/shop/-/jobs/796'));
    }

    /**
     * @return list<\App\Entity\JournalEntry>
     */
    private function deployments(Issue $issue): array
    {
        return array_values(array_filter($this->forge->journal($issue), static fn ($entry): bool => JournalEntryType::Deployed === $entry->getType()));
    }

    public function testTheFirstDeploymentOfAnEnvironmentOnlySaysWhereToCountFrom(): void
    {
        $this->gitlab('glpat-test');

        self::assertSame([], $this->deploy(self::FIRST));

        $environment = $this->entityManager->getRepository(RepositoryEnvironment::class)->findOneBy(['codeRepository' => $this->repository, 'name' => 'production']);
        self::assertSame(self::FIRST, $environment?->getSha());
        self::assertSame([], $this->deployments($this->issue));
    }

    public function testTheIssuesBetweenTwoDeploymentsAreJournaledOnce(): void
    {
        $this->gitlab('glpat-test', $this->commits(
            \sprintf("fix(export): paginate\n\nCloses %s", $this->issue->getKey()),
            \sprintf('test(export): 8 000 orders (%s)', $this->issue->getKey()),
            'chore: no key here',
            'fix: an issue that does not exist, XX-YY-99',
        ));
        $this->deploy(self::FIRST);

        $shipped = $this->deploy(self::SECOND);

        self::assertSame([$this->issue], $shipped);
        self::assertSame('https://gitlab.test/api/v4/projects/maison-dupont%2Fshop/repository/compare?from='.self::FIRST.'&to='.self::SECOND.'&straight=false', $this->responses[0]->getRequestUrl());
        $entries = $this->deployments($this->issue);
        self::assertCount(1, $entries, 'one entry per issue and deployment, whatever the commits');
        self::assertSame('production', $entries[0]->text('environment'));
        self::assertSame('maison-dupont/shop', $entries[0]->text('repository'));
        self::assertSame('bbbbbbbb', $entries[0]->text('sha'));
        self::assertSame('https://gitlab.test/maison-dupont/shop/-/jobs/796', $entries[0]->text('url'));
        self::assertNull($entries[0]->getAuthor());
        self::assertTrue($entries[0]->isPrivate());
    }

    public function testADeploymentSeenAgainIsNotJournaledTwice(): void
    {
        $this->gitlab('glpat-test', $this->commits('fix: '.$this->issue->getKey()));
        $this->deploy(self::FIRST);
        $this->deploy(self::SECOND);

        self::assertSame([], $this->deploy(self::SECOND), 'no second call to the forge either: the mock has no answer left');
        self::assertCount(1, $this->deployments($this->issue));
    }

    public function testEachEnvironmentCountsFromItsOwnDeployment(): void
    {
        $this->gitlab('glpat-test', $this->commits('fix: '.$this->issue->getKey()));
        $this->deploy(self::FIRST, 'staging');
        $this->deploy(self::SECOND, 'production');

        self::assertSame([$this->issue], $this->deploy(self::THIRD, 'production'));

        self::assertStringContainsString('from='.self::SECOND.'&to='.self::THIRD, $this->responses[0]->getRequestUrl(), 'counted from the production of before, not from staging');
        self::assertSame(['production'], array_map(static fn ($entry): string => $entry->text('environment'), $this->deployments($this->issue)));
        $staging = $this->entityManager->getRepository(RepositoryEnvironment::class)->findOneBy(['codeRepository' => $this->repository, 'name' => 'staging']);
        self::assertSame(self::FIRST, $staging?->getSha());
    }

    public function testWhenTheForgeRefusesTheNextDeploymentCoversWhatThisOneShipped(): void
    {
        $this->gitlab('glpat-test', new MockResponse('{"message":"500"}', ['http_code' => 500]), $this->commits('fix: '.$this->issue->getKey()));
        $this->deploy(self::FIRST);

        self::assertSame([], $this->deploy(self::SECOND));
        self::assertSame([], $this->deployments($this->issue));

        $environment = $this->entityManager->getRepository(RepositoryEnvironment::class)->findOneBy(['codeRepository' => $this->repository, 'name' => 'production']);
        self::assertSame(self::FIRST, $environment?->getSha(), 'it stays where it was');

        self::assertSame([$this->issue], $this->deploy(self::THIRD));
        self::assertStringContainsString('from='.self::FIRST.'&to='.self::THIRD, $this->responses[1]->getRequestUrl());
    }

    public function testWithoutAnInstanceTokenTheEnvironmentMovesOnWithoutJournaling(): void
    {
        $this->gitlab('');
        $this->deploy(self::FIRST);

        self::assertSame([], $this->deploy(self::SECOND));

        $environment = $this->entityManager->getRepository(RepositoryEnvironment::class)->findOneBy(['codeRepository' => $this->repository, 'name' => 'production']);
        self::assertSame(self::SECOND, $environment?->getSha());
        self::assertSame([], $this->deployments($this->issue));
    }

    #[DataProvider('refused')]
    public function testOnlyACommitAndAnAddressOfTheWebAreTaken(string $sha, string $url): void
    {
        $this->gitlab('glpat-test');

        try {
            $this->commands->dispatch(new RecordDeployment((int) $this->repository->getId(), 'production', $sha, $url));
            self::fail('The deployment was taken.');
        } catch (ValidationFailedException) {
        }

        self::assertNull($this->entityManager->getRepository(RepositoryEnvironment::class)->findOneBy(['codeRepository' => $this->repository]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        yield 'the name of a branch' => ['main', ''];
        yield 'a range of revisions' => ['aaaaaaa..bbbbbbb', ''];
        yield 'a sha followed by a line' => [self::FIRST."\n", ''];
        yield 'an address that is not of the web' => [self::FIRST, 'javascript:alert(1)'];
    }

    public function testAnUnknownRepositoryEndsQuietly(): void
    {
        $this->gitlab('glpat-test');

        self::assertSame([], $this->commands->dispatch(new RecordDeployment(0, 'production', self::FIRST)));
    }
}
