<?php

declare(strict_types=1);

namespace App\User\ResetPassword;

use Symfony\Contracts\EventDispatcher\Event;

class PasswordResetRequestedEvent extends Event
{
  public function __construct(protected string $email)
  {
  }

  public function getEmail(): string
  {
    return $this->email;
  }
}
