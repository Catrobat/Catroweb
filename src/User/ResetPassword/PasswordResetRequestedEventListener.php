<?php

declare(strict_types=1);

namespace App\User\ResetPassword;

use App\Api\Services\Base\TranslatorAwareTrait;
use App\Security\Authentication\ResetPasswordEmail;
use App\User\UserManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;

/**
 * Creates the mail after the response is sent.
 */
#[AsEventListener(event: PasswordResetRequestedEvent::class, method: 'onPasswordResetRequested')]
#[AsEventListener(event: KernelEvents::TERMINATE, method: 'onTerminate')]
class PasswordResetRequestedEventListener
{
  use TranslatorAwareTrait;

  private ?PasswordResetRequestedEvent $requested = null;

  public function __construct(
    protected UserManager $user_manager,
    protected LoggerInterface $logger,
    protected ResetPasswordEmail $reset_password_email,
    private readonly RequestStack $request_stack,
    private readonly LocaleSwitcher $locale_switcher,
  ) {
  }

  public function onPasswordResetRequested(PasswordResetRequestedEvent $event): void
  {
    $this->requested = $event;
  }

  public function onTerminate(TerminateEvent $event): void
  {
    $requested = $this->requested;
    if (null === $requested) {
      return;
    }

    $this->requested = null;

    // The kernel has already dropped the request and its locale, and the mail template needs both.
    $request = $event->getRequest();
    $locale = $this->sanitizeLocale($request->getLocale());
    $this->request_stack->push($request);
    try {
      $this->locale_switcher->runWithLocale($locale, fn () => $this->sendPasswordResetEmail($requested->getEmail(), $locale));
    } catch (\Throwable $throwable) {
      // Other terminate listeners still have to run.
      $this->logger->error('Can\'t send the password reset mail: '.$throwable->getMessage(), ['exception' => $throwable]);
    } finally {
      $this->request_stack->pop();
    }
  }

  private function sendPasswordResetEmail(string $email, string $locale): void
  {
    $user = $this->user_manager->findUserByEmail($email);
    if (!$user instanceof UserInterface) {
      return; // Do not reveal whether a user account was found or not. Nothing to do here
    }

    try {
      $this->reset_password_email
        ->init($user, $locale)
        ->send()
      ;
    } catch (ResetPasswordExceptionInterface $resetPasswordException) {
      $this->logger->info(sprintf('Can\'t create reset token for %s; Reason ', $email).$resetPasswordException->getMessage());
    }
  }
}
