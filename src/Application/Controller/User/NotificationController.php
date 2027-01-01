<?php

declare(strict_types=1);

namespace App\Application\Controller\User;

use App\Application\Controller\Security\LoginRedirectTrait;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class NotificationController extends AbstractController
{
  use LoginRedirectTrait;

  #[Route(path: '/notifications', name: 'notifications', methods: ['GET'])]
  public function notifications(Request $request): Response
  {
    if (!$this->getUser() instanceof \Symfony\Component\Security\Core\User\UserInterface) {
      return $this->redirectToLogin($request);
    }

    return $this->render('User/Notification/NotificationsPage.html.twig');
  }
}
