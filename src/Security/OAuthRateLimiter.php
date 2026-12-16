<?php

declare(strict_types=1);

namespace App\Security;

use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Keeps the public endpoints of the authorization server to their pace
 * (config/packages/rate_limiter.yaml), by address since nobody is known
 * there: the tokens, where a code or a secret could be guessed at, and
 * the registration, which writes a row for whoever asks. Beyond it the
 * request is refused with 429 and the time to wait.
 */
final class OAuthRateLimiter
{
    public function __construct(
        #[Target('oauth.limiter')]
        private readonly RateLimiterFactoryInterface $tokens,
        #[Target('oauth_register.limiter')]
        private readonly RateLimiterFactoryInterface $registrations,
        private readonly ClockInterface $clock,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 7)]
    public function limit(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest()) {
            return;
        }
        $limiter = match ($request->attributes->get('_route')) {
            'app_oauth_token', 'app_oauth_revoke' => $this->tokens,
            'app_oauth_register' => $this->registrations,
            default => null,
        };
        $limit = $limiter?->create((string) $request->getClientIp())->consume();
        if (null !== $limit && !$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp()));
        }
    }
}
