<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Query\Issue;

use App\Entity\Issue;
use App\Entity\User;
use App\Message\Command\Issue\AddComment;
use App\Message\Command\Issue\FollowIssue;
use App\Message\Command\Issue\UnfollowIssue;
use App\Message\Command\Issue\UpdateIssue;
use App\Message\CommandBus;
use App\Message\Query\Issue\ListAssignees;
use App\Tests\Config\Fixture\DefinitionFactory;
use App\Tests\KernelHelpers;
use App\Tests\MessageHandler\Command\Issue\IssueFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The names run against the expected order, so that only the tie to the
 * issue can explain it.
 */
final class ListAssigneesHandlerTest extends KernelTestCase
{
    use KernelHelpers;

    private CommandBus $commands;
    private IssueFixtures $fixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        self::applyConfiguration();
        $this->commands = self::commandBus();
        $this->fixtures = new IssueFixtures(self::getContainer()->get(EntityManagerInterface::class), $this->commands);
    }

    public function testTheAuthorThenWhoActedThenWhoFollowsThenTheOthersEachByName(): void
    {
        $zoe = $this->developer('zoe');
        $yann = $this->developer('yann');
        $xavier = $this->developer('xavier');
        $walid = $this->developer('walid');
        $bruno = $this->developer('bruno');
        $this->developer('alice');
        $issue = $this->fixtures->createIssue($zoe);
        $this->comment($yann, $issue);
        $this->commands->dispatch(new UpdateIssue((int) $xavier->getId(), $issue->getKey(), assigneeId: (int) $xavier->getId()));
        $this->follow($walid, $issue);
        $this->follow($bruno, $issue);
        $this->follow($yann, $issue);
        $this->follow($zoe, $issue);

        $names = $this->assignees($this->fixtures->manager, $issue);

        // Thomas manages the workspace and is subscribed to every new issue.
        self::assertSame(['Zoe', 'Xavier', 'Yann', 'Bruno', 'Thomas', 'Walid', 'Alice', 'Claire', 'Nadia'], $names);
    }

    public function testSomeoneWithoutARoleIsNotOfferedWhateverTheyDid(): void
    {
        $julie = $this->fixtures->access->user('julie@agency.test', internal: true, admin: true);
        $issue = $this->fixtures->createIssue($julie);
        $this->comment($julie, $issue);

        self::assertNotContains('Julie', $this->assignees($this->fixtures->manager, $issue));
    }

    public function testAnIssueWithoutAnAuthorStartsWithWhoActedOnIt(): void
    {
        $zoe = $this->developer('zoe');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $issue = new Issue($this->fixtures->access->shop, $this->fixtures->bugs, DefinitionFactory::placeRow('new', $entityManager), 1, null, 'Imported', '');
        $entityManager->persist($issue);
        $entityManager->flush();
        $this->comment($zoe, $issue);

        self::assertSame('Zoe', $this->assignees($this->fixtures->manager, $issue)[0]);
    }

    public function testAPrivateCommentDoesNotMoveAnyoneUpForAnExternalViewer(): void
    {
        $zoe = $this->developer('zoe');
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $this->commands->dispatch(new AddComment((int) $zoe->getId(), $issue->getKey(), 'Internal note.', private: true));
        $this->commands->dispatch(new UnfollowIssue((int) $zoe->getId(), $issue->getKey()));

        self::assertSame(['Claire', 'Zoe'], \array_slice($this->assignees($this->fixtures->manager, $issue), 0, 2));
        $seenByClient = $this->assignees($this->fixtures->client, $issue);
        self::assertSame('Claire', $seenByClient[0]);
        self::assertSame('Zoe', $seenByClient[array_key_last($seenByClient)]);
    }

    private function developer(string $name): User
    {
        $user = $this->fixtures->access->user($name.'@agency.test', internal: true);
        $this->fixtures->access->grantOnProject($user, $this->fixtures->access->shop, 'developer');

        return $user;
    }

    private function comment(User $author, Issue $issue): void
    {
        $this->commands->dispatch(new AddComment((int) $author->getId(), $issue->getKey(), 'Looking into it.'));
    }

    private function follow(User $user, Issue $issue): void
    {
        $this->commands->dispatch(new FollowIssue((int) $user->getId(), $issue->getKey()));
    }

    /**
     * @return list<string> first names
     */
    private function assignees(User $viewer, Issue $issue): array
    {
        return array_map(static fn (User $user): string => $user->getFirstName(), self::queryBus()->ask(new ListAssignees($viewer, $issue)));
    }
}
