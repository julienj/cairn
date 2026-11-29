<?php

declare(strict_types=1);

namespace App\Tests\Twig\Components\Access;

use App\Entity\Team;
use App\Entity\User;
use App\Message\Command\Team\AddTeamMember;
use App\Message\Command\Team\CreateTeam;
use App\Message\Command\Team\GrantTeamAccess;
use App\Message\CommandBus;
use App\Repository\MembershipRepository;
use App\Repository\TeamAccessRepository;
use App\Tests\Scene\ShopScene;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The Access page of a workspace, in the administration. In the scene:
 * Thomas manages Maison Dupont, Claire is its client, Paul reads it;
 * Sophie is Travelia's client, Marc develops elsewhere.
 */
final class WorkspaceTest extends KernelTestCase
{
    use InteractsWithLiveComponents;

    private ShopScene $scene;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->scene = ShopScene::load(self::getContainer());
    }

    public function testAWorkspaceIsLaidOutByRoleAndSomeoneIsAddedFromTheField(): void
    {
        $component = $this->onWorkspace();
        $render = (string) $component->render();
        self::assertStringContainsString('Thomas Girard', self::section($render, 'project_manager'));
        self::assertStringContainsString('Claire Martin', self::section($render, 'client'));
        self::assertStringNotContainsString('Referent', $render, 'a referent is named project by project');

        $sophie = $this->user('sophie.bernard@travelia.test');
        $render = (string) $component->set('search', 'bern')->render();
        self::assertStringContainsString('Travelia', $render, 'found with her company');
        $render = (string) $component->call('choose', ['user' => $sophie->getId()])->render();
        $offered = explode('data-model="newRole"', $render)[1];
        self::assertStringContainsString('<option value="client"', $offered);
        self::assertStringNotContainsString('<option value="developer"', $offered, 'no internal role offered to an external user');

        $component->set('newRole', 'client')->call('grant');

        $rendered = $component->render();
        self::assertNotNull($component->getDispatchedBrowserEvent($rendered, 'toast:show'));
        $render = (string) $rendered;
        self::assertSame('client', $this->roleOf($sophie));
        self::assertStringContainsString(\sprintf('data-user="%d"', $sophie->getId()), self::section($render, 'client'));

        $render = (string) $component->set('search', 'bern')->render();
        self::assertStringContainsString('Already has a role here', $render, 'she shows, and is added no more');
    }

    public function testARefusalIsShownInPlace(): void
    {
        $component = $this->onWorkspace();
        $sophie = $this->user('sophie.bernard@travelia.test');

        $component->set('search', 'bern')->call('choose', ['user' => $sophie->getId()])->set('newRole', 'developer')->call('grant');

        self::assertStringContainsString('is for internal users only', (string) $component->render(), 'whatever the request says');
        self::assertNull($this->roleOf($sophie));
    }

    public function testARoleIsChangedFromItsMenuThenRevokedAfterAConfirmation(): void
    {
        $paul = $this->user('paul.roussel@maison-dupont.test');
        $membership = self::getContainer()->get(MembershipRepository::class)->findByUser($paul)[0];
        $component = $this->onWorkspace();

        $render = (string) $component->call('setRole', ['user' => $paul->getId(), 'role' => 'client'])->render();
        self::assertSame('client', $this->roleOf($paul));
        self::assertStringContainsString(\sprintf('data-user="%d"', $paul->getId()), self::section($render, 'client'), 'he moves under his new role');

        $component->call('confirmRevoke', ['access' => $membership->getId()]);
        self::assertStringContainsString('Revoke this access?', (string) $component->render());
        $component->call('revoke');

        self::assertNull($this->roleOf($paul));
    }

    public function testATeamIsGivenARoleAmongThePeopleThenItIsChangedAndRevoked(): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        $marc = $this->user('marc.petit@cairn.test');
        $hosting = $commands->dispatch(new CreateTeam('Hosting', true));
        $accounting = $commands->dispatch(new CreateTeam('Accounting', false));
        \assert($hosting instanceof Team && $accounting instanceof Team);
        $commands->dispatch(new AddTeamMember((int) $hosting->getId(), (int) $marc->getId()));
        $component = $this->onWorkspace();

        $render = (string) $component->set('search', 'acc')->call('chooseTeam', ['team' => $accounting->getId()])->render();
        self::assertStringNotContainsString('<option value="developer"', explode('data-model="newRole"', $render)[1], 'an external team is offered no internal role');
        $render = (string) $component->set('newRole', 'developer')->call('grant')->render();
        self::assertStringContainsString('is for internal teams only', $render, 'whatever the request says');

        $component->call('unchoose')->set('search', 'host')->call('chooseTeam', ['team' => $hosting->getId()])->set('newRole', 'developer')->call('grant');
        $accesses = self::getContainer()->get(TeamAccessRepository::class);
        $access = $accesses->findOne($hosting, $this->scene->dupont);
        self::assertSame('developer', $access?->getRole());
        $render = (string) $component->render();
        $developers = self::section($render, 'developer');
        self::assertStringContainsString(\sprintf('data-team="%d"', $hosting->getId()), $developers, 'a team stands among the people, under its role');
        self::assertStringContainsString('Marc Petit', $developers, 'its row names its members');

        $render = (string) $component->call('setTeamRole', ['team' => $hosting->getId(), 'role' => 'project_manager'])->render();
        self::assertStringContainsString(\sprintf('data-team="%d"', $hosting->getId()), self::section($render, 'project_manager'));

        $component->call('confirmRevokeTeam', ['access' => $access->getId()]);
        self::assertStringContainsString('Revoke this access?', (string) $component->render());
        $component->call('revokeTeam');
        self::assertNull($accesses->findOne($hosting, $this->scene->dupont));
    }

    public function testAnAccessIsStillChangedWhenATeamGivesMore(): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        $paul = $this->user('paul.roussel@maison-dupont.test');
        $clients = $commands->dispatch(new CreateTeam('Buyers', false));
        \assert($clients instanceof Team);
        $commands->dispatch(new AddTeamMember((int) $clients->getId(), (int) $paul->getId()));
        $commands->dispatch(new GrantTeamAccess((int) $clients->getId(), $this->scene->dupont->getId(), null, 'client'));

        $render = (string) $this->onWorkspace()->render();
        $row = explode('</li>', explode(\sprintf('data-user="%d"', $paul->getId()), self::section($render, 'client'))[1] ?? '')[0];
        self::assertStringContainsString('through the team Buyers', $row, 'he stands under the role his team gives');
        self::assertStringContainsString('data-live-action-param="setRole" data-live-role-param="client"', $row, 'and his own access may still be changed there');
    }

    public function testOnlyTheAdministrationDrawsIt(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->createLiveComponent('Access:Workspace', ['workspace' => $this->scene->dupont])->actingAs($this->user('thomas.girard@cairn.test'))->render();
    }

    /**
     * What the page draws under one role, from its head to the next one.
     */
    private static function section(string $render, string $role): string
    {
        $parts = explode(\sprintf('data-role="%s"', $role), $render);

        return isset($parts[1]) ? explode('data-role="', $parts[1])[0] : '';
    }

    private function onWorkspace(): TestLiveComponent
    {
        return $this->createLiveComponent('Access:Workspace', ['workspace' => $this->scene->dupont])->actingAs($this->user('julie.admin@cairn.test'));
    }

    private function user(string $email): User
    {
        return $this->scene->user($email);
    }

    private function roleOf(User $user): ?string
    {
        foreach (self::getContainer()->get(MembershipRepository::class)->findByUser($user) as $membership) {
            if ('MD' === $membership->getWorkspace()?->getKey()) {
                return $membership->getRole();
            }
        }

        return null;
    }
}
