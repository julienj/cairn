<?php

declare(strict_types=1);

namespace App\Tests\Twig\Components\Access;

use App\Entity\Team;
use App\Entity\User;
use App\Message\Command\Membership\GrantMembership;
use App\Message\Command\Membership\RevokeMembership;
use App\Message\Command\Team\AddTeamMember;
use App\Message\Command\Team\CreateTeam;
use App\Message\Command\Team\GrantTeamAccess;
use App\Message\Command\User\CreateUser;
use App\Message\Command\User\UpdateUser;
use App\Message\CommandBus;
use App\Repository\MembershipRepository;
use App\Repository\TeamAccessRepository;
use App\Security\Referents;
use App\Tests\Scene\ShopScene;
use App\Twig\Components\Access\OfProject;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The Access page of a project. In the scene: Thomas manages Maison
 * Dupont, Claire is its client, Paul reads it; Nadia and Léa develop on
 * the shop only, Sophie is Travelia's client.
 */
final class ProjectTest extends KernelTestCase
{
    use InteractsWithLiveComponents;
    use MailerAssertionsTrait;

    private ShopScene $scene;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->scene = ShopScene::load(self::getContainer());
    }

    public function testTheManagerOfAProjectWidensAnInheritedRoleOnIt(): void
    {
        $paul = $this->user('paul.roussel@maison-dupont.test');
        $component = $this->onProject('thomas.girard@cairn.test');
        $render = (string) $component->render();
        self::assertStringContainsString('Paul Roussel', $render, 'inherited from Maison Dupont');
        self::assertStringContainsString('Nadia Benali', $render, 'held on the shop');

        $render = (string) $component->set('search', 'Paul.Roussel@maison-dupont.test')->call('choose', ['user' => $paul->getId()])->render();
        $offered = explode('data-model="newRole"', $render)[1];
        self::assertStringContainsString('<option value="client"', $offered);
        self::assertStringNotContainsString('<option value="client_readonly"', $offered, 'what he inherits widens nothing');

        $component->set('newRole', 'client')->call('grant');

        $membership = self::getContainer()->get(MembershipRepository::class)->findOneBy(['user' => $paul, 'project' => $this->scene->shop]);
        self::assertSame('client', $membership?->getRole());
        $render = (string) $component->render();
        self::assertStringContainsString('inherits &quot;Client (read-only)&quot;', $render);
        self::assertStringContainsString(\sprintf('data-user="%d"', $paul->getId()), self::section($render, 'client'), 'he stands under the role he has here now');
        self::assertSame(1, substr_count($render, \sprintf('data-user="%d"', $paul->getId())), 'once');
    }

    public function testAProjectIsLaidOutByRoleAndARoleChangedMovesItsHolder(): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        $nadia = $this->user('nadia.benali@cairn.test');
        $claire = $this->user('claire.martin@maison-dupont.test');
        $hosting = $commands->dispatch(new CreateTeam('Hosting', true));
        \assert($hosting instanceof Team);
        $commands->dispatch(new GrantTeamAccess((int) $hosting->getId(), $this->scene->dupont->getId(), null, 'developer'));
        $component = $this->onProject('thomas.girard@cairn.test');

        $render = (string) $component->render();
        $developers = self::section($render, 'developer');
        self::assertStringContainsString(\sprintf('data-user="%d"', $nadia->getId()), $developers, 'whoever holds the role, given on the project');
        self::assertStringContainsString(\sprintf('data-team="%d"', $hosting->getId()), $developers, 'or inherited, a team among the people');
        self::assertMatchesRegularExpression('/>\s*Workspace\s*</', $developers, 'each row says which way its role came');
        self::assertMatchesRegularExpression('/>\s*Project\s*</', $developers);
        $clients = self::section($render, 'client');
        self::assertStringContainsString(\sprintf('data-user="%d"', $claire->getId()), $clients);
        self::assertStringNotContainsString('data-live-action-param="setRole"', $clients, 'an external account that holds the broadest role it may is offered no other');

        // a role given on the project is changed by its menu: its holder moves to the section of the new one
        $render = (string) $component->call('setRole', ['user' => $nadia->getId(), 'role' => 'project_manager'])->render();
        self::assertStringContainsString(\sprintf('data-user="%d"', $nadia->getId()), self::section($render, 'project_manager'));
        self::assertStringNotContainsString(\sprintf('data-user="%d"', $nadia->getId()), self::section($render, 'developer'));

        // a role that comes from the workspace is widened, for a team as for a person
        $render = (string) $component->call('setTeamRole', ['team' => $hosting->getId(), 'role' => 'project_manager'])->render();
        $managers = self::section($render, 'project_manager');
        self::assertStringContainsString(\sprintf('data-team="%d"', $hosting->getId()), $managers);
        self::assertStringContainsString('inherits &quot;Developer&quot;', $managers);
        $access = self::getContainer()->get(TeamAccessRepository::class)->findOne($hosting, $this->scene->shop);
        self::assertNotNull($access);

        // and what the project gave is taken back, after a confirmation: the team is back under what it inherits
        $render = (string) $component->call('confirmRevokeTeam', ['access' => $access->getId()])->render();
        self::assertStringContainsString('role="alertdialog"', $render);
        $render = (string) $component->call('revokeTeam')->render();
        self::assertStringContainsString(\sprintf('data-team="%d"', $hosting->getId()), self::section($render, 'developer'));
        self::assertNull(self::getContainer()->get(TeamAccessRepository::class)->findOne($hosting, $this->scene->shop));
    }

    public function testUnderTheListOfAProjectWhatIsTypedFindsTheAccountsAndSaysWhatEachMayBeGiven(): void
    {
        self::getContainer()->get(CommandBus::class)->dispatch(new UpdateUser((int) $this->user('marc.petit@cairn.test')->getId(), active: false));
        $component = $this->onProject('thomas.girard@cairn.test');
        self::assertStringNotContainsString('role="dialog"', (string) $component->render(), 'the field stands under the list, no dialog');

        self::assertStringNotContainsString('role="option"', (string) $component->set('search', 'a')->render(), 'nothing until two characters');

        $render = (string) $component->set('search', 'nadia')->render();
        self::assertStringContainsString('Already has a role here', $render);
        self::assertStringNotContainsString('data-live-action-param="choose"', $render, 'and she cannot be chosen');
        $render = (string) $component->call('choose', ['user' => $this->user('nadia.benali@cairn.test')->getId()])->render();
        self::assertStringNotContainsString('data-live-action-param="unchoose"', $render, 'whatever the request says');

        $render = (string) $component->set('search', 'Maison Dupont')->render();
        self::assertStringContainsString('role="option"', $render, 'found by the company');
        self::assertStringContainsString('No broader role to give', $render, 'an external account that holds the broadest role an external may');

        $render = (string) $component->set('search', 'petit')->render();
        self::assertStringContainsString('Deactivated account', $render, 'a deactivated account shows, so that nobody invites it again');
        self::assertStringNotContainsString('data-live-action-param="choose"', $render);

        $render = (string) $component->set('search', 'nobody is called that')->render();
        self::assertStringContainsString('No account and no team match', $render);
        self::assertStringContainsString('Invite someone', $render, 'which says where someone without an account goes');

        $render = (string) $component->set('search', 'bern')->render();
        self::assertStringContainsString('Sophie Bernard', $render);
        self::assertStringContainsString('Travelia', $render);
        self::assertStringNotContainsString('<option value="client"', explode('data-model="newRole"', $render)[1], 'no role before someone is chosen');

        $render = (string) $component->call('choose', ['user' => $this->user('sophie.bernard@travelia.test')->getId()])->render();
        self::assertStringNotContainsString('role="option"', $render, 'the search gives way to who was chosen');
        self::assertStringContainsString('data-live-action-param="unchoose"', $render);
        $offered = explode('data-model="newRole"', $render)[1];
        self::assertStringNotContainsString('<option value="developer"', $offered, 'external');

        $render = (string) $component->call('unchoose')->render();
        self::assertStringContainsString('value="bern"', $render, 'back to the search as it was');

        $component->call('choose', ['user' => $this->user('sophie.bernard@travelia.test')->getId()])->set('newRole', 'client')->call('grant');
        self::assertSame('client', self::getContainer()->get(MembershipRepository::class)->findOneBy(['user' => $this->user('sophie.bernard@travelia.test'), 'project' => $this->scene->shop])?->getRole());

        $render = (string) $component->render();
        self::assertStringContainsString('Sophie Bernard', $render, 'the list shows her');
        self::assertStringNotContainsString('data-live-action-param="unchoose"', $render, 'and the field is empty again');
        self::assertStringNotContainsString('value="bern"', $render);
    }

    public function testUnderTheListOfAProjectATeamIsFoundAndGivenARoleLikeAPerson(): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        $hosting = $commands->dispatch(new CreateTeam('Hosting', true));
        $partners = $commands->dispatch(new CreateTeam('Hosting partners', false));
        \assert($hosting instanceof Team && $partners instanceof Team);
        $commands->dispatch(new GrantTeamAccess((int) $hosting->getId(), $this->scene->dupont->getId(), null, 'developer'));
        $component = $this->onProject('thomas.girard@cairn.test');

        $render = (string) $component->set('search', 'host')->render();
        self::assertSame(2, substr_count($render, 'data-live-action-param="chooseTeam"'), 'the teams stand after the accounts, in the same list');

        $render = (string) $component->call('chooseTeam', ['team' => $partners->getId()])->render();
        self::assertStringNotContainsString('<option value="developer"', explode('data-model="newRole"', $render)[1], 'an external team takes no internal role');

        $render = (string) $component->call('unchoose')->call('chooseTeam', ['team' => $hosting->getId()])->render();
        $offered = explode('data-model="newRole"', $render)[1];
        self::assertStringContainsString('<option value="project_manager"', $offered);
        self::assertStringNotContainsString('<option value="developer"', $offered, 'what the team holds on the workspace widens nothing');

        $component->set('newRole', 'project_manager')->call('grant');
        self::assertSame('project_manager', self::getContainer()->get(TeamAccessRepository::class)->findOne($hosting, $this->scene->shop)?->getRole());

        $render = (string) $component->set('search', 'host')->render();
        self::assertSame(1, substr_count($render, 'data-live-action-param="chooseTeam"'), 'a team that holds a role on the project is chosen no more');
        self::assertStringContainsString('Already has a role here', $render, 'and shows with the reason, as an account does');
    }

    public function testUnderTheListTheSearchShowsAFewAccountsAndSaysHowManyMoreMatch(): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        foreach (range(1, 8) as $number) {
            $commands->dispatch(new CreateUser(\sprintf('agent%d@natura.test', $number), 'Agent', \sprintf('Number %d', $number)));
        }
        $component = $this->onProject('thomas.girard@cairn.test');

        $render = (string) $component->set('search', 'natura')->render();
        self::assertSame(OfProject::SUGGESTIONS, substr_count($render, 'data-live-action-param="choose"'));
        self::assertStringContainsString('2 more accounts match', $render);

        $render = (string) $component->set('search', 'agent8@natura.test')->render();
        self::assertSame(1, substr_count($render, 'data-live-action-param="choose"'));
        self::assertStringNotContainsString('more account', $render);
    }

    public function testWhoWasInvitedFromTheDialogShowsAndIsInvitedAgain(): void
    {
        $component = $this->onProject('thomas.girard@cairn.test');
        self::assertStringNotContainsString('role="dialog"', (string) $component->render(), 'inviting is the dialog beside the list');

        $commands = self::getContainer()->get(CommandBus::class);
        $remi = $commands->dispatch(new CreateUser('remi.colin@natura.test', 'Rémi', 'Colin'));
        self::assertInstanceOf(User::class, $remi);
        $commands->dispatch(new GrantMembership((int) $remi->getId(), null, $this->scene->shop->getId(), 'client'));

        // the dialog says it is done: the list is read again
        $render = (string) $component->emit('access:changed')->render();
        self::assertStringContainsString('Rémi Colin', $render);
        self::assertStringContainsString('Invited', $render, 'waiting for his password');
        self::assertStringContainsString('data-live-action-param="resend"', $render);

        $component->call('resend', ['user' => $remi->getId()]);
        $rendered = $component->render();
        self::assertStringNotContainsString('role="alert"', (string) $rendered);
        self::assertNotNull($component->getDispatchedBrowserEvent($rendered, 'toast:show'), 'invited again');
        self::assertEmailCount(1);
    }

    public function testARoleIsChangedOnlyForWhoHasARowOnThePage(): void
    {
        $memberships = self::getContainer()->get(MembershipRepository::class);
        $sophie = $this->user('sophie.bernard@travelia.test');
        $nadia = $this->user('nadia.benali@cairn.test');
        $component = $this->onProject('thomas.girard@cairn.test');

        // whatever the request says: she has no role here, the field under the list is where she is added
        $component->call('setRole', ['user' => $sophie->getId(), 'role' => 'client']);
        self::assertNull($memberships->findOneBy(['user' => $sophie, 'project' => $this->scene->shop]));

        self::getContainer()->get(CommandBus::class)->dispatch(new UpdateUser((int) $nadia->getId(), active: false));
        $component->call('setRole', ['user' => $nadia->getId(), 'role' => 'project_manager']);
        self::assertSame('developer', $memberships->findOneBy(['user' => $nadia, 'project' => $this->scene->shop])?->getRole(), 'nor is a deactivated account given another role');
    }

    public function testATeamTheWorkspaceGivesAsMuchSinceStandsUnderThatRole(): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        $hosting = $commands->dispatch(new CreateTeam('Hosting', true));
        \assert($hosting instanceof Team);
        $commands->dispatch(new GrantTeamAccess((int) $hosting->getId(), null, $this->scene->shop->getId(), 'developer'));
        $commands->dispatch(new GrantTeamAccess((int) $hosting->getId(), $this->scene->dupont->getId(), null, 'project_manager'));
        $access = self::getContainer()->get(TeamAccessRepository::class)->findOne($hosting, $this->scene->shop);
        self::assertNotNull($access);

        $render = (string) $this->onProject('thomas.girard@cairn.test')->render();
        $managers = self::section($render, 'project_manager');
        self::assertStringContainsString(\sprintf('data-team="%d"', $hosting->getId()), $managers, 'under the role its members have here');
        self::assertStringNotContainsString(\sprintf('data-team="%d"', $hosting->getId()), self::section($render, 'developer'));
        self::assertStringContainsString('&quot;Developer&quot; given here, without effect', $managers, 'what the project gave is said, as for a person');
        self::assertMatchesRegularExpression(\sprintf('/confirmRevokeTeam"[^>]*data-live-access-param="%d"/', $access->getId()), $managers, 'and may be taken back');
    }

    public function testWhoGivesUpTheirOwnAccessIsDrawnUnderWhatIsLeftAtOnce(): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        $lea = $this->user('lea.fontaine@cairn.test');
        $commands->dispatch(new GrantMembership((int) $lea->getId(), $this->scene->dupont->getId(), null, 'developer'));
        $commands->dispatch(new GrantMembership((int) $lea->getId(), null, $this->scene->shop->getId(), 'project_manager'));
        $own = self::getContainer()->get(MembershipRepository::class)->findOneBy(['user' => $lea, 'project' => $this->scene->shop]);
        self::assertNotNull($own);
        $component = $this->onProject('lea.fontaine@cairn.test');
        self::assertStringContainsString(\sprintf('data-user="%d"', $lea->getId()), self::section((string) $component->render(), 'project_manager'));

        // the answer to the action itself: her next request is refused, she manages the members no more
        $component->call('confirmRevoke', ['access' => $own->getId()]);
        $render = (string) $component->call('revoke')->response()->getContent();
        self::assertStringContainsString(\sprintf('data-user="%d"', $lea->getId()), self::section($render, 'developer'), 'her role is read again after the command (AccessControlResetter), not remembered from before it');
        self::assertStringNotContainsString(\sprintf('data-user="%d"', $lea->getId()), self::section($render, 'project_manager'));
    }

    public function testTheComponentIsDrawnForWhoManagesTheAccesses(): void
    {
        // Nadia develops on the shop: she neither reads its accesses nor searches the accounts through them.
        try {
            $this->onProject('nadia.benali@cairn.test')->render();
            self::fail('A developer does not draw the accesses of the project.');
        } catch (AccessDeniedException) {
        }
        // A right taken back since the page was drawn stops the component it holds.
        $component = $this->onProject('thomas.girard@cairn.test');
        $thomas = self::getContainer()->get(MembershipRepository::class)->findOneBy(['user' => $this->user('thomas.girard@cairn.test'), 'workspace' => $this->scene->dupont]);
        self::assertNotNull($thomas);
        self::getContainer()->get(CommandBus::class)->dispatch(new RevokeMembership((int) $thomas->getId()));
        $this->expectException(AccessDeniedException::class);
        $component->set('search', 'bern')->render();
    }

    public function testOnAProjectTheManagerNamesTheReferentOfARole(): void
    {
        $memberships = self::getContainer()->get(MembershipRepository::class);
        $nadia = $memberships->findOneBy(['user' => $this->user('nadia.benali@cairn.test'), 'project' => $this->scene->shop]);
        $lea = $memberships->findOneBy(['user' => $this->user('lea.fontaine@cairn.test'), 'project' => $this->scene->shop]);
        self::assertNotNull($nadia);
        self::assertNotNull($lea);
        $component = $this->onProject('thomas.girard@cairn.test');
        $developers = static fn (string $render): string => explode('</li>', explode('data-role="developer"', $render)[1])[0];
        self::assertStringContainsString('No referent', $developers((string) $component->render()), 'nobody is a referent by default');
        self::assertStringNotContainsString('>Referent<', (string) $component->render());

        $referents = self::getContainer()->get(Referents::class);
        [$nadiaId, $leaId] = [(int) $nadia->getId(), (int) $lea->getId()];

        $render = (string) $component->call('setReferent', ['membership' => $nadiaId, 'referent' => 1])->render();
        self::assertSame('nadia.benali@cairn.test', $referents->of($this->scene->shop, 'developer')?->getEmail());
        self::assertMatchesRegularExpression('/Referent<\/span>\s*<span[^>]*>Nadia Benali/', $developers($render), 'the head of the role names her');
        self::assertStringContainsString('Referent', explode('</li>', explode(\sprintf('data-user="%d"', $nadia->getUser()->getId()), $render)[1])[0], 'her row says so too');
        self::assertStringContainsString('No longer the referent', $render, 'and takes it back');

        $component->call('setReferent', ['membership' => $leaId, 'referent' => 1]);
        self::assertSame('lea.fontaine@cairn.test', $referents->of($this->scene->shop, 'developer')?->getEmail(), 'one referent per role');

        $component->call('setReferent', ['membership' => $leaId, 'referent' => 0]);
        self::assertNull($referents->of($this->scene->shop, 'developer'));
    }

    public function testAProjectNamesSomeoneWhoHoldsTheRoleThroughTheWorkspace(): void
    {
        $claire = self::getContainer()->get(MembershipRepository::class)->findOneBy(['user' => $this->user('claire.martin@maison-dupont.test'), 'workspace' => $this->scene->dupont]);
        self::assertNotNull($claire);
        $component = $this->onProject('thomas.girard@cairn.test');
        $clients = static fn (string $render): string => explode('</li>', explode('data-role="client"', $render)[1])[0];

        $row = $clients((string) $component->render());
        self::assertStringContainsString('No referent', $row);
        self::assertStringContainsString(\sprintf('data-live-membership-param="%d"', $claire->getId()), $row, 'whoever holds the role through the workspace is offered, without a trip to the workspace');

        $row = $clients((string) $component->call('setReferent', ['membership' => (int) $claire->getId(), 'referent' => 1])->render());
        self::assertMatchesRegularExpression('/Referent<\/span>\s*<span[^>]*>Claire Martin/', $row, 'the head of the role names her');
        self::assertSame('claire.martin@maison-dupont.test', self::getContainer()->get(Referents::class)->of($this->scene->shop, 'client')?->getEmail());
        self::assertNull(self::getContainer()->get(Referents::class)->of($this->scene->intranet, 'client'), 'on this project only');
    }

    public function testADirectRoleTheWorkspaceOutgrewIsNotOfferedAsReferent(): void
    {
        $nadia = $this->user('nadia.benali@cairn.test');
        $developers = static fn (string $render): string => explode('</li>', explode('data-role="developer"', $render)[1])[0];
        self::assertStringContainsString('Nadia Benali', $developers((string) $this->onProject('thomas.girard@cairn.test')->render()));

        // she develops on the shop, then manages the whole workspace: on the shop she is a manager now
        self::getContainer()->get(CommandBus::class)->dispatch(new GrantMembership((int) $nadia->getId(), $this->scene->dupont->getId(), null, 'project_manager'));

        self::assertStringNotContainsString('Nadia Benali', $developers((string) $this->onProject('thomas.girard@cairn.test')->render()));
    }

    public function testWhoATeamGivesABroaderRoleIsNotOfferedAsReferentOfTheirOwn(): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        $nadia = self::getContainer()->get(MembershipRepository::class)->findOneBy(['user' => $this->user('nadia.benali@cairn.test'), 'project' => $this->scene->shop]);
        self::assertNotNull($nadia);
        $leads = $commands->dispatch(new CreateTeam('Leads', true));
        \assert($leads instanceof Team);
        $commands->dispatch(new AddTeamMember((int) $leads->getId(), (int) $nadia->getUser()->getId()));
        $commands->dispatch(new GrantTeamAccess((int) $leads->getId(), null, $this->scene->shop->getId(), 'project_manager'));

        $render = (string) $this->onProject('thomas.girard@cairn.test')->render();
        self::assertStringNotContainsString(\sprintf('data-live-membership-param="%d"', $nadia->getId()), self::section($render, 'developer'), 'on the shop she manages, through her team: she answers for the developers no more');
        $managers = self::section($render, 'project_manager');
        self::assertStringContainsString(\sprintf('data-user="%d"', $nadia->getUser()->getId()), $managers, 'she stands under the role she has there');
        self::assertStringContainsString('through the team Leads', $managers, 'with where it came from');
        self::assertStringContainsString('&quot;Developer&quot; given here, without effect', $managers, 'and what the project gave her, which may be taken back');
        self::assertMatchesRegularExpression(\sprintf('/confirmRevoke"[^>]*data-live-access-param="%d"/', $nadia->getId()), $managers);
    }

    public function testWhatTheProjectGaveIsStillChangedWhenATeamGivesMore(): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        $memberships = self::getContainer()->get(MembershipRepository::class);
        $nadia = $this->user('nadia.benali@cairn.test');
        $leads = $commands->dispatch(new CreateTeam('Leads', true));
        \assert($leads instanceof Team);
        $commands->dispatch(new AddTeamMember((int) $leads->getId(), (int) $nadia->getId()));
        $commands->dispatch(new GrantTeamAccess((int) $leads->getId(), null, $this->scene->shop->getId(), 'project_manager'));
        $component = $this->onProject('thomas.girard@cairn.test');

        $row = explode('</li>', explode(\sprintf('data-user="%d"', $nadia->getId()), (string) $component->render())[1])[0];
        self::assertMatchesRegularExpression('/aria-pressed|text-brand[^>]*data-live-action-param="setRole" data-live-role-param="developer"/', $row, 'her own access is the one ticked, under the role her team gives');
        self::assertStringContainsString('data-live-role-param="project_manager"', $row, 'and another may be given her');

        $render = (string) $component->call('setRole', ['user' => $nadia->getId(), 'role' => 'project_manager'])->render();
        self::assertSame('project_manager', $memberships->findOneBy(['user' => $nadia, 'project' => $this->scene->shop])?->getRole());
        self::assertStringNotContainsString('through the team Leads', self::section($render, 'project_manager'), 'she holds it by herself now');
    }

    public function testWhoInheritsTheirAccessIsNotInvitedAgainFromTheProject(): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        $remi = $commands->dispatch(new CreateUser('remi.colin@natura.test', 'Rémi', 'Colin'));
        self::assertInstanceOf(User::class, $remi);
        $commands->dispatch(new GrantMembership((int) $remi->getId(), $this->scene->dupont->getId(), null, 'client'));

        $render = (string) $this->onProject('thomas.girard@cairn.test')->render();
        $row = explode('</li>', explode(\sprintf('data-user="%d"', $remi->getId()), $render)[1] ?? '')[0];
        self::assertStringContainsString('Rémi Colin', $row);
        self::assertStringContainsString('Invited', $row, 'waiting for his password');
        self::assertStringNotContainsString('data-live-action-param="resend"', $row, 'the project invites its own members only (InviteUser)');
    }

    /**
     * What the page draws under one role, from its head to the next one.
     */
    private static function section(string $render, string $role): string
    {
        $parts = explode(\sprintf('data-role="%s"', $role), $render);
        self::assertCount(2, $parts, \sprintf('The page has one section for the role "%s".', $role));

        return explode('data-role="', $parts[1])[0];
    }

    private function onProject(string $viewer): TestLiveComponent
    {
        return $this->createLiveComponent('Access:Project', ['project' => $this->scene->shop])->actingAs($this->user($viewer));
    }

    private function user(string $email): User
    {
        return $this->scene->user($email);
    }
}
