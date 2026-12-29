<?php

declare(strict_types=1);

namespace App\Tests\Twig\Components\Issue;

use App\Entity\Comment;
use App\Entity\Enum\ActivityKind;
use App\Entity\Issue;
use App\Entity\User;
use App\Message\Command\Forge\RecordCommits;
use App\Message\Command\Issue\MoveIssue;
use App\Message\Command\Issue\TickTask;
use App\Message\CommandBus;
use App\Tests\MessageHandler\Command\Forge\ForgeTestSupport;
use App\Tests\Scene\ShopScene;
use App\Twig\Components\Issue\Activity;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * MD-SPT-4 waits on "To test": the client accepts or refuses, a
 * refusal needs a comment from them.
 */
final class ActivityTest extends KernelTestCase
{
    use InteractsWithLiveComponents;

    private ShopScene $scene;
    private Issue $issue;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->scene = ShopScene::load(self::getContainer());
        $this->issue = $this->scene->issue('MD-SPT-4');
    }

    public function testItemsTickedInARowAreOneLineOfTheThread(): void
    {
        $this->issue->describe("- [ ] write the test\n- [ ] fix the export\n- [ ] by mistake");
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $commands = self::getContainer()->get(CommandBus::class);
        $before = $this->changes();
        foreach ([[1, 'write the test', true], [3, 'by mistake', true], [3, 'by mistake', false], [2, 'fix the export', true]] as [$line, $text, $done]) {
            $commands->dispatch(new TickTask((int) $this->scene->user('claire.martin@maison-dupont.test')->getId(), $this->issue->getKey(), $line, $text, $done));
        }

        $html = (string) $this->activity('nadia.benali@cairn.test')->render();
        self::assertStringContainsString('ticked 2 items:', $html);
        self::assertStringContainsString('write the test', $html);
        self::assertStringContainsString('fix the export', $html);
        self::assertStringNotContainsString('by mistake', $html);
        self::assertSame($before + 1, $this->changes(), 'the filter counts the lines it hides');
        self::assertStringNotContainsString('ticked', (string) $this->activity('claire.martin@maison-dupont.test')->render(), 'for internal users only');
    }

    private function changes(): int
    {
        $component = $this->activity('nadia.benali@cairn.test')->component();
        self::assertInstanceOf(Activity::class, $component);

        return $component->getActivityCounts()[ActivityKind::Changes->value];
    }

    public function testTheDecisionOffersTheActionsOfTheViewersRoleAboveTheCommentBox(): void
    {
        $client = (string) $this->activity('claire.martin@maison-dupont.test')->render();
        self::assertStringContainsString('What would you like to do?', $client);
        self::assertStringContainsString('data-live-action-param="apply" data-live-transition-param="accept"', $client);
        self::assertStringContainsString('data-live-action-param="apply" data-live-transition-param="refuse"', $client);
        self::assertStringContainsString('data-live-action-param="submit"', $client, 'the comment box, on its own');
        self::assertStringNotContainsString('Comment privately', $client);

        // The manager moves freely and takes no action; the developer has none from "To test".
        foreach (['thomas.girard@cairn.test', 'nadia.benali@cairn.test'] as $internal) {
            $render = (string) $this->activity($internal)->render();
            self::assertStringNotContainsString('data-live-action-param="apply"', $render, $internal);
            self::assertStringNotContainsString('What would you like to do?', $render, 'no action, no decision: the comment box alone');
            self::assertStringContainsString('data-live-action-param="submit"', $render);
        }

        $readOnly = (string) $this->activity('paul.roussel@maison-dupont.test')->render();
        self::assertStringNotContainsString('data-live-action-param="submit"', $readOnly);
        self::assertStringNotContainsString('Accept', $readOnly, 'the actions of others are nobody\'s business');
        self::assertStringContainsString('created the issue', $readOnly, 'the thread is shown to everyone');
    }

    public function testEachActionSaysWhatItDoes(): void
    {
        $claire = 'claire.martin@maison-dupont.test';

        $new = (string) $this->activityOn('MD-SPT-1', $claire)->render();
        self::assertStringNotContainsString('data-live-action-param="apply"', $new, 'qualifying is for internal users: Claire only comments');
        self::assertStringNotContainsString('Qualify', $new);

        self::assertStringContainsString('The fix is accepted', (string) $this->activity($claire)->render(), 'the description of the configuration');

        $done = (string) $this->activityOn('MD-SPT-5', $claire)->render();
        self::assertStringContainsString('data-live-transition-param="reopen"', $done);
    }

    public function testAnActionAppliesAtOnceAndKeepsTheCommentBeingWritten(): void
    {
        $component = $this->activity('claire.martin@maison-dupont.test');
        $component->set('body', 'Draft in progress');

        $component->call('apply', ['transition' => 'accept']);
        $render = $component->render();

        self::assertSame(200, $component->response()->getStatusCode(), 'no redirect');
        self::assertSame('to_release', $this->reloaded()->getPlace());
        self::assertStringContainsString('Draft in progress', (string) $render, 'the comment box is another matter');
        self::assertNull($component->getDispatchedBrowserEvent($render, 'editor:reset'));
        self::assertNotNull($component->getEmittedEvent($render, 'issue:changed'));
        self::assertSame(['message' => 'MD-SPT-4: "Accept" applied.'], $component->getDispatchedBrowserEvent($render, 'toast:show')['payload'] ?? null);
    }

    public function testWhoMovesFreelyIsRefusedAnAction(): void
    {
        $component = $this->activity('thomas.girard@cairn.test');

        $component->call('apply', ['transition' => 'refuse']);

        self::assertSame('to_test', $this->reloaded()->getPlace(), 'the action is the client\'s: the manager moves the issue from the step menu');
    }

    public function testARefusalAsksForItsCommentInTheDecision(): void
    {
        $component = $this->activity('claire.martin@maison-dupont.test');

        $component->call('apply', ['transition' => 'refuse']);
        $render = (string) $component->render();
        self::assertSame('to_test', $this->reloaded()->getPlace(), 'nothing applied yet');
        self::assertStringContainsString('a comment is required to refuse', $render, 'the prompt of the configuration');
        self::assertStringContainsString('data-live-action-param="confirm"', $render);
        self::assertStringNotContainsString('data-live-action-param="apply"', $render, 'one decision at a time');

        $component->call('confirm');
        self::assertSame('to_test', $this->reloaded()->getPlace(), 'still nothing without the comment');
        self::assertStringContainsString('role="alert"', (string) $component->render());

        $component->set('reason', 'Still empty in production.')->call('confirm');
        $render = $component->render();

        self::assertSame('in_progress', $this->reloaded()->getPlace());
        self::assertStringContainsString('applied &quot;Refuse&quot;', (string) $render);
        self::assertStringContainsString('Still empty in production.', (string) $render);
        $activity = $component->component();
        self::assertInstanceOf(Activity::class, $activity);
        self::assertNull($activity->awaiting);
        self::assertSame('', $activity->reason);
        self::assertSame(['message' => 'MD-SPT-4: "Refuse" applied.'], $component->getDispatchedBrowserEvent($render, 'toast:show')['payload'] ?? null);
    }

    public function testARefusalWrittenWhileTheIssueMovedIsKeptAndRefused(): void
    {
        $component = $this->activity('claire.martin@maison-dupont.test');
        $component->call('apply', ['transition' => 'refuse']);
        $thomas = $this->scene->user('thomas.girard@cairn.test');
        self::getContainer()->get(CommandBus::class)->dispatch(new MoveIssue((int) $thomas->getId(), 'MD-SPT-4', 'qualified'));

        $component->set('reason', 'Still empty in production.')->call('confirm');
        $render = (string) $component->render();

        self::assertStringContainsString('could not be applied', $render);
        self::assertStringContainsString('data-live-action-param="confirm"', $render, 'the decision stays open');
        $activity = $component->component();
        self::assertInstanceOf(Activity::class, $activity);
        self::assertSame('Still empty in production.', $activity->reason, 'what was written is not lost');
        self::assertSame('qualified', $this->reloaded()->getPlace());
    }

    public function testARefusalBeingWrittenIsGivenUp(): void
    {
        $component = $this->activity('claire.martin@maison-dupont.test');

        $component->call('apply', ['transition' => 'refuse'])->call('cancelDecision');

        self::assertStringContainsString('data-live-transition-param="accept"', (string) $component->render());
        self::assertSame('to_test', $this->reloaded()->getPlace());
    }

    public function testAnActionOfAnotherRoleIsRefused(): void
    {
        $component = $this->activity('nadia.benali@cairn.test');

        $component->call('apply', ['transition' => 'accept']);

        self::assertSame('to_test', $this->reloaded()->getPlace());
    }

    public function testAClientCommentIsPublicWhateverTheFlag(): void
    {
        $component = $this->activity('claire.martin@maison-dupont.test');

        $component->set('body', 'Thanks, I will look tomorrow.')->set('private', true)->call('submit');

        self::assertStringContainsString('Thanks, I will look tomorrow.', (string) $component->render());
        $comment = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Comment::class)->findOneBy(['issue' => $this->issue], ['id' => 'DESC']);
        self::assertSame('Thanks, I will look tomorrow.', $comment?->getBody());
        self::assertFalse($comment->isPrivate());
    }

    public function testACommentIsWrittenInMarkdownAndTheEditorIsToldToReset(): void
    {
        $component = $this->activity('claire.martin@maison-dupont.test');

        $component->set('body', 'Still **empty**, like #MD-SPT-2.')->call('submit');
        $render = $component->render();

        self::assertStringContainsString('Still <strong>empty</strong>, like <a class="issue-reference" href="/MD/SPT/issues/2"', (string) $render);
        self::assertNotNull($component->getDispatchedBrowserEvent($render, 'editor:reset'), 'the editor, outside the morph, empties itself');
    }

    public function testFilesSentWithACommentGoUnderIt(): void
    {
        $component = $this->activity('claire.martin@maison-dupont.test');

        $component->call('attach', [], ['files' => [FilesTest::file('quote.pdf'), FilesTest::file('draft.txt')]]);
        $activity = $component->component();
        self::assertInstanceOf(Activity::class, $activity);
        self::assertCount(2, $activity->pending);
        self::assertStringContainsString('draft.txt', (string) $component->render());

        $component->call('discard', ['uuid' => $activity->pending[1]]);
        $component->set('body', 'Here is the quote.')->call('submit');
        $render = (string) $component->render();

        $comment = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Comment::class)->findOneBy(['issue' => $this->issue], ['id' => 'DESC']);
        self::assertSame('Here is the quote.', $comment?->getBody());
        $activity = $component->component();
        self::assertInstanceOf(Activity::class, $activity);
        self::assertSame([], $activity->pending, 'the composer starts afresh');
        self::assertStringContainsString('quote.pdf', $render);
        self::assertStringNotContainsString('draft.txt', $render, 'a discarded file stays out');
    }

    public function testAnEmptyCommentIsRefused(): void
    {
        $component = $this->activity('nadia.benali@cairn.test');

        $component->set('body', '   ')->call('submit');

        self::assertStringContainsString('The comment is empty.', (string) $component->render());
    }

    public function testTheCommentBeingWrittenSurvivesAChangeMadeElsewhere(): void
    {
        $component = $this->activity('thomas.girard@cairn.test');
        $component->set('body', 'Draft in progress');

        $component->emit('issue:changed');

        self::assertStringContainsString('Draft in progress', (string) $component->render());
    }

    public function testTheFilesOfACommentAreRemovedByWhoMayEditIt(): void
    {
        $claire = $this->activity('claire.martin@maison-dupont.test');
        $claire->call('attach', [], ['files' => [FilesTest::file('quote.pdf')]]);
        $activity = $claire->component();
        self::assertInstanceOf(Activity::class, $activity);
        $remove = \sprintf('data-live-action-param="removeAttachment" data-live-uuid-param="%s"', $activity->pending[0]);
        $claire->set('body', 'Here is the quote.')->call('submit');
        self::assertStringContainsString($remove, (string) $claire->render());

        $render = (string) $this->activity('nadia.benali@cairn.test')->render();
        self::assertStringContainsString('quote.pdf', $render);
        self::assertStringNotContainsString($remove, $render, 'Nadia did not write that comment');
        self::assertStringContainsString($remove, (string) $this->activity('thomas.girard@cairn.test')->render(), 'comment.edit');
    }

    public function testACommentIsRewrittenInPlaceWithoutLosingTheDraft(): void
    {
        $component = $this->activity('claire.martin@maison-dupont.test');
        $id = $this->postedComment($component, 'Thanks, it is blocking.');
        $component->set('body', 'Draft in progress');
        self::assertStringContainsString(\sprintf('data-live-action-param="editComment" data-live-id-param="%d"', $id), (string) $component->render());

        $component->call('editComment', ['id' => $id]);
        $activity = $component->component();
        self::assertInstanceOf(Activity::class, $activity);
        self::assertSame($id, $activity->editingCommentId);
        $component->call('attach', [], ['files' => [FilesTest::file('details.pdf')]]);
        $component->set('commentBody', 'Thanks, **really** blocking.')->call('saveComment');
        $render = (string) $component->render();
        $activity = $component->component();
        self::assertInstanceOf(Activity::class, $activity);
        self::assertNull($activity->error);

        self::assertSame('Thanks, **really** blocking.', $this->reloadedComment($id)?->getBody());
        self::assertStringContainsString('edited on', $render, 'the comment says by itself that it was rewritten');
        self::assertStringNotContainsString('edited their comment', $render, 'what it said before is for internal users, its author included');
        $internal = (string) $this->activity('thomas.girard@cairn.test')->render();
        self::assertStringContainsString('edited their comment', $internal);
        self::assertStringContainsString('Thanks, it is blocking.', $internal, 'who read both versions');
        self::assertStringContainsString('details.pdf', $render, 'a file sent while rewriting goes with the comment');
        self::assertStringContainsString('Draft in progress', $render, 'the composer keeps its draft');
        $activity = $component->component();
        self::assertInstanceOf(Activity::class, $activity);
        self::assertNull($activity->editingCommentId);
        self::assertSame([], $activity->editPending);
    }

    public function testACommentIsDeletedAfterConfirmationAndItsTextStaysInTheThread(): void
    {
        $component = $this->activity('claire.martin@maison-dupont.test');
        $body = 'To delete, sent by mistake.';
        $id = $this->postedComment($component, $body);

        $component->call('confirmDelete', ['id' => $id]);
        self::assertStringContainsString('Delete this comment?', (string) $component->render());

        $component->call('deleteComment');
        $render = $component->render();

        self::assertNull($this->reloadedComment($id));
        self::assertStringContainsString('deleted their comment', (string) $render);
        self::assertStringNotContainsString($body, (string) $render, 'an external user reads that it is gone, not what it said');
        self::assertStringContainsString($body, (string) $this->activity('thomas.girard@cairn.test')->render(), 'the deleted text is still readable by internal users');
        self::assertNotNull($component->getEmittedEvent($render, 'issue:changed'));
    }

    public function testAPrivateCommentIsShownToExternalUsersThenHiddenAgainFromADialog(): void
    {
        $body = 'To estimate before committing to a date.';
        $comment = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Comment::class)->findOneBy(['issue' => $this->issue, 'body' => $body]) ?? self::fail('no private comment');
        $id = (int) $comment->getId();
        $button = \sprintf('data-live-action-param="confirmVisibility" data-live-id-param="%d"', $id);
        self::assertStringNotContainsString($body, (string) $this->activity('claire.martin@maison-dupont.test')->render());
        self::assertStringNotContainsString($button, (string) $this->activity('nadia.benali@cairn.test')->render(), 'Nadia did not write it');

        $component = $this->activity('thomas.girard@cairn.test');
        self::assertStringContainsString($button, (string) $component->render());
        self::assertStringNotContainsString('role="dialog"', (string) $component->render());
        $component->call('confirmVisibility', ['id' => $id]);
        $dialog = (string) $component->render();
        self::assertStringContainsString('role="dialog" aria-modal="true" aria-label="Show to external users"', $dialog, 'asked in a dialog');
        self::assertStringContainsString('data-live-action-param="changeVisibility" data-live-private-param="false"', $dialog, 'its button carries the way it says');
        self::assertStringContainsString('Show this comment to external users?', $dialog);

        $component->call('changeVisibility', ['private' => false]);
        $render = $component->render();

        self::assertFalse($this->reloadedComment($id)?->isPrivate());
        self::assertStringNotContainsString('role="dialog"', (string) $render);
        self::assertStringContainsString('showed their comment to external users', (string) $render);
        self::assertNotNull($component->getEmittedEvent($render, 'issue:changed'));

        $claire = (string) $this->activity('claire.martin@maison-dupont.test')->render();
        self::assertStringContainsString($body, $claire);
        self::assertStringNotContainsString('showed their comment', $claire, 'that it was private is for internal users');
        self::assertStringNotContainsString('confirmVisibility', $claire);

        // and back: the same button, the same dialog, the other way
        $component->call('confirmVisibility', ['id' => $id]);
        $dialog = (string) $component->render();
        self::assertStringContainsString('aria-label="Hide from external users"', $dialog);
        self::assertStringContainsString('keep the email they received', $dialog, 'what hiding does not take back is said first');
        $component->call('cancelVisibility');
        self::assertStringNotContainsString('role="dialog"', (string) $component->render());
        self::assertFalse($this->reloadedComment($id)?->isPrivate(), 'giving up changes nothing');

        // asked twice, as from a dialog left open in another tab: the way it said, never back
        $component->call('confirmVisibility', ['id' => $id]);
        $component->call('changeVisibility', ['private' => true]);
        $component->call('confirmVisibility', ['id' => $id]);
        $component->call('changeVisibility', ['private' => true]);

        self::assertTrue($this->reloadedComment($id)->isPrivate());
        self::assertStringContainsString('hid their comment from external users', (string) $component->render());
        self::assertStringNotContainsString($body, (string) $this->activity('claire.martin@maison-dupont.test')->render());
    }

    public function testTheCommentOfAnExternalUserOffersNoVisibilityToChange(): void
    {
        $comment = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Comment::class)->findOneBy(['issue' => $this->issue, 'body' => 'Thanks, it is blocking our teams.']) ?? self::fail('no comment of the client');
        $id = (int) $comment->getId();

        $component = $this->activity('julie.admin@cairn.test');
        self::assertStringNotContainsString(\sprintf('data-live-action-param="confirmVisibility" data-live-id-param="%d"', $id), (string) $component->render(), 'its author would not read their own words');
        $component->call('confirmVisibility', ['id' => $id]);
        self::assertStringNotContainsString('role="dialog"', (string) $component->render());
    }

    public function testEditingControlsFollowTheRightOnTheComment(): void
    {
        $comments = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Comment::class);
        $nadiaComment = $comments->findOneBy(['issue' => $this->issue, 'author' => $this->scene->user('nadia.benali@cairn.test')]) ?? self::fail('no comment of Nadia');
        $claireComment = $comments->findOneBy(['issue' => $this->issue, 'author' => $this->scene->user('claire.martin@maison-dupont.test')]) ?? self::fail('no comment of Claire');

        $component = $this->activity('nadia.benali@cairn.test');
        $developer = (string) $component->render();
        $activity = $component->component();
        self::assertInstanceOf(Activity::class, $activity);
        self::assertSame([(int) $nadiaComment->getId()], $activity->getEditableComments(), 'Nadia edits her own comment only');
        self::assertStringContainsString(\sprintf('data-live-action-param="editComment" data-live-id-param="%d"', $nadiaComment->getId()), $developer, 'her own');
        self::assertStringNotContainsString(\sprintf('data-live-id-param="%d"', $claireComment->getId()), $developer, 'not hers');

        $paul = (string) $this->activity('paul.roussel@maison-dupont.test')->render();
        self::assertStringNotContainsString('data-live-action-param="editComment"', $paul);
        self::assertStringNotContainsString('data-live-action-param="confirmDelete"', $paul);
    }

    public function testEachCommentHasItsOwnAddressThatItsDateLinksTo(): void
    {
        $comment = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Comment::class)
            ->findOneBy(['issue' => $this->issue, 'author' => $this->scene->user('claire.martin@maison-dupont.test')]) ?? self::fail('no comment of Claire');
        $anchor = 'comment-'.$comment->getId();

        // Paul only reads the issue: the address is for whoever sees the comment, not for who may edit it.
        $render = (string) $this->activity('paul.roussel@maison-dupont.test')->render();

        self::assertStringContainsString(\sprintf('id="%s"', $anchor), $render);
        self::assertStringContainsString(\sprintf('<a href="#%s"', $anchor), $render, 'the date is the link');
        self::assertStringContainsString(\sprintf('data-controller="clipboard" data-clipboard-text-value="#%s"', $anchor), $render, 'and its link is copied in one click');
    }

    public function testWhoReadsChoosesWhatToReadForEveryIssueButTheCommentsStay(): void
    {
        $manager = 'thomas.girard@cairn.test';
        $repository = (new ForgeTestSupport(self::getContainer()->get(EntityManagerInterface::class)))->link($this->issue->getProject());
        self::getContainer()->get(CommandBus::class)->dispatch(new RecordCommits((int) $repository->getId(), $this->issue->getKey(), 'main', 'https://gitlab.test/maison-dupont/shop/-/tree/main', [ForgeTestSupport::commit('a1b2c3d4e5f6')]));
        $component = $this->activity($manager);
        $this->postedComment($component, 'A comment of the manager.');
        $render = (string) $component->render();
        self::assertStringContainsString('created the issue', $render);
        self::assertStringContainsString('a1b2c3d4', $render);
        self::assertStringContainsString('A comment of the manager.', $render);
        self::assertStringContainsString('data-live-kind-param="code"', $render);
        self::assertStringContainsString('data-live-kind-param="changes"', $render);
        self::assertStringNotContainsString('data-live-kind-param="comments"', $render, 'comments are the thread, not a filter');
        self::assertStringNotContainsString('Nothing to show', $render, 'no filter is active');

        $component->call('toggleActivity', ['kind' => 'code']);
        $render = (string) $component->render();
        self::assertStringNotContainsString('a1b2c3d4', $render, 'the commits are hidden');
        self::assertStringContainsString('created the issue', $render);
        self::assertSame([ActivityKind::Code], $this->hiddenBy($manager));

        $component->call('toggleActivity', ['kind' => 'changes']);
        $render = (string) $component->render();
        self::assertStringNotContainsString('created the issue', $render);
        self::assertStringContainsString('A comment of the manager.', $render, 'the comments stay');
        self::assertStringContainsString('data-live-action-param="submit"', $render, 'and so does the comment box');

        // The choice follows the person to the other issues, and a kind can be shown again.
        $other = (string) $this->activityOn('MD-SPT-3', $manager)->render();
        self::assertStringNotContainsString('created the issue', $other);
        $component->call('toggleActivity', ['kind' => 'code'])->call('toggleActivity', ['kind' => 'changes']);
        self::assertSame([], $this->hiddenBy($manager));
        self::assertStringContainsString('a1b2c3d4', (string) $component->render());
    }

    public function testTheCommentOfAnActionStaysWhenTheChangesAreHidden(): void
    {
        $component = $this->activity('claire.martin@maison-dupont.test');
        $component->call('apply', ['transition' => 'refuse'])->set('reason', 'Still empty in production.')->call('confirm');

        $component->call('toggleActivity', ['kind' => 'changes']);
        $render = (string) $component->render();
        self::assertStringNotContainsString('applied &quot;Refuse&quot;', $render);
        self::assertStringContainsString('Still empty in production.', $render);
    }

    public function testAnExternalUserIsNotOfferedTheGitActivity(): void
    {
        $claire = 'claire.martin@maison-dupont.test';
        $component = $this->activity($claire);
        $render = (string) $component->render();
        self::assertStringContainsString('data-live-kind-param="changes"', $render);
        self::assertStringNotContainsString('data-live-kind-param="code"', $render);

        $component->call('toggleActivity', ['kind' => 'code']);
        self::assertSame([], $this->hiddenBy($claire));
    }

    public function testAnUnknownKindChangesNothing(): void
    {
        $component = $this->activity('thomas.girard@cairn.test');
        $component->call('toggleActivity', ['kind' => 'bogus'])->call('toggleActivity', ['kind' => 'comments']);
        self::assertSame([], $this->hiddenBy('thomas.girard@cairn.test'));
    }

    public function testAKindThatNoLongerExistsKeptOnAnAccountIsIgnored(): void
    {
        $manager = 'thomas.girard@cairn.test';
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement('UPDATE app_user SET hidden_activity = :kinds WHERE id = :id', ['kinds' => '["comments","code"]', 'id' => $this->scene->user($manager)->getId()]);

        self::assertSame([ActivityKind::Code], $this->hiddenBy($manager));
        self::assertStringContainsString('created the issue', (string) $this->activity($manager)->render());
    }

    /**
     * @return list<ActivityKind>
     */
    private function hiddenBy(string $email): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->find(User::class, $this->scene->user($email)->getId())?->getHiddenActivity() ?? self::fail('user vanished');
    }

    /** Posts a comment from the composer and returns its id. */
    private function postedComment(TestLiveComponent $component, string $body): int
    {
        $component->set('body', $body)->call('submit');
        $comment = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Comment::class)->findOneBy(['issue' => $this->issue], ['id' => 'DESC']);
        self::assertSame($body, $comment?->getBody());

        return (int) $comment->getId();
    }

    /** The comment as the database has it; a removed one is already out of the identity map. */
    private function reloadedComment(int $id): ?Comment
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $comment = $entityManager->find(Comment::class, $id);
        if (null !== $comment) {
            $entityManager->refresh($comment);
        }

        return $comment;
    }

    private function activity(string $email): TestLiveComponent
    {
        return $this->createLiveComponent('Issue:Activity', ['issue' => $this->issue])->actingAs($this->scene->user($email));
    }

    private function activityOn(string $key, string $email): TestLiveComponent
    {
        return $this->createLiveComponent('Issue:Activity', ['issue' => $this->scene->issue($key)])->actingAs($this->scene->user($email));
    }

    private function reloaded(): Issue
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->find(Issue::class, $this->issue->getId()) ?? self::fail('issue vanished');
    }
}
