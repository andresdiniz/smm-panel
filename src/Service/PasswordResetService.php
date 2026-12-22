<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\PasswordResetRequest;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PasswordResetService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    /** Cria um link de definicao de senha sem nunca enviar uma senha por e-mail. */
    public function issueFor(User $user): void
    {
        $now = new \DateTimeImmutable();
        $rawToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $selector = bin2hex(random_bytes(16));

        $this->em->createQuery('DELETE FROM App\\Entity\\PasswordResetRequest r WHERE r.expiresAt < :expiredBefore')
            ->setParameter('expiredBefore', $now)
            ->execute();
        $this->em->createQuery('UPDATE App\\Entity\\PasswordResetRequest r SET r.usedAt = :usedAt WHERE r.user = :user AND r.usedAt IS NULL')
            ->setParameter('usedAt', $now)
            ->setParameter('user', $user)
            ->execute();

        $this->em->persist(new PasswordResetRequest(
            $user, $selector, hash('sha256', $rawToken), $now, $now->modify('+1 hour'),
        ));
        $this->em->flush();

        $email = (new TemplatedEmail())
            ->to(new Address($user->getEmail(), $user->getName()))
            ->subject('Defina sua senha — PulseSMM')
            ->htmlTemplate('emails/password_reset.html.twig')
            ->context([
                'user' => $user,
                'resetUrl' => $this->urls->generate('app_reset_password', [
                    'selector' => $selector,
                    'token' => $rawToken,
                ], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);

        try {
            $this->mailer->send($email);
        } catch (TransportExceptionInterface $exception) {
            $this->logger->error('Nao foi possivel enviar e-mail para definir senha.', ['exception' => $exception::class]);
        }
    }
}
