<?php

declare(strict_types=1);

namespace App\Application\Controller\User;

use App\Application\Controller\Security\LoginRedirectTrait;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AchievementsController extends AbstractController
{
  use LoginRedirectTrait;

  #[Route(path: '/achievements', name: 'achievements_overview', methods: ['GET'])]
  public function achievementsOverview(Request $request): Response
  {
    if (!$this->getUser() instanceof \Symfony\Component\Security\Core\User\UserInterface) {
      return $this->redirectToLogin($request);
    }

    return $this->render('User/Achievements/AchievementsPage.html.twig');
  }
}
