<?php

declare(strict_types=1);

namespace App\Application\Controller\User;

use App\Application\Controller\Security\LoginRedirectTrait;
use App\DB\Entity\User\User;
use App\User\UserManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class FollowerController extends AbstractController
{
  use LoginRedirectTrait;

  public function __construct(private readonly UserManager $user_manager)
  {
  }

  #[Route(path: '/follower', name: 'catrobat_follower', methods: ['GET'])]
  public function follower(Request $request, string $id = '0'): Response
  {
    /** @var User|null $user */
    $user = $this->getUser();
    if ('0' !== $id && !($user && $user->getId() === $id)) {
      /** @var User|null $user */
      $user = $this->user_manager->find($id);
    }

    if (null === $user) {
      return $this->redirectToLogin($request);
    }

    return $this->render('User/Followers/FollowersPage.html.twig', [
      'user_id' => $user->getId(),
    ]);
  }
}
