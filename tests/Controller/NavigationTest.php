<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Scene\ShopScene;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The pages across projects. In the scene, Claire (client of Maison
 * Dupont) wrote most issues of the shop, MD-SPT-4 waits for her
 * acceptance; Nadia develops on the shop, MD-SPT-3, 4 and 6 are hers,
 * 6 being an internal task; Sophie is the client of Travelia, whose
 * only project is archived.
 */
final class NavigationTest extends WebTestCase
{
    private KernelBrowser $client;
    private ShopScene $scene;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->scene = ShopScene::load(self::getContainer());
    }

    public function testTheHomePageGathersMyProjectsAndMyIssues(): void
    {
        $this->signInAs('claire.martin@maison-dupont.test');

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Hello Claire');
        self::assertSelectorTextContains('main', 'Online shop');
        self::assertSelectorTextContains('main', 'Intranet');
        self::assertSelectorTextNotContains('main', 'Booking site', 'not her workspace');
        self::assertSelectorNotExists('#home-signals', 'her issue waits, but it is not assigned to her');
        self::assertSelectorTextContains('#home-mine', 'Created by me');
        self::assertSelectorTextContains('#home-mine [data-list="created"]', 'Endless spinner on the cart page');
        self::assertSelectorExists('#home-mine [data-list="created"] a[href="/issues/created"]', 'the list leads to all of it');
        self::assertSelectorExists('main a[href="/MD/SPT/issues"] time', 'a project says when it moved last');
    }

    public function testTheHomePageShowsFirstWhatIsAssignedToMeAndWaitsOrBlocks(): void
    {
        $this->signInAs('nadia.benali@cairn.test');

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#home-mine [data-list="assigned"]', 'Shipping costs are not shown for Corsica');
        self::assertSelectorTextNotContains('main', 'of them blocking', 'none of hers is blocking');
        self::assertSelectorTextContains('#home-signals', 'The CSV export of orders is empty', 'hers, and waiting');
        self::assertSelectorTextContains('#home-signals', 'Waiting, assigned to you');
        self::assertSelectorTextNotContains('#home-signals', 'Shipping costs are not shown for Corsica', 'hers, but it does not wait');
    }

    public function testMyIssuesListAcrossProjectsWhatIsVisible(): void
    {
        $this->signInAs('nadia.benali@cairn.test');

        $this->client->request('GET', '/issues/assigned');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tbody', 'Shipping costs are not shown for Corsica');
        self::assertSelectorTextContains('tbody', 'Upgrade Symfony to 8.1', 'internal users see the internal tasks');
        self::assertSelectorTextContains('tbody', 'Online shop', 'the project column');
        self::assertSelectorTextNotContains('tbody', 'Typo in the footer', 'not hers');

        $this->client->request('GET', '/issues/assigned', ['projects' => [(int) $this->scene->intranet->getId()]]);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('tbody', 'nothing of hers on the intranet');

        $this->signInAs('claire.martin@maison-dupont.test');
        $this->client->request('GET', '/issues/created');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tbody', 'Endless spinner on the cart page');
        self::assertSelectorTextNotContains('tbody', 'Monthly accounting export in FEC format', 'written by Thomas');
    }

    public function testTheProjectsPageGroupsWhatTheViewerMayOpen(): void
    {
        $this->signInAs('thomas.girard@cairn.test');
        $this->client->request('GET', '/projects');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Maison Dupont');
        self::assertSelectorExists('main a[href="/MD/SPT/issues"] time', 'a project says when it moved last');
        self::assertSelectorNotExists('main a[href="/MD/INT/issues"] time', 'which one without an issue never did');
        self::assertSelectorExists('main [data-list-filter-target="item"][data-text="Intranet MD-INT Maison Dupont"]', 'what the search of the page reads');
        self::assertSelectorTextNotContains('main ul', 'Booking site', 'an archived project has a list of its own');
        self::assertSelectorTextContains('main nav a[href="/projects/archived"]', 'Archived');

        $this->client->request('GET', '/projects/archived');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main ul', 'Booking site', 'internal users see every project');
        self::assertSelectorTextNotContains('main ul', 'Online shop');
        self::assertSelectorExists('header nav a[href="/projects"][aria-current="page"]', 'still the projects');
    }

    public function testTheArchivedProjectsAreOfferedOnlyToWhoSeesSome(): void
    {
        $this->signInAs('claire.martin@maison-dupont.test');
        $this->client->request('GET', '/projects');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('main nav', 'none of hers is archived');
        $this->client->request('GET', '/projects/archived');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'No archived project');

        $this->signInAs('sophie.bernard@travelia.test');
        $this->client->request('GET', '/projects');
        self::assertSelectorTextContains('main', 'No active project');
        self::assertSelectorTextNotContains('main', 'Online shop');
        $this->client->request('GET', '/projects/archived');
        self::assertSelectorTextContains('main ul', 'Booking site');
    }

    public function testTheTabsAreForTheApplicationLevelAndTheProjectSwitcherForProjects(): void
    {
        $this->signInAs('claire.martin@maison-dupont.test');

        $this->client->request('GET', '/projects');
        self::assertSelectorExists('header nav a[href="/issues/assigned"]');
        self::assertSelectorExists('header nav a[href="/projects"]');
        self::assertSelectorNotExists('header [data-controller="list-filter"]');

        $this->client->request('GET', '/MD/SPT/issues');
        self::assertSelectorNotExists('header nav', 'no tabs inside a project');
        self::assertSelectorExists('header [data-controller="list-filter"] a[href="/MD/INT/issues"]', 'the other project of her workspace');
        self::assertSelectorNotExists('header [data-controller="list-filter"] a[href="/TR/RES/issues"]', 'a project she may not open');
    }

    private function signInAs(string $email): void
    {
        $this->client->loginUser($this->scene->user($email));
    }
}
