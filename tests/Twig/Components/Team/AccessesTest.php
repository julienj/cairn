<?php

declare(strict_types=1);

namespace App\Tests\Twig\Components\Team;

use App\Entity\Team;
use App\Message\Command\Team\AddTeamMember;
use App\Message\Command\Team\CreateTeam;
use App\Message\Command\Team\GrantTeamAccess;
use App\Message\CommandBus;
use App\Repository\TeamAccessRepository;
use App\Tests\Scene\ShopScene;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * In the scene: Julie administers, Thomas manages Maison Dupont (the
 * shop, the intranet), Marc develops on the intranet only, Claire is the
 * client, Sophie is Travelia's.
 */
final class AccessesTest extends KernelTestCase
{
    use InteractsWithLiveComponents;

    private ShopScene $scene;
    private Team $hosting;
    private Team $accounting;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->scene = ShopScene::load(self::getContainer());
        $this->hosting = $this->team('Hosting', true, 'marc.petit@cairn.test');
        $this->accounting = $this->team('Accounting', false, 'sophie.bernard@travelia.test');
    }

    public function testTheAccessesOfATeamAreListedAndOneIsAddedOnAProject(): void
    {
        $this->grant($this->hosting, workspaceId: $this->scene->dupont->getId(), role: 'developer');
        $component = $this->createLiveComponent('Team:Accesses', ['team' => $this->hosting])->actingAs($this->scene->user('julie.admin@cairn.test'));
        self::assertStringContainsString('The whole Maison Dupont workspace', (string) $component->render());

        $render = (string) $component->call('chooseTarget', ['target' => 'project-'.$this->scene->shop->getId()])->render();
        self::assertStringContainsString('MD-SPT · Online shop</span>', $render, 'the picker shows the choice');
        $component->set('newRole', 'project_manager')->call('grant');

        self::assertCount(2, self::getContainer()->get(TeamAccessRepository::class)->findOfTeam($this->hosting));
        self::assertStringContainsString('Choose the team or where to grant access, and the role.', (string) $component->call('grant')->render());

        $accesses = self::getContainer()->get(TeamAccessRepository::class);
        $onShop = $accesses->findOne($this->hosting, $this->scene->shop);
        self::assertNotNull($onShop);
        $id = (int) $onShop->getId();
        $component->set('roles.'.$id, 'developer')->call('changeRole', ['access' => $id]);
        self::assertStringContainsString('role="alert"', (string) $component->render(), 'what would not widen the role of the workspace is refused in place');

        $component->call('confirmRevoke', ['access' => $id]);
        self::assertStringContainsString('Revoke this access?', (string) $component->render());
        $component->call('revoke');
        self::assertCount(1, $accesses->findOfTeam($this->hosting));
    }

    public function testAnExternalTeamIsOfferedNoInternalRole(): void
    {
        $render = (string) $this->createLiveComponent('Team:Accesses', ['team' => $this->accounting])->actingAs($this->scene->user('julie.admin@cairn.test'))->render();
        $offered = explode('data-model="newRole"', $render)[1];
        self::assertStringContainsString('<option value="client"', $offered);
        self::assertStringNotContainsString('<option value="developer"', $offered);
    }

    public function testOnlyTheAdministrationDrawsIt(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->createLiveComponent('Team:Accesses', ['team' => $this->hosting])->actingAs($this->scene->user('thomas.girard@cairn.test'))->render();
    }

    private function team(string $name, bool $internal, string ...$members): Team
    {
        $commands = self::getContainer()->get(CommandBus::class);
        $team = $commands->dispatch(new CreateTeam($name, $internal));
        self::assertInstanceOf(Team::class, $team);
        foreach ($members as $email) {
            $commands->dispatch(new AddTeamMember((int) $team->getId(), (int) $this->scene->user($email)->getId()));
        }

        return $team;
    }

    private function grant(Team $team, string $role, ?int $workspaceId = null, ?int $projectId = null): void
    {
        self::getContainer()->get(CommandBus::class)->dispatch(new GrantTeamAccess((int) $team->getId(), $workspaceId, $projectId, $role));
    }
}
