<?php

declare(strict_types=1);

namespace App\Tests\Twig\Components\Membership;

use App\Entity\User;
use App\Repository\MembershipRepository;
use App\Tests\Scene\ShopScene;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The accesses of a user, on their page of the administration. In the
 * scene: Nadia develops on the shop only.
 */
final class GrantsTest extends KernelTestCase
{
    use InteractsWithLiveComponents;
    use MailerAssertionsTrait;

    private ShopScene $scene;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->scene = ShopScene::load(self::getContainer());
    }

    public function testAUserGetsARoleOnAProjectThenItIsChangedAndRevoked(): void
    {
        $nadia = $this->user('nadia.benali@cairn.test');
        $component = $this->createLiveComponent('Membership:Grants', ['user' => $nadia])->actingAs($this->user('julie.admin@cairn.test'));
        self::assertStringContainsString('MD-SPT', (string) $component->render());

        $render = (string) $component->call('chooseTarget', ['target' => 'project-'.$this->scene->intranet->getId()])->render();
        self::assertStringContainsString('MD-INT · Intranet</span>', $render, 'the picker shows the choice');
        $component->set('newRole', 'developer')->call('grant');

        $memberships = self::getContainer()->get(MembershipRepository::class);
        self::assertCount(2, $memberships->findByUser($nadia));
        $onIntranet = $memberships->findOneBy(['user' => $nadia, 'project' => $this->scene->intranet]);
        self::assertNotNull($onIntranet);
        $id = (int) $onIntranet->getId();

        $component->set('roles.'.$id, 'project_manager')->call('changeRole', ['membership' => $id]);
        self::assertSame('project_manager', $memberships->find($id)?->getRole());

        $component->call('confirmRevoke', ['access' => $id]);
        self::assertStringContainsString('Revoke this access?', (string) $component->render());
        $component->call('revoke');
        self::assertCount(1, $memberships->findByUser($nadia));
    }

    public function testOnlyTheAdministrationDrawsIt(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->createLiveComponent('Membership:Grants', ['user' => $this->user('nadia.benali@cairn.test')])->actingAs($this->user('thomas.girard@cairn.test'))->render();
    }

    private function user(string $email): User
    {
        return $this->scene->user($email);
    }
}
