<?php

declare(strict_types=1);

namespace App\Application\Controller\Security;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class LoginController extends AbstractController
{
  #[Route(path: '/login', name: 'login', methods: ['GET'])]
  public function login(AuthenticationUtils $authentication_utils): Response
  {
    $error = $authentication_utils->getLastAuthenticationError();

    return $this->render('Security/LoginPage.html.twig', [
      'error' => $error,
    ]);
  }
}
