<?php

declare(strict_types=1);

namespace App\Application\Controller\Security;

use App\Api\Services\User\UserRequestValidator;
use App\DB\Entity\User\User;
use App\Security\ParentalConsent\ParentalConsentService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

class CompleteRegistrationController extends AbstractController
{
  public function __construct(
    private readonly EntityManagerInterface $entity_manager,
    private readonly ParentalConsentService $consent_service,
    private readonly TranslatorInterface $translator,
  ) {
  }

  #[Route(path: '/complete-registration', name: 'complete_registration', methods: ['GET'])]
  public function show(): Response
  {
    $user = $this->getUser();
    if (!$user instanceof User || null !== $user->getDateOfBirth()) {
      return $this->redirectToRoute('index');
    }

    return $this->render('Security/CompleteRegistration.html.twig');
  }

  #[Route(path: '/complete-registration', name: 'complete_registration_submit', methods: ['POST'])]
  public function submit(Request $request): Response
  {
    $user = $this->getUser();
    if (!$user instanceof User) {
      return $this->redirectToRoute('login');
    }

    if (null !== $user->getDateOfBirth()) {
      return $this->redirectToRoute('index');
    }

    if (!$this->isCsrfTokenValid('complete_registration', $request->request->getString('_csrf_token'))) {
      $this->addFlash('error', $this->translator->trans('parent.flash.invalidRequest', [], 'catroweb'));

      return $this->redirectToRoute('complete_registration');
    }

    $dobImmutable = UserRequestValidator::parseDateOfBirth($request->request->getString('date_of_birth'));
    if (!$dobImmutable instanceof \DateTimeImmutable) {
      $this->addFlash('error', $this->translator->trans('api.registerUser.dateOfBirthInvalid', [], 'catroweb'));

      return $this->redirectToRoute('complete_registration');
    }

    $age = $dobImmutable->diff(new \DateTimeImmutable('today'))->y;
    if ($age < UserRequestValidator::MINIMUM_AGE) {
      $this->addFlash('error', $this->translator->trans('api.registerUser.tooYoung', [], 'catroweb'));

      return $this->redirectToRoute('complete_registration');
    }

    $dob = \DateTime::createFromImmutable($dobImmutable);
    $user->setDateOfBirth($dob);
    $user->setMinor($age < UserRequestValidator::MINOR_AGE);

    $needsConsent = $age < UserRequestValidator::PARENTAL_CONSENT_AGE;

    if ($needsConsent) {
      $parentEmail = $request->request->getString('parent_email');
      if ('' === $parentEmail || !filter_var($parentEmail, FILTER_VALIDATE_EMAIL)) {
        $error = '' === $parentEmail ? 'api.registerUser.parentEmailMissing' : 'api.registerUser.parentEmailInvalid';
        $this->addFlash('error', $this->translator->trans($error, [], 'catroweb'));

        return $this->redirectToRoute('complete_registration');
      }

      if (UserRequestValidator::isSameEmail($parentEmail, $user->getEmail())) {
        $this->addFlash('error', $this->translator->trans('api.registerUser.parentEmailSameAsUser', [], 'catroweb'));

        return $this->redirectToRoute('complete_registration');
      }

      $user->setConsentStatus('pending');
      $user->setParentEmail($parentEmail);
    } else {
      $user->setConsentStatus('not_required');
    }

    $this->entity_manager->flush();

    if ($needsConsent) {
      $this->consent_service->sendConsentRequest($user);
    }

    return $this->redirectToRoute('index');
  }
}
