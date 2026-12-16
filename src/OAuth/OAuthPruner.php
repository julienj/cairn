<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Repository\OAuthAuthorizationCodeRepository;
use App\Repository\OAuthClientRepository;
use App\Repository\OAuthGrantRepository;
use App\Repository\OAuthTokenRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Removes what the authorization server has no use for any more: the
 * codes and the tokens that expired, the authorizations left without a
 * token, and the applications that registered themselves and that nobody
 * authorized, which is all that bounds a registration open to anyone.
 * Runs daily through the Scheduler (`messenger:consume scheduler_default`).
 */
final class OAuthPruner
{
    public function __construct(
        private readonly OAuthAuthorizationCodeRepository $codes,
        private readonly OAuthTokenRepository $tokens,
        private readonly OAuthGrantRepository $grants,
        private readonly OAuthClientRepository $clients,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{codes: int, tokens: int, grants: int, clients: int} how many of each went
     */
    #[AsPeriodicTask('1 day', jitter: 3600)]
    public function prune(): array
    {
        $now = $this->clock->now();
        // An hour and a day of margin: what is being exchanged or authorized right now is left alone.
        $recently = $now->modify('-1 day');

        return [
            'codes' => $this->codes->removeExpired($now->modify('-1 hour')),
            'tokens' => $this->tokens->removeExpired($now),
            'grants' => $this->grants->removeWithoutToken($recently),
            'clients' => $this->clients->removeUnused($recently),
        ];
    }
}
