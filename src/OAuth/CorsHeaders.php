<?php

declare(strict_types=1);

namespace App\OAuth;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Lets the page of another site read the metadata and call the endpoints
 * an application calls by itself: an assistant that runs in a browser
 * asks from there. None of them reads a cookie, so any origin may ask
 * and nothing of a session follows. The consent page is not one of them.
 */
final class CorsHeaders
{
    private const string PATHS = '#^/(\.well-known/(oauth-|openid-configuration$)|oauth/(token|revoke|register)$)#';

    /** Before the router, which knows no route for OPTIONS. */
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 64)]
    public function preflight(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if ($event->isMainRequest() && $request->isMethod('OPTIONS') && 1 === preg_match(self::PATHS, $request->getPathInfo())) {
            $event->setResponse(new Response(null, Response::HTTP_NO_CONTENT, [
                'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
                'Access-Control-Allow-Headers' => 'Authorization, Content-Type, MCP-Protocol-Version',
                'Access-Control-Max-Age' => '86400',
            ]));
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function allow(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && 1 === preg_match(self::PATHS, $event->getRequest()->getPathInfo())) {
            $event->getResponse()->headers->set('Access-Control-Allow-Origin', '*');
        }
    }
}
