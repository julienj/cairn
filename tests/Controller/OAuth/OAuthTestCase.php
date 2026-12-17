<?php

declare(strict_types=1);

namespace App\Tests\Controller\OAuth;

use App\Tests\OAuth\AuthorizesApplications;
use App\Tests\Scene\ShopScene;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

abstract class OAuthTestCase extends WebTestCase
{
    use AuthorizesApplications;

    protected const string DEVELOPER = 'nadia.benali@cairn.test';
    protected const string CLIENT = 'claire.martin@maison-dupont.test';

    protected KernelBrowser $client;
    protected ShopScene $scene;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->scene = ShopScene::load(self::getContainer());
        self::getContainer()->get('cache.rate_limiter')->clear();
    }
}
