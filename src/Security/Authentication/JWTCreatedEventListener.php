<?php

declare(strict_types=1);

namespace App\Security\Authentication;

use App\DB\Entity\User\User;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTCreatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * An access token is valid only for the account it was issued to.
 */
#[AsEventListener(event: Events::JWT_CREATED)]
class JWTCreatedEventListener
{
  public const string ACCOUNT_ID_CLAIM = 'user_id';

  public function __invoke(JWTCreatedEvent $event): void
  {
    $user = $event->getUser();
    if ($user instanceof User) {
      $event->setData([...$event->getData(), self::ACCOUNT_ID_CLAIM => $user->getId()]);
    }
  }
}
