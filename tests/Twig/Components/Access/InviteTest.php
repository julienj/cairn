<?php

declare(strict_types=1);

namespace App\Tests\Twig\Components\Access;

use App\Entity\User;
use App\Repository\MembershipRepository;
use App\Repository\UserRepository;
use App\Tests\Scene\ShopScene;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The dialog of the Access page of a project that invites whoever has no
 * account. In the scene: Thomas manages Maison Dupont, Nadia develops on
 * the shop only.
 */
final class InviteTest extends KernelTestCase
{
    use InteractsWithLiveComponents;
    use MailerAssertionsTrait;

    private ShopScene $scene;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->scene = ShopScene::load(self::getContainer());
    }

    public function testWhoeverHasNoAccountIsInvitedWithAnExternalAccountAndARole(): void
    {
        $component = $this->dialog('thomas.girard@cairn.test');
        self::assertStringNotContainsString('role="dialog"', (string) $component->render(), 'closed until asked');

        $render = (string) $component->call('open')->set('email', 'remi.colin@natura.test')->render();
        self::assertStringContainsString('role="dialog"', $render);
        self::assertStringContainsString('value="Remi"', $render, 'the first name read from the address');
        self::assertStringContainsString('Maison Dupont', explode('data-controller="combobox"', $render)[1], 'the companies known are suggested');
        $offered = explode('id="invite-role"', $render)[1];
        self::assertStringContainsString('<option value="client"', $offered);
        self::assertStringNotContainsString('<option value="developer"', $offered, 'a new account is external');

        $component->set('firstName', 'Rémi')->set('lastName', 'Colin')->set('company', 'Natura')->set('newRole', 'client')->call('invite');

        $remi = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'remi.colin@natura.test']);
        self::assertNotNull($remi);
        self::assertFalse($remi->isInternal());
        self::assertFalse($remi->hasPassword());
        self::assertSame('Natura', $remi->getCompany());
        self::assertSame('client', self::getContainer()->get(MembershipRepository::class)->findOneBy(['user' => $remi, 'project' => $this->scene->shop])?->getRole());
        self::assertEmailCount(1);

        $rendered = $component->render();
        self::assertNotNull($component->getDispatchedBrowserEvent($rendered, 'toast:show'));
        self::assertStringNotContainsString('role="dialog"', (string) $rendered, 'the dialog closes once the invitation left');
        self::assertStringContainsString('access:changed', (string) $rendered, 'and tells the list beside it');
    }

    public function testAnInvitationNeedsAnAddressNoAccountUsesAndAName(): void
    {
        $component = $this->dialog('thomas.girard@cairn.test')->call('open');

        $component->set('email', 'paul@')->set('firstName', 'Paul')->set('lastName', 'Durand')->set('newRole', 'client')->call('invite');
        self::assertStringContainsString('valid email address', (string) $component->render(), 'what CreateUser would refuse is no new account');

        $component->set('email', 'nadia.benali@cairn.test')->call('invite');
        self::assertStringContainsString('An account already uses this address', (string) $component->render(), 'whoever has an account is added under the list');
        self::assertEmailCount(0);

        $component->set('email', 'remi@natura.test')->set('firstName', '')->set('lastName', '')->set('newRole', 'client')->call('invite');
        self::assertStringContainsString('first name and a last name', (string) $component->render());
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'remi@natura.test']));
        self::assertEmailCount(0);

        // A role refused once the account is created leaves the account, which is then added under the list like any other.
        $component->set('email', 'remi.colin@natura.test')->set('firstName', 'Rémi')->set('lastName', 'Colin')->set('newRole', 'developer')->call('invite');
        self::assertStringContainsString('role="alert"', (string) $component->render(), 'an external account takes no internal role');
        self::assertNotNull(self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'remi.colin@natura.test']));
        self::assertEmailCount(0);
        self::assertStringContainsString('An account already uses this address', (string) $component->call('invite')->render(), 'and the dialog says where he is added now');
    }

    public function testTheDialogOpensAndClosesEmptied(): void
    {
        $component = $this->dialog('thomas.girard@cairn.test');

        $render = (string) $component->call('open')->set('email', 'jean-marc.du-pont@natura.test')->render();
        self::assertStringContainsString('value="Jean-Marc"', $render, 'the first name read from the address');
        self::assertStringContainsString('value="Du-Pont"', $render, 'and the last name');

        $render = (string) $component->set('email', 'contact@natura.test')->render();
        self::assertStringContainsString('value="Jean-Marc"', $render, 'a name once there is kept: only an empty one is guessed');

        $render = (string) $component->call('close')->render();
        self::assertStringNotContainsString('role="dialog"', $render);
        $render = (string) $component->call('open')->render();
        self::assertStringNotContainsString('natura.test', $render, 'what it held is forgotten');
        self::assertStringNotContainsString('value="Jean-Marc"', $render);
    }

    public function testThePageOpensItFromItsAddress(): void
    {
        $render = (string) $this->createLiveComponent('Access:Invite', ['project' => $this->scene->shop, 'adding' => true])->actingAs($this->user('thomas.girard@cairn.test'))->render();
        self::assertStringContainsString('role="dialog"', $render);
    }

    public function testOnlyWhoManagesTheMembersDrawsIt(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->dialog('nadia.benali@cairn.test')->render();
    }

    private function dialog(string $viewer): TestLiveComponent
    {
        return $this->createLiveComponent('Access:Invite', ['project' => $this->scene->shop])->actingAs($this->user($viewer));
    }

    private function user(string $email): User
    {
        return $this->scene->user($email);
    }
}
