<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Renesans\Application\Application;
use Renesans\Mailer\Mailer;

final class AccountMailer
{
    public function __construct(
        private readonly Mailer $mailer,
        private readonly Application $app,
    ) {
    }

    public function sendEmailVerification(User $user, string $token): void
    {
        $email = $user->getEmail();

        if ($email === null || $email === '') {
            return;
        }

        $url = $this->url('/verify-email', $token);
        $escapedUrl = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedToken = htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $this->mailer->send(
            $this->mailer->newMessage()
                ->to($email, $user->getName())
                ->subject('Verify your email address')
                ->text(
                    "Please verify your email address by opening the following link:\n\n"
                    . $url . "\n\nToken: " . $token . "\n",
                )
                ->html(
                    '<p>Please verify your email address:</p><p><a href="' . $escapedUrl . '">'
                    . $escapedUrl . '</a></p><p>Token: <code>' . $escapedToken . '</code></p>',
                ),
        );
    }

    public function sendPasswordReset(User $user, string $token): void
    {
        $email = $user->getEmail();

        if ($email === null || $email === '') {
            return;
        }

        $url = $this->url('/reset-password', $token);
        $escapedUrl = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedToken = htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $this->mailer->send(
            $this->mailer->newMessage()
                ->to($email, $user->getName())
                ->subject('Reset your password')
                ->text(
                    "Reset your password by opening the following link:\n\n"
                    . $url . "\n\nToken: " . $token . "\n",
                )
                ->html(
                    '<p>Reset your password:</p><p><a href="' . $escapedUrl . '">'
                    . $escapedUrl . '</a></p><p>Token: <code>' . $escapedToken . '</code></p>',
                ),
        );
    }

    private function url(string $path, string $token): string
    {
        $base = $this->app->config('app.url', 'http://localhost');

        if (!is_string($base) || trim($base) === '') {
            $base = 'http://localhost';
        }

        return rtrim($base, '/') . $path . '?token=' . rawurlencode($token);
    }
}
