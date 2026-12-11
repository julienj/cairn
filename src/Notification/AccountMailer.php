<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\User;
use App\Security\PasswordTokens;
use App\Security\SingleSignOn;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The two mails about an account: the invitation to a new one and the
 * answer to "Forgot password?". Each carries one absolute link: to the page
 * that sets the password, with the token the handler issued, or, for an
 * account the identity provider signs in, which has none, to the provider.
 */
final class AccountMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
        private readonly SingleSignOn $sso,
    ) {
    }

    /**
     * @param string|null $token null for an account of the identity provider
     */
    public function sendInvitation(User $user, ?string $token): void
    {
        $this->mailer->send($this->email($user, 'email.invitation.subject', 'email/invitation.html.twig', $token, [
            'days' => intdiv(PasswordTokens::INVITATION_LIFETIME, 86400),
        ]));
    }

    /**
     * @param string|null $token null for an account of the identity provider
     */
    public function sendPasswordReset(User $user, ?string $token): void
    {
        $this->mailer->send($this->email($user, 'email.password_reset.subject', 'email/password_reset.html.twig', $token));
    }

    /**
     * Without a token, the template is told the name of the provider
     * (`provider`) and links to it instead.
     *
     * @param array<string, mixed> $context
     */
    private function email(User $user, string $subject, string $template, ?string $token, array $context = []): TemplatedEmail
    {
        $context += null === $token
            ? ['provider' => $this->sso->name(), 'url' => $this->urls->generate('_oidc_login_start_main', [], UrlGeneratorInterface::ABSOLUTE_URL)]
            : ['provider' => null, 'url' => $this->urls->generate('app_password_set', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL)];

        return (new TemplatedEmail())
            ->to(new Address($user->getEmail(), $user->getFullName()))
            ->subject($this->translator->trans($subject))
            ->htmlTemplate($template)
            ->context(['user' => $user] + $context);
    }
}
