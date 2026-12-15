<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Command\Issue;

use App\Attachment\AttachmentStorage;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Enum\JournalEntryType;
use App\Entity\Issue;
use App\Entity\JournalEntry;
use App\Entity\User;
use App\Message\Command\Attachment\UploadAttachment;
use App\Message\Command\Config\RevokePermission;
use App\Message\Command\Issue\AddComment;
use App\Message\Command\Issue\ApplyTransition;
use App\Message\Command\Issue\DeleteComment;
use App\Message\Command\Issue\EditComment;
use App\Message\CommandBus;
use App\Repository\AttachmentRepository;
use App\Security\AccessControl;
use App\Security\Permission;
use App\Tests\KernelHelpers;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * EditComment and DeleteComment: the comment's author, or a project
 * manager (comment.edit in the test configuration). The developer who
 * wrote nothing is the refused case.
 */
final class CommentEditHandlersTest extends KernelTestCase
{
    use KernelHelpers;

    private CommandBus $commands;
    private EntityManagerInterface $entityManager;
    private IssueFixtures $fixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        self::applyConfiguration();
        $this->commands = self::commandBus();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->fixtures = new IssueFixtures($this->entityManager, $this->commands);
    }

    public function testTheAuthorRewritesTheirCommentAndBothVersionsAreJournaled(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $client = $this->fixtures->client;
        $comment = $this->comment($client, $issue, 'Thanks, it is blocking.');
        $file = $this->upload($client, 'quote.pdf');

        $this->commands->dispatch(new EditComment((int) $client->getId(), (int) $comment->getId(), '  Thanks, it is blocking our teams.  ', [$file->getUuid()->toRfc4122()]));

        self::assertSame('Thanks, it is blocking our teams.', $comment->getBody());
        self::assertNotNull($comment->getEditedAt());
        self::assertSame($comment, $file->getComment(), 'a file sent while rewriting goes with the comment');
        $entry = $this->lastEntry($issue);
        self::assertSame(JournalEntryType::CommentEdited, $entry->getType());
        self::assertSame(['from' => 'Thanks, it is blocking.', 'to' => 'Thanks, it is blocking our teams.', 'author' => $client->getFullName(), 'author_id' => $client->getId()], $entry->getData());
        self::assertNull($entry->getComment(), 'not linked, or the comment would move to the entry');
        self::assertTrue($entry->isPrivate(), 'what a comment said before is for internal users, whatever the comment is');

        $this->commands->dispatch(new EditComment((int) $client->getId(), (int) $comment->getId(), 'Thanks, it is blocking our teams.'));
        self::assertSame($entry, $this->lastEntry($issue), 'the same text journals nothing');
    }

    public function testAManagerRewritesOthersCommentsAndADeveloperDoesNot(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $comment = $this->comment($this->fixtures->client, $issue, 'Thanks.');

        $this->commands->dispatch(new EditComment((int) $this->fixtures->manager->getId(), (int) $comment->getId(), 'Thanks (corrected).'));
        self::assertSame('Thanks (corrected).', $comment->getBody());

        $this->expectException(AccessDeniedException::class);
        $this->commands->dispatch(new EditComment((int) $this->fixtures->developer->getId(), (int) $comment->getId(), 'Not mine.'));
    }

    public function testAPrivateCommentEditIsJournaledPrivately(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $developer = $this->fixtures->developer;
        $comment = $this->comment($developer, $issue, 'Estimate: 2 days.', private: true);

        $this->commands->dispatch(new EditComment((int) $developer->getId(), (int) $comment->getId(), 'Estimate: 3 days.'));

        self::assertTrue($this->lastEntry($issue)->isPrivate());
    }

    public function testAPrivateCommentIsShownToExternalUsersWithItsFiles(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $developer = $this->fixtures->developer;
        $file = $this->upload($developer, 'trace.log');
        $comment = $this->comment($developer, $issue, 'Fixed in the next release.', private: true, attachments: [$file->getUuid()->toRfc4122()]);
        $access = self::getContainer()->get(AccessControl::class);
        self::assertFalse($access->canSeeComment($this->fixtures->client, $comment));

        $this->commands->dispatch(new EditComment((int) $developer->getId(), (int) $comment->getId(), 'Fixed in the next release.', private: false));

        self::assertFalse($comment->isPrivate());
        self::assertNull($comment->getEditedAt(), 'the text did not change');
        self::assertTrue($access->canSeeComment($this->fixtures->client, $comment));
        self::assertTrue($access->canSeeAttachment($this->fixtures->client, $file), 'its files follow it');
        $entry = $this->lastEntry($issue);
        self::assertSame(JournalEntryType::CommentVisibility, $entry->getType());
        self::assertSame(['to' => 'public', 'author' => $developer->getFullName(), 'author_id' => $developer->getId()], $entry->getData());
        self::assertTrue($entry->isPrivate(), 'external users read the comment, not that it was private');
    }

    public function testTheEntryOfAnActionFollowsItsCommentShownToExternalUsers(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $developer = $this->fixtures->developer;
        $this->commands->dispatch(new ApplyTransition((int) $developer->getId(), $issue->getKey(), 'start', 'Reproduced on staging.', commentPrivate: true));
        $comment = $this->entityManager->getRepository(Comment::class)->findOneBy(['issue' => $issue]) ?? self::fail('no comment');
        $transition = $this->entityManager->getRepository(JournalEntry::class)->findOneBy(['issue' => $issue, 'type' => JournalEntryType::Transitioned]) ?? self::fail('no transition entry');
        self::assertTrue($transition->isPrivate());

        $this->commands->dispatch(new EditComment((int) $developer->getId(), (int) $comment->getId(), 'Reproduced on staging.', private: false));

        self::assertFalse($transition->isPrivate());
    }

    public function testATextRewrittenWhileShownStaysPrivateInTheJournal(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $developer = $this->fixtures->developer;
        $comment = $this->comment($developer, $issue, 'The client forgot to pay.', private: true);

        $this->commands->dispatch(new EditComment((int) $developer->getId(), (int) $comment->getId(), 'Fixed.', private: false));

        $edited = $this->entityManager->getRepository(JournalEntry::class)->findOneBy(['issue' => $issue, 'type' => JournalEntryType::CommentEdited]) ?? self::fail('no edit entry');
        self::assertSame('The client forgot to pay.', $edited->getData()['from']);
        self::assertTrue($edited->isPrivate(), 'the former text was not for external users');
        self::assertFalse($comment->isPrivate());
    }

    public function testACommentIsHiddenFromExternalUsersWithItsFilesAndTheEntryOfItsAction(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $developer = $this->fixtures->developer;
        $client = $this->fixtures->client;
        $file = $this->upload($developer, 'trace.log');
        $this->commands->dispatch(new ApplyTransition((int) $developer->getId(), $issue->getKey(), 'start', 'Reproduced on staging.'));
        $moved = $this->entityManager->getRepository(Comment::class)->findOneBy(['issue' => $issue]) ?? self::fail('no comment');
        $transition = $this->entityManager->getRepository(JournalEntry::class)->findOneBy(['issue' => $issue, 'type' => JournalEntryType::Transitioned]) ?? self::fail('no transition entry');
        $comment = $this->comment($developer, $issue, 'Said too much, with a typo.', attachments: [$file->getUuid()->toRfc4122()]);
        $this->commands->dispatch(new EditComment((int) $developer->getId(), (int) $comment->getId(), 'Said too much.'));
        $access = self::getContainer()->get(AccessControl::class);
        self::assertTrue($access->canSeeComment($client, $comment));

        $this->commands->dispatch(new EditComment((int) $developer->getId(), (int) $comment->getId(), 'Said too much.', private: true));
        $this->commands->dispatch(new EditComment((int) $developer->getId(), (int) $moved->getId(), 'Reproduced on staging.', private: true));

        self::assertTrue($comment->isPrivate());
        self::assertFalse($access->canSeeComment($client, $comment));
        self::assertFalse($access->canSeeAttachment($client, $file), 'its files follow it');
        self::assertTrue($transition->isPrivate(), 'and so does the entry of the action it came with');
        self::assertSame([], $this->entityManager->getRepository(JournalEntry::class)->findBy(['issue' => $issue, 'private' => false, 'type' => [JournalEntryType::CommentEdited, JournalEntryType::CommentVisibility]]), 'nothing of it is left in the sight of external users, its rewriting included');
        $entry = $this->lastEntry($issue);
        self::assertSame(JournalEntryType::CommentVisibility, $entry->getType());
        self::assertSame('private', $entry->getData()['to']);
        self::assertTrue($entry->isPrivate());
    }

    public function testChangingTheVisibilityAloneRewritesNothingWhateverBlanksTheTextKeeps(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $developer = $this->fixtures->developer;
        // An import keeps a text as its archive wrote it, the line that ends it included.
        $comment = Comment::imported($issue, $developer, "Noted on the old tracker.\n", true, $issue->getCreatedAt());
        $this->entityManager->persist($comment);
        $this->entityManager->flush();

        $this->commands->dispatch(new EditComment((int) $developer->getId(), (int) $comment->getId(), $comment->getBody(), private: false));

        self::assertFalse($comment->isPrivate());
        self::assertNull($comment->getEditedAt(), 'shown, not rewritten');
        self::assertSame("Noted on the old tracker.\n", $comment->getBody());
        self::assertNull($this->entityManager->getRepository(JournalEntry::class)->findOneBy(['issue' => $issue, 'type' => JournalEntryType::CommentEdited]));
    }

    public function testACommentOfAnExternalUserIsNeverHidden(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $comment = $this->comment($this->fixtures->client, $issue, 'Thanks.');
        $access = self::getContainer()->get(AccessControl::class);
        self::assertTrue($access->canEditComment($this->fixtures->manager, $comment), 'a manager edits the comments of others');
        self::assertFalse($access->canChangeCommentVisibility($this->fixtures->manager, $comment), 'its author would not read their own words');

        $this->expectException(AccessDeniedException::class);
        $this->commands->dispatch(new EditComment((int) $this->fixtures->manager->getId(), (int) $comment->getId(), 'Thanks.', private: true));
    }

    #[DataProvider('bothWays')]
    public function testChangingTheVisibilityOfACommentTakesTheRightToMakeItPrivate(bool $private): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $developer = $this->fixtures->developer;
        $comment = $this->comment($developer, $issue, 'Mine.', private: !$private);
        $access = self::getContainer()->get(AccessControl::class);
        self::assertTrue($access->canChangeCommentVisibility($developer, $comment), 'their own comment, and the right');

        $this->commands->dispatch(new EditComment((int) $developer->getId(), (int) $comment->getId(), 'Mine.', private: !$private));
        self::assertSame(!$private, $comment->isPrivate(), 'already so: nothing to ask, nothing done');

        $this->commands->dispatch(new RevokePermission('developer', Permission::CommentSetPrivate));
        self::assertTrue($access->canEditComment($developer, $comment), 'still theirs to rewrite');
        self::assertFalse($access->canChangeCommentVisibility($developer, $comment));

        try {
            $this->commands->dispatch(new EditComment((int) $developer->getId(), (int) $comment->getId(), 'Mine.', private: $private));
            self::fail('The visibility changed without the right.');
        } catch (AccessDeniedException) {
            self::assertSame(!$private, $comment->isPrivate());
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function bothWays(): iterable
    {
        yield 'hidden' => [true];
        yield 'shown' => [false];
    }

    public function testDeletingKeepsTheTextInTheJournalAndRemovesTheFiles(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $developer = $this->fixtures->developer;
        $file = $this->upload($developer, 'trace.log');
        $comment = $this->comment($developer, $issue, 'See the trace.', private: true, attachments: [$file->getUuid()->toRfc4122()]);
        $commentId = (int) $comment->getId();
        $path = self::getContainer()->get(AttachmentStorage::class)->path($file);
        $uuid = $file->getUuid();

        $this->commands->dispatch(new DeleteComment((int) $this->fixtures->manager->getId(), $commentId));
        $this->entityManager->flush();

        self::assertNull($this->entityManager->find(Comment::class, $commentId));
        self::assertNull(self::getContainer()->get(AttachmentRepository::class)->findOneByUuid($uuid));
        self::assertFileDoesNotExist($path);
        $entry = $this->lastEntry($issue);
        self::assertSame(JournalEntryType::CommentDeleted, $entry->getType());
        self::assertSame('See the trace.', $entry->getData()['body']);
        self::assertSame($developer->getFullName(), $entry->getData()['author']);
        self::assertTrue($entry->isPrivate(), 'the comment was private');
    }

    public function testDeletingTheCommentOfAnActionKeepsTheActionsEntry(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $developer = $this->fixtures->developer;
        $this->commands->dispatch(new ApplyTransition((int) $developer->getId(), $issue->getKey(), 'start', 'Reproduced on staging.'));
        $comment = $this->entityManager->getRepository(Comment::class)->findOneBy(['issue' => $issue]) ?? self::fail('no comment');
        $transition = $this->entityManager->getRepository(JournalEntry::class)->findOneBy(['issue' => $issue, 'type' => JournalEntryType::Transitioned]) ?? self::fail('no transition entry');
        self::assertSame($comment, $transition->getComment());

        $this->commands->dispatch(new DeleteComment((int) $developer->getId(), (int) $comment->getId()));
        $this->entityManager->flush();

        self::assertNull($transition->getComment(), 'the entry stays, unlinked');
        self::assertSame('in_progress', $issue->getPlace());
    }

    public function testOnlyTheAuthorOrAManagerDeletes(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $comment = $this->comment($this->fixtures->client, $issue, 'Thanks.');

        $this->expectException(AccessDeniedException::class);
        $this->commands->dispatch(new DeleteComment((int) $this->fixtures->developer->getId(), (int) $comment->getId()));
    }

    /**
     * @param list<string> $attachments
     */
    private function comment(User $author, Issue $issue, string $body, bool $private = false, array $attachments = []): Comment
    {
        $comment = $this->commands->dispatch(new AddComment((int) $author->getId(), $issue->getKey(), $body, $private, $attachments));
        self::assertInstanceOf(Comment::class, $comment);

        return $comment;
    }

    private function upload(User $actor, string $name): Attachment
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'cairn');
        file_put_contents($path, 'content of '.$name);
        $attachment = $this->commands->dispatch(new UploadAttachment((int) $actor->getId(), (int) $this->fixtures->bugs->getProject()->getId(), new UploadedFile($path, $name, null, null, true)));
        self::assertInstanceOf(Attachment::class, $attachment);

        return $attachment;
    }

    private function lastEntry(Issue $issue): JournalEntry
    {
        return $this->entityManager->getRepository(JournalEntry::class)->findOneBy(['issue' => $issue], ['id' => 'DESC']) ?? self::fail('no journal entry');
    }
}
