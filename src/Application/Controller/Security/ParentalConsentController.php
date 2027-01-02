<?php

declare(strict_types=1);

namespace App\Application\Controller\Security;

use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\UserRepository;
use App\Security\ParentalConsent\ParentalConsentService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

class ParentalConsentController extends AbstractController
{
  public function __construct(
    private readonly VerifyEmailHelperInterface $verify_email_helper,
    private readonly ParentalConsentService $consent_service,
    private readonly UserRepository $user_repository,
    private readonly LoggerInterface $logger,
    private readonly TranslatorInterface $translator,
  ) {
  }

  /**
   * Mail scanners and link previews open links on their own. Opening the link therefore only shows a form,
   * and sending that form records the consent.
   */
  #[Route(path: '/consent/confirm', name: 'parental_consent_confirm', methods: ['GET', 'POST'])]
  public function confirmConsent(Request $request): Response
  {
    $id = $request->query->get('id');
    if (null === $id) {
      $this->addFlash('snackbar', $this->translator->trans('parent.flash.invalidConsentLink', [], 'catroweb'));

      return $this->redirectToRoute('index');
    }

    $user = $this->user_repository->find($id);
    if (!$user instanceof User) {
      $this->addFlash('snackbar', $this->translator->trans('parent.flash.userNotFound', [], 'catroweb'));

      return $this->redirectToRoute('index');
    }

    try {
      $this->verify_email_helper->validateEmailConfirmationFromRequest($request,
        (string) $user->getId(),
        $user->getParentEmail() ?? ''
      );
    } catch (VerifyEmailExceptionInterface $e) {
      $this->logger->warning('Parental consent verification failed: '.$e->getReason().' URI: '.$request->getUri().' User: '.$user->getId().' Email: '.$user->getParentEmail());
      $this->addFlash('snackbar', $this->translator->trans('parent.flash.consentLinkExpired', [], 'catroweb'));

      return $this->redirectToRoute('index');
    }

    if ($request->isMethod('POST')) {
      if ($this->isCsrfTokenValid('parental_consent_'.$user->getId(), $request->request->getString('_csrf_token'))) {
        $this->consent_service->confirmConsent($user, $request->getClientIp());
      } else {
        $this->addFlash('error', $this->translator->trans('parent.flash.invalidRequest', [], 'catroweb'));
      }
    }

    if ('granted' !== $user->getConsentStatus()) {
      return $this->render('Security/ParentPortal/ConfirmConsent.html.twig', [
        'child' => $user,
      ]);
    }

    return $this->render('Security/ParentPortal/ConsentConfirmed.html.twig', [
      'username' => $user->getUsername(),
    ]);
  }
}
