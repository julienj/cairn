<?php

declare(strict_types=1);

namespace App\Tests\Forge\GitLab;

use App\Forge\ForgeApiException;
use App\Forge\GitLab\GitLabApi;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class GitLabApiTest extends TestCase
{
    private function api(MockResponse ...$responses): GitLabApi
    {
        return new GitLabApi(new MockHttpClient(array_values($responses)), $this->createStub(UrlGeneratorInterface::class), 'https://gitlab.test/', 'glpat-test', 'https://cairn.test');
    }

    public function testTheCommitsBetweenTwoOthersAreReadFromTheComparison(): void
    {
        $response = new MockResponse((string) json_encode(['commits' => [
            ['id' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2', 'title' => 'fix(export): paginate', 'message' => "fix(export): paginate\n\nCloses MD-SPT-4", 'web_url' => 'https://gitlab.test/maison-dupont/shop/-/commit/a1b2', 'author_name' => 'Nadia Benali'],
            ['id' => '', 'title' => 'a commit without an id'],
            ['id' => 'f0e1d2c3b4a5f0e1d2c3b4a5f0e1d2c3b4a5f0e1', 'title' => 'chore: bump', 'message' => 'chore: bump', 'web_url' => 'javascript:alert(1)', 'author_name' => "Léa\0 Fontaine"],
        ], 'diffs' => []]));

        $commits = $this->api($response)->commitsBetween('maison-dupont/shop', 'aaaaaaa', 'bbbbbbb');

        self::assertSame('GET', $response->getRequestMethod());
        self::assertSame('https://gitlab.test/api/v4/projects/maison-dupont%2Fshop/repository/compare?from=aaaaaaa&to=bbbbbbb&straight=false', $response->getRequestUrl());
        self::assertCount(2, $commits, 'a commit without an id is left out');
        self::assertSame('fix(export): paginate', $commits[0]->title);
        self::assertStringContainsString('Closes MD-SPT-4', $commits[0]->message);
        self::assertSame('Nadia Benali', $commits[0]->authorName);
        self::assertSame('', $commits[1]->url, 'only an address of the web is kept');
        self::assertSame('Léa Fontaine', $commits[1]->authorName);
    }

    public function testTheEnvironmentsAreTheLiveOnesTheForgeListsByName(): void
    {
        $response = new MockResponse((string) json_encode([['id' => 1, 'name' => 'production'], ['id' => 2, 'name' => "review/fix\0-export"], ['id' => 3], 'not an environment']));

        $names = $this->api($response)->environments('maison-dupont/shop');

        self::assertSame('https://gitlab.test/api/v4/projects/maison-dupont%2Fshop/environments?states=available&per_page=100', $response->getRequestUrl());
        self::assertSame(['production', 'review/fix-export'], $names);
    }

    public function testNoMoreThanAHundredCommitsAreRead(): void
    {
        $commits = array_map(static fn (int $i): array => ['id' => str_pad((string) $i, 40, '0', \STR_PAD_LEFT), 'title' => 't', 'message' => 'm'], range(1, 150));

        self::assertCount(100, $this->api(new MockResponse((string) json_encode(['commits' => $commits])))->commitsBetween('g/p', 'aaaaaaa', 'bbbbbbb'));
    }

    public function testARefusalOfTheForgeIsAnException(): void
    {
        $this->expectException(ForgeApiException::class);

        $this->api(new MockResponse('{"message":"404 Commit Not Found"}', ['http_code' => 404]))->commitsBetween('g/p', 'aaaaaaa', 'bbbbbbb');
    }
}
