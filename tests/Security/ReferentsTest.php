<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Message\Command\Membership\GrantMembership;
use App\Message\Command\Membership\RevokeMembership;
use App\Message\Command\Membership\SetReferent;
use App\Message\CommandBus;
use App\MessageHandler\Command\Membership\MembershipException;
use App\Security\Referents;
use App\Tests\KernelHelpers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The referent of a role on a project: nobody until someone is
 * named, project by project, among those who hold the role there. Test roles, broadest
 * first: project_manager and developer (internal only), then client.
 */
final class ReferentsTest extends KernelTestCase
{
    use KernelHelpers;

    private CommandBus $commands;
    private AccessFixtures $fixtures;
    private Referents $referents;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        self::applyConfiguration();
        $this->commands = self::commandBus();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->fixtures = new AccessFixtures($this->entityManager);
        $this->referents = self::getContainer()->get(Referents::class);
    }

    public function testNobodyIsAReferentUntilNamed(): void
    {
        $nadia = $this->fixtures->user('nadia@agency.test', internal: true);
        $membership = $this->fixtures->grantOnProject($nadia, $this->fixtures->shop, 'developer');

        self::assertNull($this->referents->of($this->fixtures->shop, 'developer'), 'the only developer is not the referent by default');

        $this->commands->dispatch(new SetReferent($this->shop(), (int) $membership->getId()));

        self::assertSame($nadia, $this->referents->of($this->fixtures->shop, 'developer'));
        self::assertNull($this->referents->of($this->fixtures->intranet, 'developer'), 'a referent is named project by project');
    }

    public function testAProjectNamesSomeoneWhoHoldsTheRoleThroughItsWorkspace(): void
    {
        $claire = $this->fixtures->user('claire@client.test');
        $access = $this->fixtures->grantOnWorkspace($claire, $this->fixtures->workspace, 'client');

        $this->commands->dispatch(new SetReferent($this->shop(), (int) $access->getId()));

        self::assertSame($claire, $this->referents->of($this->fixtures->shop, 'client'));
        self::assertNull($this->referents->of($this->fixtures->intranet, 'client'), 'her role holds on every project of the workspace, her name on the one that gave it');
        self::assertSame(['client' => $claire], $this->referents->all($this->fixtures->shop));
    }

    public function testNamingAnotherWithdrawsTheFirstHoweverEachHoldsTheRole(): void
    {
        $claire = $this->fixtures->user('claire@client.test');
        $paul = $this->fixtures->user('paul@client.test');
        $inherited = $this->fixtures->grantOnWorkspace($claire, $this->fixtures->workspace, 'client');
        $direct = $this->fixtures->grantOnProject($paul, $this->fixtures->shop, 'client');

        $this->commands->dispatch(new SetReferent($this->shop(), (int) $inherited->getId()));
        $this->commands->dispatch(new SetReferent($this->shop(), (int) $direct->getId()));
        self::assertSame($paul, $this->referents->of($this->fixtures->shop, 'client'), 'one referent per role');

        $this->commands->dispatch(new SetReferent($this->shop(), (int) $inherited->getId()));
        self::assertSame($claire, $this->referents->of($this->fixtures->shop, 'client'));

        $this->commands->dispatch(new SetReferent($this->shop(), (int) $direct->getId(), false));
        self::assertSame($claire, $this->referents->of($this->fixtures->shop, 'client'), 'withdrawing someone who is not the referent changes nothing');
        $this->commands->dispatch(new SetReferent($this->shop(), (int) $inherited->getId(), false));
        self::assertNull($this->referents->of($this->fixtures->shop, 'client'));
    }

    public function testANameDoesNotOutliveTheRoleNorTheAccount(): void
    {
        $nadia = $this->fixtures->user('nadia@agency.test', internal: true);
        $lea = $this->fixtures->user('lea@agency.test', internal: true);
        $nadiaAccess = $this->fixtures->grantOnProject($nadia, $this->fixtures->shop, 'developer');
        $leaAccess = $this->fixtures->grantOnWorkspace($lea, $this->fixtures->workspace, 'developer');

        $this->commands->dispatch(new SetReferent($this->shop(), (int) $nadiaAccess->getId()));
        $this->commands->dispatch(new GrantMembership((int) $nadia->getId(), null, $this->shop(), 'project_manager'));
        self::assertNull($this->referents->of($this->fixtures->shop, 'developer'));
        self::assertSame([], $this->referents->marked($this->fixtures->shop), 'another role takes the name away');

        $this->commands->dispatch(new SetReferent($this->shop(), (int) $leaAccess->getId()));
        self::assertSame($lea, $this->referents->of($this->fixtures->shop, 'developer'));

        // a broader role on the project: the one she was named for is no longer hers there
        $this->commands->dispatch(new GrantMembership((int) $lea->getId(), null, $this->shop(), 'project_manager'));
        $developer = $this->referents->resolve($this->fixtures->shop)['developer'];
        self::assertNull($developer->user());
        self::assertSame($lea, $developer->named(), 'which the page explains');
        self::assertNull($this->referents->of($this->fixtures->shop, 'project_manager'), 'and she was not named for the new one');
    }

    public function testADeactivatedAccountAnswersForNothing(): void
    {
        $lea = $this->fixtures->user('lea@agency.test', internal: true);
        $access = $this->fixtures->grantOnWorkspace($lea, $this->fixtures->workspace, 'developer');
        $this->commands->dispatch(new SetReferent($this->shop(), (int) $access->getId()));

        $lea->deactivate();
        $this->entityManager->flush();

        self::assertNull($this->referents->of($this->fixtures->shop, 'developer'));
        self::assertSame(['developer' => $lea], $this->referents->marked($this->fixtures->shop));
    }

    public function testANameGoesWithTheAccessItWasGivenOn(): void
    {
        $claire = $this->fixtures->user('claire@client.test');
        $access = $this->fixtures->grantOnWorkspace($claire, $this->fixtures->workspace, 'client');
        $this->commands->dispatch(new SetReferent($this->shop(), (int) $access->getId()));

        $this->commands->dispatch(new RevokeMembership((int) $access->getId()));
        $this->entityManager->clear();

        self::assertSame([], $this->referents->marked($this->fixtures->shop));
    }

    public function testAManagerNamesOnTheirProjectOnly(): void
    {
        $thomas = $this->fixtures->user('thomas@agency.test', internal: true);
        $claire = $this->fixtures->user('claire@client.test');
        $stranger = $this->fixtures->user('stranger@client.test');
        $this->fixtures->grantOnProject($thomas, $this->fixtures->shop, 'project_manager');
        $access = $this->fixtures->grantOnWorkspace($claire, $this->fixtures->workspace, 'client');
        $elsewhere = $this->fixtures->grantOnWorkspace($stranger, $this->fixtures->otherWorkspace, 'client');

        $this->commands->dispatch(new SetReferent($this->shop(), (int) $access->getId(), actorId: (int) $thomas->getId()));
        self::assertSame($claire, $this->referents->of($this->fixtures->shop, 'client'), 'someone of the workspace, for the project they manage');

        try {
            $this->commands->dispatch(new SetReferent((int) $this->fixtures->intranet->getId(), (int) $access->getId(), actorId: (int) $thomas->getId()));
            self::fail('A manager names nobody on a project that is not theirs.');
        } catch (AccessDeniedException) {
        }

        $this->expectException(MembershipException::class);
        $this->commands->dispatch(new SetReferent($this->shop(), (int) $elsewhere->getId()));
    }

    public function testOnlyWhoWouldAnswerIsNamed(): void
    {
        $nadia = $this->fixtures->user('nadia@agency.test', internal: true);
        $inherited = $this->fixtures->grantOnWorkspace($nadia, $this->fixtures->workspace, 'developer');
        $this->fixtures->grantOnProject($nadia, $this->fixtures->shop, 'project_manager');

        try {
            $this->commands->dispatch(new SetReferent($this->shop(), (int) $inherited->getId()));
            self::fail('On the shop she manages: the role she inherits is not hers there.');
        } catch (MembershipException) {
        }

        $this->commands->dispatch(new SetReferent((int) $this->fixtures->intranet->getId(), (int) $inherited->getId()));
        self::assertSame($nadia, $this->referents->of($this->fixtures->intranet, 'developer'), 'where she only inherits it, it is');

        $this->commands->dispatch(new SetReferent((int) $this->fixtures->intranet->getId(), (int) $inherited->getId(), false));
        $nadia->deactivate();
        $this->entityManager->flush();
        $this->expectException(MembershipException::class);
        $this->commands->dispatch(new SetReferent((int) $this->fixtures->intranet->getId(), (int) $inherited->getId()));
    }

    private function shop(): int
    {
        return (int) $this->fixtures->shop->getId();
    }
}
