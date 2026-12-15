<?php

declare(strict_types=1);

namespace App\Forge;

use App\Entity\CodeRepository;
use App\Forge\Event\DeploymentReceived;
use App\Message\Command\Forge\RecordDeployment;
use App\Repository\CodeRepositoryRepository;
use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\HeaderRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Reads the deployment a CI reports, the one delivery that belongs to no
 * forge: the CI says the repository (its path), the environment, the commit
 * deployed and the messages of the commits shipped, as a form or as JSON,
 * with the secret of the link as a bearer token. The secret is checked
 * against the links of the path before the body is read; every link that
 * accepts it yields one neutral event, since each is bound to its project.
 */
final class DeploymentRequestParser extends AbstractRequestParser
{
    private const int MAX_COMMITS_TEXT = 100000;

    public function __construct(
        private readonly CodeRepositoryRepository $repositories,
    ) {
    }

    protected function getRequestMatcher(): RequestMatcherInterface
    {
        return new ChainRequestMatcher([
            new HeaderRequestMatcher(['Authorization']),
            new MethodRequestMatcher('POST'),
        ]);
    }

    /**
     * @return list<RemoteEvent>
     */
    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): array
    {
        $token = 1 === preg_match('/^Bearer ([0-9a-f]{40})$/D', (string) $request->headers->get('Authorization'), $matches) ? $matches[1] : '';
        if ('' === $token) {
            throw new RejectWebhookException(403, 'Unknown repository or invalid token.');
        }
        $payload = $request->getPayload()->all();
        $path = PayloadText::text($payload['repository'] ?? null, 255);
        $links = '' === $path ? [] : array_values(array_filter(
            $this->repositories->findAllByPath($path),
            static fn (CodeRepository $link): bool => $link->acceptsToken($token),
        ));
        if ([] === $links) {
            throw new RejectWebhookException(403, 'Unknown repository or invalid token.');
        }

        $environment = PayloadText::text($payload['environment'] ?? null, 255);
        $sha = strtolower(PayloadText::text($payload['sha'] ?? null, 64));
        if ('' === $environment || 1 !== preg_match(RecordDeployment::SHA, $sha)) {
            throw new RejectWebhookException(400, 'An environment and the sha of a commit are required.');
        }
        $url = PayloadText::url($payload['url'] ?? null, 500);
        $commits = PayloadText::text($payload['commits'] ?? null, self::MAX_COMMITS_TEXT);

        return array_map(static fn (CodeRepository $link): RemoteEvent => new DeploymentReceived((string) Uuid::v4(), (int) $link->getId(), $environment, $sha, $url, $commits), $links);
    }
}
